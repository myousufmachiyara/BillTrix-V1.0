<?php

namespace App\Services;

use App\Models\DeliveryItem;
use App\Models\InvoiceItem;
use App\Models\OrderItem;
use App\Models\Party;
use App\Models\PartyPrice;
use App\Support\Tenant;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Selling at the set price. Users without `sales.change_price` must sell every line at its list price
 * (customer price → price level → product default, or the price already agreed on the order / original
 * invoice) with no line or bill discount. Checked on the server so a changed browser can't get round it.
 * For users who may change prices, the changes are returned so they can go in the audit trail.
 */
class PriceGuard
{
    /** Round-off a cashier may still use to reach a round number (Rs). */
    public const ROUND_OFF_LIMIT = 10;

    /**
     * @param  Collection  $lines  calculated lines (product, variant, unit_id, factor, price, discount_percent, + link ids)
     * @return array<int, array> price changes made by a permitted user: [line, name, list, charged, discount]
     */
    public function check(Party $party, Collection $lines, array $data, ?int $quotationId = null): array
    {
        if (! auth()->hasUser()) {
            return []; // system jobs (imports, demo data) are not counter sales
        }
        $mayChange = auth()->user()->can('sales.change_price');
        $expected = $this->expected($party, $lines, $quotationId);
        $changes = [];

        foreach ($lines->values() as $i => $l) {
            $list = $expected[$i];
            $priceChanged = $list['price'] !== null && abs((float) $l['price'] - $list['price']) > 0.0051;
            $discChanged = abs((float) $l['discount_percent'] - $list['discount']) > 0.0001;
            if (! $priceChanged && ! $discChanged) {
                continue;
            }
            if (! $mayChange) {
                throw ValidationException::withMessages(["items.$i.price" => __('You can\'t change the price or discount of ":name". It sells at :price.', [
                    'name' => $l['variant'] ? $l['product']->name.' — '.$l['variant']->name : $l['product']->name,
                    'price' => number_format((float) $list['price'], 2),
                ])]);
            }
            $changes[] = ['line' => $i + 1, 'name' => $l['variant'] ? $l['product']->name.' — '.$l['variant']->name : $l['product']->name,
                'list_price' => $list['price'], 'charged' => (float) $l['price'], 'discount_percent' => (float) $l['discount_percent']];
        }

        if (! $mayChange) {
            if ((float) ($data['discount'] ?? 0) > 0) {
                throw ValidationException::withMessages(['discount' => __('You can\'t give a bill discount.')]);
            }
            if (abs((float) ($data['round_off'] ?? 0)) > self::ROUND_OFF_LIMIT) {
                throw ValidationException::withMessages(['round_off' => __('Round-off can\'t be more than :n.', ['n' => self::ROUND_OFF_LIMIT])]);
            }
        }

        return $changes;
    }

    /** The price and discount each line should carry. */
    private function expected(Party $party, Collection $lines, ?int $quotationId): array
    {
        $business = Tenant::business();
        $special = $business->feature('customer_prices')
            ? PartyPrice::where('party_id', $party->id)->whereIn('product_id', $lines->pluck('product_id'))->pluck('price', 'product_id')
            : collect();
        $orderItems = OrderItem::whereIn('id', $lines->pluck('order_item_id')->filter())->get()->keyBy('id');
        $deliveryOrder = DeliveryItem::whereIn('id', $lines->pluck('delivery_item_id')->filter())->pluck('order_item_id', 'id');
        $orderItems = $orderItems->union(OrderItem::whereIn('id', $deliveryOrder->filter()->values())->get()->keyBy('id'));
        $originals = InvoiceItem::whereIn('id', $lines->pluck('source_item_id')->filter())->get()->keyBy('id');
        $quoted = $quotationId
            ? OrderItem::where('order_id', $quotationId)->get()->keyBy(fn ($q) => $q->product_id.'-'.($q->variant_id ?? 0).'-'.$q->unit_id)
            : collect();

        return $lines->values()->map(function ($l) use ($party, $special, $orderItems, $deliveryOrder, $originals, $quoted) {
            // Already agreed: the order line, the original invoice line (returns) or the quotation being converted.
            $agreed = ($l['order_item_id'] ?? null) ? $orderItems->get($l['order_item_id'])
                : (($l['delivery_item_id'] ?? null) && ($oi = $deliveryOrder->get($l['delivery_item_id'])) ? $orderItems->get($oi)
                : (($l['source_item_id'] ?? null) ? $originals->get($l['source_item_id'])
                : $quoted->get($l['product_id'].'-'.($l['variant_id'] ?? 0).'-'.$l['unit_id'])));
            if ($agreed) {
                return ['price' => round((float) $agreed->price, 4), 'discount' => (float) $agreed->discount_percent];
            }

            return ['price' => round($this->listPrice($party, $l, $special->get($l['product_id'])), 4), 'discount' => 0.0];
        })->all();
    }

    /** Same rule as the sale screens: a fixed pack price, else the base-unit price × pack size. */
    private function listPrice(Party $party, array $l, $special): float
    {
        $product = $l['product'];
        $customer = $special !== null ? (float) $special : null;
        $base = $product->priceFor($party->price_level_id, $customer, $l['variant']);

        if ($customer === null && (int) $l['unit_id'] !== (int) $product->unit_id) {
            $pack = $product->units->firstWhere('unit_id', (int) $l['unit_id']);
            if ($pack && $pack->sale_price !== null) {
                return (float) $pack->sale_price;
            }
        }

        return $base * (float) $l['factor'];
    }
}
