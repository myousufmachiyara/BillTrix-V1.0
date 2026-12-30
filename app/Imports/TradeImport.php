<?php

namespace App\Imports;

use App\Models\Account;
use App\Models\Invoice;
use App\Models\Party;
use App\Models\Product;
use App\Models\Unit;
use App\Models\Warehouse;
use App\Services\InvoiceService;
use App\Support\Importing;
use App\Support\Tenant;
use Carbon\CarbonImmutable;

/** Purchase or sale bills: one row per item, rows with the same bill number make one bill. */
abstract class TradeImport extends Importer
{
    /** purchase | sale */
    abstract protected function type(): string;

    abstract protected function numberKey(): string;

    abstract protected function partyKey(): string;

    abstract protected function paidKey(): string;

    abstract protected function accountKey(): string;

    /** Can a missing product / party be created from the row? */
    abstract protected function createsMissing(): bool;

    public function existing(): ?int
    {
        return Invoice::where('type', $this->type())->count();
    }

    public function lists(): array
    {
        return ['Warehouse' => Warehouse::where('is_active', true)->pluck('name')->all(), 'Unit' => Unit::orderBy('name')->pluck('short_name')->all(),
            'Cash / bank accounts (code — name)' => Account::whereIn('subtype', ['cash', 'bank'])->where('is_group', false)->get()->map(fn ($a) => $a->code.' — '.$a->name)->all()];
    }

    protected function batchColumns(): array
    {
        return Tenant::business()?->feature('batches') ? [['Batch no', false, 'For items that track batches', ''], ['Expiry date', false, '', '']] : [];
    }

