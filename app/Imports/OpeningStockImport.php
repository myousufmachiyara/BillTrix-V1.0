<?php

namespace App\Imports;

use App\Models\StockMovement;
use App\Models\Warehouse;
use App\Services\StockDocumentService;
use App\Support\Importing;
use App\Support\Tenant;

class OpeningStockImport extends Importer
{
    public function key(): string { return 'opening-stock'; }

    public function title(): string { return 'Opening stock'; }

    public function permission(): string { return 'imports.opening'; }

    public function needsDate(): bool { return true; }

    public function description(): string
    {
        return 'Quantity and cost of every item in each warehouse on your go-live date.';
    }

    public function columns(): array
    {
        $cols = [
            ['SKU', false, 'Product or variation SKU, or barcode', 'OIL-001'],
            ['Product name', false, 'Only when there is no SKU (exact name)', ''],
            ['Warehouse', false, 'Blank = default warehouse', ''],
            ['Quantity', true, 'In the base unit', 120],
            ['Unit cost', false, 'Per base unit; blank = purchase price', 515],
        ];
        if (Tenant::business()?->feature('batches')) {
            $cols[] = ['Batch no', false, 'Required for items that track batches', ''];
            $cols[] = ['Expiry date', false, 'e.g. 31-12-2027', ''];
        }

        return $cols;
    }

    public function notes(): array
    {
        return [
            'Stock is added on the opening date with the matching entry to Opening Balance Equity.',
            'The same item can be listed once per warehouse (and once per batch).',
        ];
    }

    public function lists(): array
    {
        return ['Warehouse' => Warehouse::where('is_active', true)->pluck('name')->all()];
    }

    public function existing(): ?int
    {
        return StockMovement::where('type', 'opening')->count();
    }

    protected function import(array $rows): void
    {
        $products = new ProductResolver;
        $warehouses = Warehouse::where('is_active', true)->get();
        $default = Warehouse::where('is_default', true)->value('id') ?? Warehouse::value('id');
        $byWarehouse = [];
        $seen = [];
        foreach ($rows as $line => $r) {
            $msgs = $this->required($r, 'quantity');
            $code = Importing::text($r['sku'] ?? '');
            $name = Importing::text($r['product_name'] ?? '');
            [$product, $variant] = $products->find($code, $name);
            if ($code === '' && $name === '') {
                $msgs[] = __('Give the SKU (or the product name).');
            } elseif (! $product) {
                $msgs[] = $code !== '' ? __('No product with SKU or barcode :s.', ['s' => $code]) : __('No single product is called ":n". Use its SKU.', ['n' => $name]);
            } elseif ($product->has_variants && ! $variant) {
                $msgs[] = __('":n" has variations: use the SKU of the variation.', ['n' => $product->name]);
            } elseif (! $product->track_stock) {
                $msgs[] = __('":n" does not track stock.', ['n' => $product->name]);
            }
            $qty = Importing::number($r['quantity'] ?? null);
            if (($r['quantity'] ?? '') !== '' && ($qty === null || $qty <= 0)) {
                $msgs[] = __('Quantity must be more than 0.');
            }
            if (($r['unit_cost'] ?? '') !== '' && $r['unit_cost'] !== null && (Importing::number($r['unit_cost']) === null || Importing::number($r['unit_cost']) < 0)) {
                $msgs[] = __(':c must be a number of 0 or more.', ['c' => __('Unit cost')]);
            }
            $wh = $default;
            if (($w = Importing::text($r['warehouse'] ?? '')) !== '') {
                $wh = $warehouses->first(fn ($x) => strcasecmp($x->name, $w) === 0)?->id;
                if (! $wh) {
                    $msgs[] = __('Warehouse ":w" does not exist.', ['w' => $w]);
                }
            }
            $batch = Importing::text($r['batch_no'] ?? '');
            $expiry = null;
            if ($product?->track_batches) {
                if ($batch === '') {
                    $msgs[] = __('":n" tracks batches: give the batch no.', ['n' => $product->name]);
                }
                if (($r['expiry_date'] ?? '') !== '' && $r['expiry_date'] !== null && ! ($expiry = Importing::date($r['expiry_date']))) {
                    $msgs[] = __('Expiry date is not a date (use 31-12-2027).');
                }
            }
            if ($product && $wh) {
                $key = $wh.'-'.$product->id.'-'.($variant?->id ?? 0).'-'.mb_strtolower($batch);
                if (isset($seen[$key])) {
                    $msgs[] = __('This item is already listed for the same warehouse (row :r).', ['r' => $seen[$key]]);
                }
                $seen[$key] = $line;
            }
            if ($msgs) {
                $this->fail($line, $msgs);

                continue;
            }
            $byWarehouse[$wh][] = ['product_id' => $product->id, 'variant_id' => $variant?->id, 'quantity' => $qty,
                'unit_cost' => Importing::number($r['unit_cost'] ?? null) ?? (float) ($variant?->purchasePrice() ?? $product->purchase_price),
                'batch_no' => $batch ?: null, 'expiry_date' => $expiry?->toDateString(), '_line' => $line];
        }
        if ($this->errors) {
            return;
        }
        foreach ($byWarehouse as $whId => $items) {
            // One adjustment per warehouse; batch items of the same product need separate documents (one line per product).
            foreach ($this->split($items) as $chunk) {
                $this->each(array_column($chunk, '_line'), function () use ($whId, $chunk) {
                    app(StockDocumentService::class)->adjust(['warehouse_id' => $whId, 'date' => $this->date(), 'type' => 'opening',
                        'notes' => __('Opening stock from spreadsheet import'), 'items' => array_map(fn ($i) => array_diff_key($i, ['_line' => 1]), $chunk)]);
                    $this->created(count($chunk));
                });
            }
        }
    }

    /** Each product (variation) may appear once per stock document. */
    private function split(array $items): array
    {
        $chunks = [];
        foreach ($items as $item) {
            $key = $item['product_id'].'-'.($item['variant_id'] ?? 0);
            for ($i = 0; isset($chunks[$i][$key]); $i++);
            $chunks[$i][$key] = $item;
        }

        return array_map('array_values', $chunks);
    }
}
