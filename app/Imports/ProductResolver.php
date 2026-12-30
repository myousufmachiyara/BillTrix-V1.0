<?php

namespace App\Imports;

use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\ProductVariant;

/**
 * Finds a product (and variation) from what people type in a sheet: SKU, barcode or exact name.
 * All codes are loaded once, so big files don't cost a query per row.
 */
class ProductResolver
{
    /** lower-cased code => ['p'|'v'|'u', id, product_id] */
    private ?array $codes = null;

    private array $byName = [];

    private array $products = [];

    private array $variants = [];

    private function load(): void
    {
        if ($this->codes !== null) {
            return;
        }
        $this->codes = [];
        // Packs first, then variations, then products: a product's own code wins when codes clash.
        foreach (ProductUnit::whereHas('product')->whereNotNull('barcode')->get(['id', 'product_id', 'barcode']) as $u) {
            $this->codes['barcode'][mb_strtolower($u->barcode)] = ['u', $u->id, $u->product_id];
        }
        foreach (ProductVariant::get(['id', 'product_id', 'sku', 'barcode']) as $v) {
            $v->sku && $this->codes['sku'][mb_strtolower($v->sku)] = ['v', $v->id, $v->product_id];
            $v->barcode && $this->codes['barcode'][mb_strtolower($v->barcode)] = ['v', $v->id, $v->product_id];
        }
        foreach (Product::get(['id', 'sku', 'barcode', 'name']) as $p) {
            $p->sku && $this->codes['sku'][mb_strtolower($p->sku)] = ['p', $p->id, $p->id];
            $p->barcode && $this->codes['barcode'][mb_strtolower($p->barcode)] = ['p', $p->id, $p->id];
            $this->byName[mb_strtolower($p->name)][] = $p->id;
        }
    }

    /** @return array{0:?Product, 1:?ProductVariant} */
    public function find(string $code, string $name = ''): array
    {
        $this->load();
        $code = mb_strtolower(trim($code));
        $name = mb_strtolower(trim($name));
        if ($code !== '') {
            $hit = ($this->codes['sku'][$code] ?? null);
            // A product SKU beats a variation barcode, and so on.
            if (! $hit || $hit[0] !== 'p') {
                $bar = $this->codes['barcode'][$code] ?? null;
                $hit = $hit && $hit[0] === 'v' && (! $bar || $bar[0] !== 'p') ? $hit : ($bar ?? $hit);
            }
            if (! $hit) {
                return [null, null];
            }
            $product = $this->product($hit[2]);
            $variant = $hit[0] === 'v' ? ($this->variants[$hit[1]] ??= ProductVariant::find($hit[1])) : null;

            return [$product, $variant];
        }
        if ($name !== '' && count($this->byName[$name] ?? []) === 1) {
            return [$this->product($this->byName[$name][0]), null];
        }

        return [null, null];
    }

    private function product(int $id): ?Product
    {
        return $this->products[$id] ??= Product::find($id);
    }

    /** Record a product created during the import so later rows find it. */
    public function add(Product $product, ?ProductVariant $variant = null): void
    {
        $this->load();
        $this->products[$product->id] = $product;
        if ($variant) {
            $this->variants[$variant->id] = $variant;
            $variant->sku && $this->codes['sku'][mb_strtolower($variant->sku)] = ['v', $variant->id, $product->id];
            $variant->barcode && $this->codes['barcode'][mb_strtolower($variant->barcode)] = ['v', $variant->id, $product->id];

            return;
        }
        $product->sku && $this->codes['sku'][mb_strtolower($product->sku)] = ['p', $product->id, $product->id];
        $product->barcode && $this->codes['barcode'][mb_strtolower($product->barcode)] = ['p', $product->id, $product->id];
        $this->byName[mb_strtolower($product->name)][] = $product->id;
    }

    public function addPackBarcode(int $productId, string $barcode): void
    {
        $this->load();
        $this->codes['barcode'][mb_strtolower($barcode)] ??= ['u', 0, $productId];
    }

    /** Is this SKU / barcode used by anything other than the given product (its own code and packs don't count)? */
    public function isTaken(string $column, string $value, ?int $exceptProductId = null): bool
    {
        $this->load();
        $hit = $this->codes[$column][mb_strtolower(trim($value))] ?? null;
        if (! $hit) {
            return false;
        }

        return ! ($exceptProductId && $hit[0] !== 'v' && $hit[2] === $exceptProductId);
    }

    /** The product whose own SKU this is (not a variation's). */
    public function productBySku(string $sku): ?Product
    {
        $this->load();
        $hit = $this->codes['sku'][mb_strtolower(trim($sku))] ?? null;

        return $hit && $hit[0] === 'p' ? $this->product($hit[1]) : null;
    }

    /** One-off check without loading everything (used outside bulk loops). */
    public static function taken(string $column, string $value, ?Product $except = null): bool
    {
        if ($value === '') {
            return false;
        }

        return Product::where($column, $value)->when($except, fn ($q) => $q->whereKeyNot($except->id))->exists()
            || ProductVariant::where($column, $value)->whereHas('product')->exists()
            || ($column === 'barcode' && ProductUnit::where('barcode', $value)->whereHas('product', fn ($q) => $q->when($except, fn ($x) => $x->whereKeyNot($except->id)))->exists());
    }
}
