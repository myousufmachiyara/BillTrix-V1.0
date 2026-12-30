<?php

namespace App\Imports;

use App\Models\ProductUnit;
use App\Models\Unit;
use App\Support\Importing;

class PackingsImport extends Importer
{
    public function key(): string { return 'packings'; }

    public function title(): string { return 'Units & packing'; }

    public function permission(): string { return 'imports.products'; }

    public function feature(): ?string { return 'multi_unit'; }

    public function description(): string
    {
        return 'Cartons, boxes and dozens of a product, with how many base units each holds.';
    }

    public function columns(): array
    {
        return [
            ['Product SKU', true, 'SKU or barcode of the product', 'OIL-001'],
            ['Pack unit', true, 'e.g. ctn, box, dzn', 'ctn'],
            ['Contains', true, 'Base units in one pack, e.g. 12', 12],
            ['Barcode', false, 'Barcode printed on the pack', ''],
            ['Sale price', false, 'Fixed price for the whole pack; blank = Contains × unit price', 6900],
            ['Purchase price', false, 'Per pack', ''],
        ];
    }

    public function lists(): array
    {
        return ['Pack unit' => Unit::orderBy('name')->pluck('short_name')->all()];
    }

    public function existing(): ?int
    {
        return ProductUnit::whereHas('product')->count();
    }

    protected function import(array $rows): void
    {
        $units = Unit::all();
        $products = new ProductResolver;
        foreach ($rows as $line => $r) {
            $msgs = $this->required($r, 'product_sku', 'pack_unit', 'contains');
            [$product, $variant] = $products->find(Importing::text($r['product_sku'] ?? ''));
            $unit = $units->first(fn ($u) => strcasecmp($u->short_name, Importing::text($r['pack_unit'] ?? '')) === 0 || strcasecmp($u->name, Importing::text($r['pack_unit'] ?? '')) === 0);
            if (Importing::text($r['product_sku'] ?? '') !== '' && (! $product || $variant)) {
                $msgs[] = __('No product with SKU or barcode :s.', ['s' => $r['product_sku']]);
            }
            if (Importing::text($r['pack_unit'] ?? '') !== '' && ! $unit) {
                $msgs[] = __('Unit ":u" does not exist. Add it in the Units sheet or under Inventory → Units first.', ['u' => $r['pack_unit']]);
            }
            if (($c = Importing::number($r['contains'] ?? null)) !== null && $c <= 1) {
                $msgs[] = __('Contains must be more than 1.');
            }
            if ($product && $unit && $unit->id === $product->unit_id) {
                $msgs[] = __('A pack unit must differ from the base unit.');
            }
            if ($msgs) {
                $this->fail($line, $msgs);

                continue;
            }
            $this->each($line, function () use ($r, $line, $product, $unit) {
                $barcode = Importing::text($r['barcode'] ?? '');
                $pack = ProductUnit::where('product_id', $product->id)->where('unit_id', $unit->id)->first();
                if ($barcode !== '' && $barcode !== $pack?->barcode && ProductResolver::taken('barcode', $barcode)) {
                    $this->fail($line, __('Barcode :v is already used by another item.', ['v' => $barcode]));

                    return;
                }
                $values = ['factor' => Importing::number($r['contains']), 'barcode' => $barcode ?: $pack?->barcode,
                    'sale_price' => Importing::number($r['sale_price'] ?? null), 'purchase_price' => Importing::number($r['purchase_price'] ?? null)];
                if ($pack) {
                    if ((float) $pack->factor !== (float) $values['factor'] && $product->movements()->exists()) {
                        $this->fail($line, __('The pack size of an item with stock movements can\'t change.'));

                        return;
                    }
                    $pack->update($values);
                    $this->updated();
                } else {
                    $product->units()->create($values + ['unit_id' => $unit->id]);
                    $this->created();
                }
            });
        }
    }
}
