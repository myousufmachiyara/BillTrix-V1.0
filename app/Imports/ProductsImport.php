<?php

namespace App\Imports;

use App\Models\Product;
use App\Models\TaxRate;
use App\Models\Unit;
use App\Models\Warehouse;
use App\Services\StockDocumentService;
use App\Support\Importing;
use App\Support\Tenant;

class ProductsImport extends Importer
{
    public function key(): string { return 'products'; }

    public function title(): string { return 'Products'; }

    public function permission(): string { return 'imports.products'; }

    public function description(): string
    {
        return 'Items with category, prices, barcode and opening stock.';
    }

    public function needsDate(): bool { return true; }

    public function columns(): array
    {
        $cols = [
            ['Name', true, '', 'Cooking Oil 1L Pouch'],
            ['SKU', false, 'Your item code. A row with an existing SKU updates that product', 'OIL-001'],
            ['Barcode', false, '', '8964000100011'],
            ['Category', false, 'Created if new', 'Grocery'],
            ['Subcategory', false, 'Created if new', 'Cooking Oil'],
            ['Brand', false, '', 'Dalda'],
            ['Unit', true, 'Short name, e.g. pcs, kg, dzn (see Valid values)', 'pcs'],
            ['Purchase price', false, '', 520],
            ['Sale price', false, '', 585],
            ['Min sale price', false, 'Lowest price staff may sell at', ''],
            ['Reorder level', false, 'Low-stock alert below this quantity', 24],
            ['HS code', false, 'For FBR', '1507.9000'],
            ['Tax rate %', false, 'Must be set up under Settings → Tax rates', ''],
            ['Track stock', false, 'no for services', 'yes'],
            ['Description', false, '', ''],
            ['Opening qty', false, 'New products only; for existing items use the Opening stock sheet', 50],
            ['Opening cost', false, 'Per unit; blank = purchase price', 520],
            ['Warehouse', false, 'Blank = default warehouse', ''],
        ];
        if (Tenant::business()?->feature('batches')) {
            array_splice($cols, 14, 0, [['Batches', false, 'yes to track batch and expiry', 'no']]);
        }

        return $cols;
    }

    public function notes(): array
    {
        return [
            'Rows whose SKU already exists update that product; others are created.',
            'SKU and barcode must be unique across products, variations and packs.',
            'Products with sizes / colours: put the product here, then its variations in the Variations sheet.',
        ];
    }

    public function lists(): array
    {
        return ['Unit' => Unit::orderBy('name')->pluck('short_name')->all(), 'Tax rate %' => TaxRate::pluck('rate')->map(fn ($r) => (float) $r)->all(),
            'Warehouse' => Warehouse::where('is_active', true)->pluck('name')->all()];
    }

    public function existing(): ?int
    {
        return Product::count();
    }

