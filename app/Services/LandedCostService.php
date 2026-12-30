<?php

namespace App\Services;

use App\Models\Account;
use App\Models\Invoice;
use App\Models\LandedCost;
use App\Models\Party;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\StockBalance;
use App\Models\StockMovement;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Extra purchase expenses (customs, transport, clearing, loading …) added after the bill.
 *
 * The total is spread over the bills' lines by value or quantity. For items still in stock the share raises their
 * average cost (Dr Stock); the share for units already sold goes to cost of goods sold. Each charge is owed to a
 * supplier (Cr Payable) or paid now from cash / bank.
 */
class LandedCostService
{
    public function __construct(private SequenceService $sequences, private LedgerService $ledger) {}

    /**
     * @param  array  $data  date, method, notes, invoice_ids[], charges[]: description, amount, party_id | account_id
     */
    public function create(array $data): LandedCost
    {
        return DB::transaction(function () use ($data) {
            $invoices = Invoice::with('items.product')->where('type', 'purchase')->whereIn('id', $data['invoice_ids'] ?? [])->get();
            if ($invoices->isEmpty() || $invoices->count() !== count(array_unique($data['invoice_ids']))) {
                throw ValidationException::withMessages(['invoice_ids' => __('Choose the purchase bills these expenses belong to.')]);
            }
            $charges = collect($data['charges'] ?? [])->filter(fn ($c) => (float) ($c['amount'] ?? 0) > 0)->values();
            if ($charges->isEmpty()) {
                throw ValidationException::withMessages(['charges' => __('Add at least one expense with an amount.')]);
            }
            foreach ($charges as $i => $c) {
                if (empty($c['party_id']) === empty($c['account_id'])) {
                    throw ValidationException::withMessages(["charges.$i.party_id" => __('For each expense choose who it is owed to, or the cash / bank account it was paid from.')]);
                }
                if (! empty($c['party_id']) && ! Party::suppliers()->whereKey($c['party_id'])->exists()) {
                    throw ValidationException::withMessages(["charges.$i.party_id" => __('Choose a supplier.')]);
                }
                if (! empty($c['account_id']) && ! Account::cashOrBank()->whereKey($c['account_id'])->exists()) {
                    throw ValidationException::withMessages(["charges.$i.account_id" => __('Choose a cash or bank account for the payment.')]);
                }
            }
            $method = ($data['method'] ?? 'value') === 'quantity' ? 'quantity' : 'value';
            $lines = $invoices->flatMap->items->values();
            $weights = $lines->map(fn ($l) => $method === 'quantity' ? (float) $l->base_quantity : round((float) $l->unit_cost * (float) $l->base_quantity, 4));
            if ($weights->sum() <= 0) {
                throw ValidationException::withMessages(['method' => __('These bills have no value to spread the expenses over. Try by quantity.')]);
            }
            $total = round($charges->sum(fn ($c) => (float) $c['amount']), 2);

            $doc = LandedCost::create([
                'branch_id' => $invoices->first()->branch_id,
                'number' => $this->sequences->next('landed_cost'),
                'date' => $data['date'],
                'method' => $method,
                'total' => $total,
                'notes' => $data['notes'] ?? null,
                'last_movement_id' => (int) StockMovement::max('id'),
                'created_by' => auth()->id(),
            ]);
            $doc->invoices()->sync($invoices->pluck('id'));
            foreach ($charges as $c) {
                $doc->charges()->create(['description' => mb_substr((string) ($c['description'] ?? ''), 0, 120) ?: __('Expense'), 'amount' => round((float) $c['amount'], 2),
                    'party_id' => ($c['party_id'] ?? null) ?: null, 'account_id' => ($c['account_id'] ?? null) ?: null]);
            }

            // Shares, rounded to paisa with the remainder on the biggest line.
            $shares = $weights->map(fn ($w) => round($total * $w / $weights->sum(), 2))->all();
            $shares[$weights->search($weights->max())] += round($total - array_sum($shares), 2);

            $toStock = $toCogs = 0.0;
            $left = []; // units still in stock per product/variation, shared out over its lines
            foreach ($lines as $i => $line) {
                $share = round($shares[$i], 2);
                if ($share == 0.0) {
                    continue;
                }
                $product = Product::whereKey($line->product_id)->lockForUpdate()->first();
                $variant = $line->variant_id ? ProductVariant::whereKey($line->variant_id)->lockForUpdate()->first() : null;
                // Only warehouses that actually hold the item carry the extra cost.
                $balances = $product->track_stock ? StockBalance::where('product_id', $product->id)->where('variant_id', (int) $variant?->id)->where('quantity', '>', 0)->get() : collect();
                $onHand = (float) $balances->sum('quantity');
                $qty = (float) $line->base_quantity;
                $key = $product->id.'-'.(int) $variant?->id;
                $left[$key] ??= max($onHand, 0);
                $inStock = $qty > 0 ? min($left[$key], $qty) : 0.0;
                $left[$key] -= $inStock;
                $stockPart = $product->track_stock && $onHand > 0 ? round($share * $inStock / $qty, 2) : 0.0;
                if ($stockPart > 0) {
                    $holder = $variant ?? $product;
                    $old = (float) $holder->avg_cost;
                    $holder->avg_cost = round($old + $stockPart / $onHand, 4);
                    $holder->saveQuietly();
                    if ($variant) {
                        $this->refreshProductCost($product);
                    }
                    // Revalue what's on the shelf: out at the old cost, back in at the new one (quantity unchanged),
                    // so the stock book's value always equals the Stock account.
                    foreach ($balances as $b) {
                        foreach ([[-1, $old], [1, (float) $holder->avg_cost]] as [$sign, $cost]) {
                            StockMovement::create(['product_id' => $product->id, 'variant_id' => $variant?->id, 'warehouse_id' => $b->warehouse_id, 'date' => $doc->date,
                                'type' => 'landed_cost', 'quantity' => $sign * (float) $b->quantity, 'unit_cost' => $cost, 'source_type' => $doc->getMorphClass(), 'source_id' => $doc->id]);
                        }
                    }
                }
                $doc->items()->create(['invoice_item_id' => $line->id, 'product_id' => $product->id, 'variant_id' => $variant?->id, 'quantity' => $qty,
                    'share' => $share, 'on_hand' => $onHand, 'to_stock' => $stockPart, 'to_cogs' => round($share - $stockPart, 2)]);
                $toStock += $stockPart;
                $toCogs += $share - $stockPart;
            }
            // The shelf value moved by what the movements say (avg cost is kept to 4 decimals); any paisa left over goes to cost of sales.
            $revalued = round((float) StockMovement::where('source_type', $doc->getMorphClass())->where('source_id', $doc->id)->selectRaw('COALESCE(SUM(quantity * unit_cost), 0) v')->value('v'), 2);
            $toCogs += $toStock - $revalued;
            $toStock = $revalued;
            $doc->update(['to_stock' => round($toStock, 2), 'to_cogs' => round($toCogs, 2)]);

            $entry = [['account' => 'inventory', 'debit' => round($toStock, 2)], ['account' => 'cogs', 'debit' => round($toCogs, 2)]];
            foreach ($doc->charges as $c) {
                $entry[] = $c->party_id
                    ? ['account' => 'payable', 'party_id' => $c->party_id, 'credit' => (float) $c->amount, 'memo' => $c->description]
                    : ['account' => (int) $c->account_id, 'credit' => (float) $c->amount, 'memo' => $c->description];
            }
            $this->ledger->post([
                'type' => 'stock', 'date' => $doc->date->toDateString(), 'source' => $doc, 'branch_id' => $doc->branch_id, 'reference' => $doc->number,
                'narration' => __('Purchase expenses :n on :bills', ['n' => $doc->number, 'bills' => $invoices->pluck('number')->implode(', ')]),
            ], $entry);

            return $doc;
        });
    }

