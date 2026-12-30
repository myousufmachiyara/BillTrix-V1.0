<?php

namespace App\Imports;

use App\Models\Party;
use App\Models\PartyPrice;
use App\Support\Importing;

class CustomerPricesImport extends Importer
{
    public function key(): string { return 'customer-prices'; }

    public function title(): string { return 'Customer-specific prices'; }

    public function permission(): string { return 'imports.parties'; }

    public function feature(): ?string { return 'customer_prices'; }

    public function description(): string
    {
        return 'Special agreed rates for a customer.';
    }

    public function columns(): array
    {
        return [
            ['Customer code', true, 'Or the exact customer name', 'C-1001'],
            ['Product SKU', true, 'SKU or barcode', 'OIL-001'],
            ['Price', true, 'Per base unit', 570],
        ];
    }

    public function existing(): ?int
    {
        return PartyPrice::whereHas('party')->count();
    }

    protected function import(array $rows): void
    {
        $products = new ProductResolver;
        $parties = new PartyResolver;
        foreach ($rows as $line => $r) {
            $msgs = $this->required($r, 'customer_code', 'product_sku', 'price');
            $party = $parties->find(Importing::text($r['customer_code'] ?? ''), 'customer');
            [$product, $variant] = $products->find(Importing::text($r['product_sku'] ?? ''));
            if (Importing::text($r['customer_code'] ?? '') !== '' && ! $party) {
                $msgs[] = __('No customer :c.', ['c' => $r['customer_code']]);
            }
            if (Importing::text($r['product_sku'] ?? '') !== '' && (! $product || $variant)) {
                $msgs[] = __('No product with SKU or barcode :s.', ['s' => $r['product_sku']]);
            }
            if (($r['price'] ?? '') !== '' && (Importing::number($r['price']) === null || Importing::number($r['price']) < 0)) {
                $msgs[] = __(':c must be a number of 0 or more.', ['c' => __('Price')]);
            }
            if ($msgs) {
                $this->fail($line, $msgs);

                continue;
            }
            $this->each($line, function () use ($r, $party, $product) {
                $price = PartyPrice::where('party_id', $party->id)->where('product_id', $product->id)->first();
                $price ? $price->update(['price' => Importing::number($r['price'])]) : PartyPrice::create(['party_id' => $party->id, 'product_id' => $product->id, 'price' => Importing::number($r['price'])]);
                $price ? $this->updated() : $this->created();
            });
        }
    }
}