    protected function import(array $rows): void
    {
        $units = Unit::all();
        $taxes = TaxRate::all();
        $warehouses = Warehouse::where('is_active', true)->get();
        $categories = new CategoryResolver;
        $index = new ProductResolver;
        $batches = Tenant::business()->feature('batches');
        $seen = ['sku' => [], 'barcode' => []];
        $opening = [];

        foreach ($rows as $line => $r) {
            $msgs = $this->required($r, 'name', 'unit');
            $sku = Importing::text($r['sku'] ?? '');
            $barcode = Importing::text($r['barcode'] ?? '');
            $unit = $units->first(fn ($u) => strcasecmp($u->short_name, Importing::text($r['unit'] ?? '')) === 0 || strcasecmp($u->name, Importing::text($r['unit'] ?? '')) === 0);
            if (Importing::text($r['unit'] ?? '') !== '' && ! $unit) {
                $msgs[] = __('Unit ":u" does not exist. Add it in the Units sheet or under Inventory → Units first.', ['u' => $r['unit']]);
            }
            foreach (['purchase_price', 'sale_price', 'min_sale_price', 'reorder_level', 'opening_qty', 'opening_cost', 'tax_rate'] as $k) {
                if (($r[$k] ?? '') !== '' && $r[$k] !== null && (Importing::number($r[$k]) === null || Importing::number($r[$k]) < 0)) {
                    $msgs[] = __(':c must be a number of 0 or more.', ['c' => __($this->headingFor($k))]);
                }
            }
            $tax = null;
            if (Importing::number($r['tax_rate'] ?? null)) {
                $tax = $taxes->first(fn ($t) => abs((float) $t->rate - Importing::number($r['tax_rate'])) < 0.0001);
                if (! $tax) {
                    $msgs[] = __('No tax rate of :r% is set up.', ['r' => $r['tax_rate']]);
                }
            }
            foreach (['track_stock', 'batches'] as $k) {
                if (! Importing::isYesNo($r[$k] ?? null)) {
                    $msgs[] = __(':c must be yes or no.', ['c' => __($this->headingFor($k))]);
                }
            }
            $wh = null;
            if (($w = Importing::text($r['warehouse'] ?? '')) !== '') {
                $wh = $warehouses->first(fn ($x) => strcasecmp($x->name, $w) === 0);
                if (! $wh) {
                    $msgs[] = __('Warehouse ":w" does not exist.', ['w' => $w]);
                }
            }
            foreach (['sku' => $sku, 'barcode' => $barcode] as $col => $v) {
                if ($v !== '' && isset($seen[$col][mb_strtolower($v)])) {
                    $msgs[] = __(':c :v is in the file twice (row :r).', ['c' => strtoupper($col) === 'SKU' ? 'SKU' : __('Barcode'), 'v' => $v, 'r' => $seen[$col][mb_strtolower($v)]]);
                }
                if ($v !== '') {
                    $seen[$col][mb_strtolower($v)] = $line;
                }
            }
            if (mb_strlen($sku) > 50 || mb_strlen($barcode) > 64 || mb_strlen((string) ($r['name'] ?? '')) > 150) {
                $msgs[] = __('Name, SKU or barcode is too long.');
            }
            if ($msgs) {
                $this->fail($line, $msgs);

                continue;
            }

            $this->each($line, function () use ($r, $line, $sku, $barcode, $unit, $tax, $wh, $categories, $index, $batches, &$opening) {
                $product = $sku !== '' ? $index->productBySku($sku) : null;
                if ($barcode !== '' && $index->isTaken('barcode', $barcode, $product?->id)) {
                    $this->fail($line, __('Barcode :v is already used by another item.', ['v' => $barcode]));

                    return;
                }
                if (! $product && $sku !== '' && $index->isTaken('sku', $sku)) {
                    $this->fail($line, __('SKU :v is already used by a variation.', ['v' => $sku]));

                    return;
                }
                [$categoryId, $made] = $categories->resolve(Importing::text($r['category'] ?? ''), Importing::text($r['subcategory'] ?? ''));
                if ($made) {
                    $this->note(__('New categories are created.'));
                }
                $hs = $r['hs_code'] ?? null;
                $values = array_filter([
                    'name' => Importing::text($r['name']),
                    'barcode' => $barcode ?: null,
                    'category_id' => $categoryId,
                    'brand' => Importing::text($r['brand'] ?? '') ?: null,
                    'unit_id' => $unit->id,
                    'purchase_price' => Importing::number($r['purchase_price'] ?? null),
                    'sale_price' => Importing::number($r['sale_price'] ?? null),
                    'min_sale_price' => Importing::number($r['min_sale_price'] ?? null),
                    'reorder_level' => Importing::number($r['reorder_level'] ?? null),
                    // Excel turns 3401.1100 into the number 3401.11; HS codes always have four decimals.
                    'hs_code' => $hs !== null && $hs !== '' ? (is_numeric($hs) && ! is_string($hs) ? sprintf('%.4f', $hs) : (string) $hs) : null,
                    'tax_rate_id' => $tax?->id,
                    'description' => Importing::text($r['description'] ?? '') ?: null,
                ], fn ($v) => $v !== null && $v !== '');
                if (($r['track_stock'] ?? '') !== '' && $r['track_stock'] !== null) {
                    $values['track_stock'] = Importing::yes($r['track_stock'], true);
                }
                if ($batches && ($r['batches'] ?? '') !== '' && $r['batches'] !== null) {
                    $values['track_batches'] = Importing::yes($r['batches']);
                }

                if ($product) {
                    if ($product->movements()->exists()) {
                        if ((int) $values['unit_id'] !== (int) $product->unit_id) {
                            $this->note(__('The unit of items that already have stock movements is not changed.'));
                        }
                        unset($values['unit_id'], $values['track_stock']);
                    }
                    $product->update($values);
                    $index->add($product);
                    $this->updated();
                } else {
                    $product = Product::create($values + ['sku' => $sku ?: null]);
                    $index->add($product);
                    $this->created();
                    $qty = Importing::number($r['opening_qty'] ?? null);
                    if ($qty > 0 && $product->track_stock) {
                        if ($product->track_batches) {
                            $this->fail($line, __('This item tracks batches: put its opening stock in the Opening stock sheet with a batch number.'));

                            return;
                        }
                        $opening[$wh?->id ?? 0][] = ['product_id' => $product->id, 'quantity' => $qty,
                            'unit_cost' => Importing::number($r['opening_cost'] ?? null) ?? (float) $product->purchase_price, '_line' => $line];
                    }
                }
            });
        }

        $default = Warehouse::where('is_default', true)->value('id') ?? Warehouse::value('id');
        foreach ($opening as $whId => $items) {
            $this->each(array_column($items, '_line'), fn () => app(StockDocumentService::class)->adjust([
                'warehouse_id' => $whId ?: $default, 'date' => $this->date(), 'type' => 'opening',
                'notes' => __('Opening stock from spreadsheet import'), 'items' => array_map(fn ($i) => array_diff_key($i, ['_line' => 1]), $items)]));
        }
    }
}
