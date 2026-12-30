<?php

namespace App\Imports;

use App\Models\AttributeValue;
use App\Models\Product;
use App\Models\ProductAttribute;
use App\Models\Unit;
use App\Models\Warehouse;
use App\Services\StockDocumentService;
use App\Services\VariantService;
use App\Support\Importing;

class VariantsImport extends Importer
{
    public function key(): string { return 'variants'; }

    public function title(): string { return 'Product variations'; }

    public function permission(): string { return 'imports.products'; }

    public function feature(): ?string { return 'variants'; }

    public function needsDate(): bool { return true; }

    public function description(): string
    {
        return 'Sizes, colours and other options: one row per variation, each with its own SKU, barcode, price and stock.';
    }

    public function columns(): array
    {
        return [
            ['Product SKU', true, 'The main product. Created if new (give its name)', 'KRT-101'],
            ['Product name', false, 'Needed when the product is new', 'Lawn Kurta'],
            ['Category', false, 'For a new product', 'Garments'],
            ['Subcategory', false, '', 'Ladies Kurta'],
            ['Unit', false, 'For a new product; blank = pcs', 'pcs'],
            ['Option 1', true, 'e.g. Size', 'Size'],
            ['Value 1', true, 'e.g. M', 'M'],
            ['Option 2', false, 'e.g. Colour', 'Colour'],
            ['Value 2', false, '', 'Red'],
            ['Option 3', false, '', ''],
            ['Value 3', false, '', ''],
            ['Variation SKU', false, 'Blank = made from the product SKU and values (KRT-101-M-RED)', ''],
            ['Barcode', false, 'Blank = generated', ''],
            ['Purchase price', false, 'Blank = product price', 1200],
            ['Sale price', false, 'Blank = product price', 1850],
            ['Reorder level', false, '', 5],
            ['Opening qty', false, 'New variations only', 10],
            ['Opening cost', false, 'Per piece; blank = purchase price', ''],
            ['Warehouse', false, 'Blank = default warehouse', ''],
        ];
    }

    public function examples(): array
    {
        $row = fn ($size, $colour, $qty) => ['KRT-101', 'Lawn Kurta', 'Garments', 'Ladies Kurta', 'pcs', 'Size', $size, 'Colour', $colour, '', '', '', '', 1200, 1850, 5, $qty, '', ''];

        return [$row('S', 'Red', 6), $row('M', 'Red', 10), $row('L', 'Blue', 4)];
    }

    public function notes(): array
    {
        return [
            'Rows with the same Product SKU are one product. Options and values are created if new.',
            'A row matching an existing variation (same values or same SKU) updates it; variations not in the file are left alone.',
            'A product that already has stock without variations cannot be split into variations here.',
        ];
    }

    public function lists(): array
    {
        return ['Options already in BillTrix' => ProductAttribute::orderBy('sort')->pluck('name')->all(), 'Unit' => Unit::orderBy('name')->pluck('short_name')->all()];
    }

    public function existing(): ?int
    {
        return \App\Models\ProductVariant::count();
    }