    /** Undo, as long as none of its items has moved since (then the extra cost has already flowed into sales). */
    public function delete(LandedCost $doc): void
    {
        DB::transaction(function () use ($doc) {
            $productIds = $doc->items()->pluck('product_id');
            if (StockMovement::whereIn('product_id', $productIds)->where('id', '>', $doc->last_movement_id)
                ->where(fn ($q) => $q->where('source_type', '!=', $doc->getMorphClass())->orWhere('source_id', '!=', $doc->id))->exists()) {
                throw ValidationException::withMessages(['landed_cost' => __('Items on these bills have been sold or moved since, so these expenses can no longer be deleted. Record a correction (journal voucher) instead.')]);
            }
            foreach ($doc->items()->where('to_stock', '>', 0)->get() as $item) {
                $product = Product::whereKey($item->product_id)->lockForUpdate()->first();
                $variant = $item->variant_id ? ProductVariant::whereKey($item->variant_id)->lockForUpdate()->first() : null;
                $holder = $variant ?? $product;
                $holder->avg_cost = max(0, round((float) $holder->avg_cost - (float) $item->to_stock / max((float) $item->on_hand, 0.0001), 4));
                $holder->saveQuietly();
                if ($variant) {
                    $this->refreshProductCost($product);
                }
            }
            StockMovement::where('source_type', $doc->getMorphClass())->where('source_id', $doc->id)->get()->each->delete();
            $this->ledger->deleteForSource($doc);
            $doc->delete();
        });
    }

    private function refreshProductCost(Product $product): void
    {
        $row = StockBalance::query()->join('product_variants', 'product_variants.id', '=', 'stock_balances.variant_id')
            ->where('stock_balances.product_id', $product->id)->where('stock_balances.quantity', '>', 0)
            ->selectRaw('SUM(stock_balances.quantity) AS qty, SUM(stock_balances.quantity * product_variants.avg_cost) AS value')->first();
        if ((float) $row?->qty > 0) {
            $product->avg_cost = round((float) $row->value / (float) $row->qty, 4);
            $product->saveQuietly();
        }
    }
}