    protected function import(array $rows): void
    {
        $bills = [];
        foreach ($rows as $line => $r) {
            $no = Importing::text($r[$this->numberKey()] ?? '');
            $bills[$no === '' ? '#'.$line : mb_strtolower($no)][$line] = $r;
        }

        $products = new ProductResolver;
        $parties = new PartyResolver;
        $units = Unit::all();
        $warehouses = Warehouse::where('is_active', true)->get();
        $default = Warehouse::where('is_default', true)->first() ?? Warehouse::first();
        $money = Account::whereIn('subtype', ['cash', 'bank'])->where('is_group', false)->get();
        $categories = new CategoryResolver;

        foreach ($bills as $bill) {
            $lines = array_keys($bill);
            $first = reset($bill);
            $no = Importing::text($first[$this->numberKey()] ?? '');
            $msgs = $this->required($first, $this->numberKey(), 'date');
            $date = Importing::date($first['date'] ?? null);
            if (($first['date'] ?? '') !== '' && ! $date) {
                $msgs[] = __('Date is not a date (use 31-12-2026).');
            } elseif ($date && $date->isFuture()) {
                $msgs[] = __('Date cannot be in the future.');
            }
            foreach ($bill as $r) {
                if (Importing::date($r['date'] ?? null)?->ne($date) || mb_strtolower(Importing::text($r[$this->partyKey()] ?? '')) !== mb_strtolower(Importing::text($first[$this->partyKey()] ?? ''))) {
                    $msgs[] = __('All rows of bill :n must have the same date and :p.', ['n' => $no, 'p' => __($this->headingFor($this->partyKey()))]);
                    break;
                }
            }

            // Party
            $partyText = Importing::text($first[$this->partyKey()] ?? '');
            $side = $this->type() === 'purchase' ? 'supplier' : 'customer';
            $party = $partyText === '' ? ($side === 'customer' ? Party::where('is_walk_in', true)->first() : null) : $parties->find($partyText, $side);
            if (! $party && $partyText === '') {
                $msgs[] = __(':c is required.', ['c' => __($this->headingFor($this->partyKey()))]);
            } elseif (! $party && ! $this->createsMissing()) {
                $msgs[] = __('No :side :p. Add it in the Customers & suppliers sheet first.', ['side' => __($side), 'p' => $partyText]);
            }
            if ($party && $no !== '' && Invoice::where('type', $this->type())->where('party_id', $party->id)->where('reference', $no)->exists()) {
                $msgs[] = __('Bill :n of :p is already in BillTrix.', ['n' => $no, 'p' => $party->name]);
            }

            // Warehouse and payment come from the bill's first row.
            $warehouse = $default;
            if (($w = Importing::text($first['warehouse'] ?? '')) !== '') {
                $warehouse = $warehouses->first(fn ($x) => strcasecmp($x->name, $w) === 0);
                if (! $warehouse) {
                    $msgs[] = __('Warehouse ":w" does not exist.', ['w' => $w]);
                }
            }
            $paid = Importing::number($first[$this->paidKey()] ?? null) ?? 0;
            if (($first[$this->paidKey()] ?? '') !== '' && $first[$this->paidKey()] !== null && (Importing::number($first[$this->paidKey()]) === null || $paid < 0)) {
                $msgs[] = __(':c must be a number of 0 or more.', ['c' => __($this->headingFor($this->paidKey()))]);
            }
            $acText = mb_strtolower(Importing::text($first[$this->accountKey()] ?? ''));
            $account = match (true) {
                $acText === '' || $acText === 'cash' => Account::system('cash'),
                $acText === 'bank' => Account::system('bank'),
                default => $money->first(fn ($a) => mb_strtolower($a->code) === $acText || mb_strtolower($a->name) === $acText),
            };
            if (! $account) {
                $msgs[] = __('":a" is not a cash or bank account. Use cash, bank or an account code.', ['a' => $first[$this->accountKey()]]);
            }

            // Items
            $items = [];
            foreach ($bill as $line => $r) {
                $rowMsgs = $this->required($r, 'quantity', 'rate');
                $qty = Importing::number($r['quantity'] ?? null);
                $rate = Importing::number($r['rate'] ?? null);
                if (($r['quantity'] ?? '') !== '' && ($qty === null || $qty <= 0)) {
                    $rowMsgs[] = __('Quantity must be more than 0.');
                }
                if (($r['rate'] ?? '') !== '' && ($rate === null || $rate < 0)) {
                    $rowMsgs[] = __(':c must be a number of 0 or more.', ['c' => __('Rate')]);
                }
                $disc = Importing::number($r['discount'] ?? null);
                if ($disc !== null && ($disc < 0 || $disc > 100)) {
                    $rowMsgs[] = __('Discount % must be between 0 and 100.');
                }
                $code = Importing::text($r['sku'] ?? '');
                $name = Importing::text($r['product_name'] ?? '');
                [$product, $variant] = $products->find($code, $name);
                if (! $product) {
                    if ($code === '' && $name === '') {
                        $rowMsgs[] = __('Give the SKU (or the product name).');
                    } elseif (! $this->createsMissing()) {
                        $rowMsgs[] = $code !== '' ? __('No product with SKU or barcode :s.', ['s' => $code]) : __('No single product is called ":n". Use its SKU.', ['n' => $name]);
                    } elseif ($name === '') {
                        $rowMsgs[] = __('SKU :s is new: give the Product name to create it.', ['s' => $code]);
                    }
                } elseif ($product->has_variants && ! $variant) {
                    $rowMsgs[] = __('":n" has variations: use the SKU of the variation.', ['n' => $product->name]);
                }
                $unitText = Importing::text($r['unit'] ?? '');
                $unit = $unitText === '' ? null : $units->first(fn ($u) => strcasecmp($u->short_name, $unitText) === 0 || strcasecmp($u->name, $unitText) === 0);
                if ($unitText !== '' && ! $unit) {
                    $rowMsgs[] = __('Unit ":u" does not exist. Add it in the Units sheet or under Inventory → Units first.', ['u' => $unitText]);
                } elseif ($product && $unit && $unit->id !== $product->unit_id && ! $product->units()->where('unit_id', $unit->id)->exists()) {
                    $rowMsgs[] = __('":n" is not sold in :u. Add the pack in Units & packing.', ['n' => $product->name, 'u' => $unit->short_name]);
                }
                $expiry = null;
                if (($r['expiry_date'] ?? '') !== '' && ($r['expiry_date'] ?? null) !== null && ! ($expiry = Importing::date($r['expiry_date']))) {
                    $rowMsgs[] = __('Expiry date is not a date (use 31-12-2027).');
                }
                if ($rowMsgs) {
                    $this->fail($line, $rowMsgs);

                    continue;
                }
                $items[$line] = compact('product', 'variant', 'unit', 'qty', 'rate', 'disc', 'code', 'name', 'expiry') + ['r' => $r];
            }
            if ($msgs) {
                $this->fail($lines, $msgs);

                continue;
            }
            if (count($items) !== count($bill)) {
                continue;
            }

            $this->each($lines, function () use ($items, $first, $no, $date, $party, $partyText, $side, $warehouse, $paid, $account, $products, $parties, $categories) {
                if (! $party) {
                    $party = Party::create(['type' => $side, 'name' => $partyText, 'code' => app(\App\Services\SequenceService::class)->next($side)]);
                    $parties->remember($partyText, $side, $party);
                    $this->note(__('New :side: :n', ['side' => __($side), 'n' => $partyText]));
                }
                $lines = [];
                foreach ($items as $it) {
                    $product = $it['product'];
                    if (! $product) {
                        [$product] = $products->find($it['code'], $it['name']);
                    }
                    if (! $product) {
                        [$categoryId] = $categories->resolve(Importing::text($it['r']['category'] ?? ''), Importing::text($it['r']['subcategory'] ?? ''));
                        $product = Product::create(['name' => $it['name'], 'sku' => $it['code'] ?: null, 'category_id' => $categoryId,
                            'unit_id' => ($it['unit'] ?? Unit::where('short_name', 'pcs')->first() ?? Unit::first())->id,
                            'purchase_price' => $it['rate'], 'sale_price' => Importing::number($it['r']['sale_price'] ?? null) ?? 0]);
                        $products->add($product);
                        $this->note(__('New item: :n', ['n' => $it['name']]));
                    }
                    $lines[] = ['product_id' => $product->id, 'variant_id' => $it['variant']?->id, 'unit_id' => ($it['unit'] ?? $product->unit)->id ?? $product->unit_id,
                        'quantity' => $it['qty'], 'price' => $it['rate'], 'discount_percent' => $it['disc'] ?? 0,
                        'batch_no' => Importing::text($it['r']['batch_no'] ?? '') ?: null, 'expiry_date' => $it['expiry']?->toDateString()];
                }
                $data = ['date' => $date->toDateString(), 'party_id' => $party->id, 'warehouse_id' => $warehouse->id, 'reference' => $no,
                    'items' => $lines, 'other_charges' => Importing::number($first['freight'] ?? null) ?? 0,
                    'payments' => [['account_id' => $account->id, 'amount' => $paid]],
                    'notes' => Importing::text($first['notes'] ?? '') ?: null];
                app(InvoiceService::class)->save($this->type(), $data);
                $this->created();
            });
        }
    }
}