    protected function import(array $rows): void
    {
        $groups = [];
        foreach ($rows as $line => $r) {
            $msgs = $this->required($r, 'product_sku', 'option_1', 'value_1');
            foreach ([2, 3] as $n) {
                if ((Importing::text($r["option_{$n}"] ?? '') === '') !== (Importing::text($r["value_{$n}"] ?? '') === '')) {
                    $msgs[] = __('Option :n and Value :n go together.', ['n' => $n]);
                }
            }
            $opts = array_filter([Importing::text($r['option_1'] ?? ''), Importing::text($r['option_2'] ?? ''), Importing::text($r['option_3'] ?? '')]);
            if (count(array_unique(array_map('mb_strtolower', $opts))) !== count($opts)) {
                $msgs[] = __('Each option can be used once per row.');
            }
            foreach (['purchase_price', 'sale_price', 'reorder_level', 'opening_qty', 'opening_cost'] as $k) {
                if (($r[$k] ?? '') !== '' && $r[$k] !== null && (Importing::number($r[$k]) === null || Importing::number($r[$k]) < 0)) {
                    $msgs[] = __(':c must be a number of 0 or more.', ['c' => __($this->headingFor($k))]);
                }
            }
            if ($msgs) {
                $this->fail($line, $msgs);

                continue;
            }
            $groups[mb_strtolower(Importing::text($r['product_sku']))][$line] = $r;
        }

        $warehouses = Warehouse::where('is_active', true)->get();
        $default = Warehouse::where('is_default', true)->value('id') ?? Warehouse::value('id');
        $categories = new CategoryResolver;
        $opening = [];

        foreach ($groups as $group) {
            $lines = array_keys($group);
            $first = reset($group);
            $this->each($lines, function () use ($group, $lines, $first, $warehouses, $default, $categories, &$opening) {
                $sku = Importing::text($first['product_sku']);
                $product = Product::where('sku', $sku)->first();
                if (! $product) {
                    if (ProductResolver::taken('sku', $sku)) {
                        $this->fail($lines, __('SKU :v belongs to a variation, not a product.', ['v' => $sku]));

                        return;
                    }
                    $name = Importing::text($first['product_name'] ?? '');
                    if ($name === '') {
                        $this->fail($lines, __('Product :s does not exist: give its Product name to create it.', ['s' => $sku]));

                        return;
                    }
                    $unitText = Importing::text($first['unit'] ?? '') ?: 'pcs';
                    $unit = Unit::all()->first(fn ($u) => strcasecmp($u->short_name, $unitText) === 0 || strcasecmp($u->name, $unitText) === 0);
                    if (! $unit) {
                        $this->fail($lines, __('Unit ":u" does not exist. Add it in the Units sheet or under Inventory → Units first.', ['u' => $unitText]));

                        return;
                    }
                    [$categoryId] = $categories->resolve(Importing::text($first['category'] ?? ''), Importing::text($first['subcategory'] ?? ''));
                    $product = Product::create(['name' => $name, 'sku' => $sku, 'unit_id' => $unit->id, 'category_id' => $categoryId, 'has_variants' => true,
                        'purchase_price' => Importing::number($first['purchase_price'] ?? null) ?? 0, 'sale_price' => Importing::number($first['sale_price'] ?? null) ?? 0]);
                    $this->note(__('New products are created for Product SKUs that did not exist.'));
                } elseif (! $product->has_variants) {
                    if ($product->movements()->exists()) {
                        $this->fail($lines, __('":n" already has stock without variations, so it can\'t be split here.', ['n' => $product->name]));

                        return;
                    }
                    $product->update(['has_variants' => true]);
                }

                $existing = $product->variants()->with('values')->get();
                $byCombo = $existing->keyBy(fn ($v) => $v->values->pluck('id')->sort()->implode('-'));
                $sync = [];
                $fileRows = [];
                foreach ($group as $line => $r) {
                    $ids = [];
                    foreach ([1, 2, 3] as $n) {
                        $opt = Importing::text($r["option_{$n}"] ?? '');
                        if ($opt === '') {
                            continue;
                        }
                        $attr = ProductAttribute::all()->first(fn ($a) => mb_strtolower($a->name) === mb_strtolower($opt))
                            ?? ProductAttribute::create(['name' => mb_substr($opt, 0, 60), 'sort' => ProductAttribute::count()]);
                        $val = Importing::text($r["value_{$n}"]);
                        $value = AttributeValue::where('attribute_id', $attr->id)->get()->first(fn ($v) => mb_strtolower($v->value) === mb_strtolower($val))
                            ?? AttributeValue::create(['attribute_id' => $attr->id, 'value' => mb_substr($val, 0, 60), 'sort' => AttributeValue::where('attribute_id', $attr->id)->count()]);
                        $ids[] = $value->id;
                    }
                    sort($ids);
                    $combo = implode('-', $ids);
                    $vsku = Importing::text($r['variation_sku'] ?? '');
                    $match = $byCombo->get($combo) ?? ($vsku !== '' ? $existing->first(fn ($v) => strcasecmp((string) $v->sku, $vsku) === 0) : null);
                    $fileRows[$line] = ['combo' => $combo, 'new' => ! $match];
                    $sync[$match ? 'id'.$match->id : 'line'.$line] = [
                        'id' => $match?->id, 'value_ids' => $ids,
                        'sku' => $vsku ?: $match?->sku, 'barcode' => Importing::text($r['barcode'] ?? '') ?: $match?->barcode,
                        'sale_price' => Importing::number($r['sale_price'] ?? null) ?? $match?->sale_price,
                        'purchase_price' => Importing::number($r['purchase_price'] ?? null) ?? $match?->purchase_price,
                        'reorder_level' => Importing::number($r['reorder_level'] ?? null) ?? $match?->reorder_level,
                        'is_active' => true,
                    ];
                    $match ? $this->updated() : $this->created();
                }
                // Variations not in the file stay exactly as they are.
                foreach ($existing as $v) {
                    $sync['id'.$v->id] ??= ['id' => $v->id, 'value_ids' => $v->values->pluck('id')->all(), 'sku' => $v->sku, 'barcode' => $v->barcode,
                        'sale_price' => $v->sale_price, 'purchase_price' => $v->purchase_price, 'reorder_level' => $v->reorder_level, 'is_active' => $v->is_active];
                }
                app(VariantService::class)->sync($product, array_values($sync));

                if (! $product->track_stock) {
                    return;
                }
                $saved = $product->variants()->with('values')->get()->keyBy(fn ($v) => $v->values->pluck('id')->sort()->implode('-'));
                foreach ($group as $line => $r) {
                    $qty = Importing::number($r['opening_qty'] ?? null);
                    if (! $fileRows[$line]['new'] || ! $qty) {
                        continue;
                    }
                    $w = Importing::text($r['warehouse'] ?? '');
                    $wh = $w === '' ? $default : $warehouses->first(fn ($x) => strcasecmp($x->name, $w) === 0)?->id;
                    if (! $wh) {
                        $this->fail($line, __('Warehouse ":w" does not exist.', ['w' => $w]));

                        continue;
                    }
                    $variant = $saved[$fileRows[$line]['combo']];
                    $opening[$wh][] = ['product_id' => $product->id, 'variant_id' => $variant->id, 'quantity' => $qty,
                        'unit_cost' => Importing::number($r['opening_cost'] ?? null) ?? (float) ($variant->purchase_price ?? $product->purchase_price), '_line' => $line];
                }
            });
        }

        foreach ($opening as $whId => $items) {
            $this->each(array_column($items, '_line'), fn () => app(StockDocumentService::class)->adjust([
                'warehouse_id' => $whId, 'date' => $this->date(), 'type' => 'opening',
                'notes' => __('Opening stock from spreadsheet import'), 'items' => array_map(fn ($i) => array_diff_key($i, ['_line' => 1]), $items)]));
        }
    }
}
