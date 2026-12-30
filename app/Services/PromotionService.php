<?php

namespace App\Services;

use App\Models\Category;
use App\Models\Product;
use App\Models\Promotion;
use App\Support\Tenant;
use Illuminate\Support\Collection;

/**
 * The offer engine. public/assets/js/pos.js has the same rules (window.POS.offers) so the counter shows the same price
 * the server saves.
 *
 * Line offers (% off, buy X get Y): each line gets its best offer; a line discount the user typed wins if it is bigger.
 * Bill offers (% off a bill of at least Rs N): the best one, on the total after line discounts.
 */
class PromotionService
{
    private ?Collection $running = null;

    public function enabled(): bool
    {
        return (bool) Tenant::business()?->feature('promotions');
    }

    /** Running offers in the shape the POS uses (also cached for offline selling). */
    public function forPos(?string $date = null): array
    {
        if (! $this->enabled()) {
            return [];
        }
        $children = Category::whereNotNull('parent_id')->get(['id', 'parent_id'])->groupBy('parent_id');

        return $this->running($date)->map(fn (Promotion $p) => [
            'id' => $p->id, 'name' => $p->name, 'type' => $p->type, 'value' => (float) $p->value, 'applies_to' => $p->applies_to,
            'category_ids' => $p->category_id ? [$p->category_id, ...($children[$p->category_id] ?? collect())->pluck('id')->all()] : [],
            'product_ids' => $p->applies_to === 'products' ? $p->products->pluck('id')->all() : [],
            'buy_qty' => (float) $p->buy_qty, 'get_qty' => (float) $p->get_qty, 'min_amount' => (float) $p->min_amount,
            'starts_on' => $p->starts_on?->toDateString(), 'ends_on' => $p->ends_on?->toDateString(),
        ])->values()->all();
    }

    private function running(?string $date = null): Collection
    {
        if ($date !== null) {
            return Promotion::with('products:id')->running($date)->orderBy('id')->get();
        }

        return $this->running ??= Promotion::with('products:id')->running()->orderBy('id')->get();
    }

    /**
     * Line offers.
     *
     * @param  array  $items  invoice items as posted (product_id, quantity, discount_percent …)
     * @return array{items: array, uses: array<int, float>, changed: bool} uses: promotion id => line index, filled later with amounts
     */
    public function applyToLines(array $items, string $date): array
    {
        $offers = $this->running($date)->whereIn('type', ['percent', 'buy_get']);
        $applied = [];
        $changed = false;
        if ($offers->isEmpty()) {
            return ['items' => $items, 'applied' => [], 'changed' => false];
        }
        $products = Product::whereIn('id', collect($items)->pluck('product_id'))->get(['id', 'category_id'])->keyBy('id');
        $parents = Category::whereIn('id', $products->pluck('category_id')->filter())->pluck('parent_id', 'id');

        foreach ($items as $i => $item) {
            $product = $products->get((int) ($item['product_id'] ?? 0));
            if (! $product) {
                continue;
            }
            $best = null;
            $bestPct = 0.0;
            foreach ($offers as $offer) {
                if (! $this->matches($offer, $product, $parents[$product->category_id] ?? null)) {
                    continue;
                }
                $pct = $this->linePercent($offer, (float) ($item['quantity'] ?? 0));
                if ($pct > $bestPct + 0.00001) {
                    $best = $offer;
                    $bestPct = $pct;
                }
            }
            // The offer is used unless the user typed a bigger discount (an edited bill sends its offer back as its discount).
            $typed = (float) ($item['discount_percent'] ?? 0);
            if ($best && $bestPct + 0.00001 >= $typed) {
                if (abs($bestPct - $typed) > 0.00001) {
                    $items[$i]['discount_percent'] = round($bestPct, 4);
                    $changed = true;
                }
                $applied[$i] = $best->id;
            }
        }

        return ['items' => $items, 'applied' => $applied, 'changed' => $changed];
    }

    /** Best bill offer for a bill of this size: [promotion, amount] or null. */
    public function billOffer(float $linesTotal, string $date): ?array
    {
        $best = $this->running($date)->where('type', 'bill')
            ->filter(fn ($p) => $linesTotal + 0.001 >= (float) $p->min_amount)
            ->sortByDesc(fn ($p) => (float) $p->value)->first();

        return $best ? [$best, round($linesTotal * min((float) $best->value, 100) / 100, 2)] : null;
    }

    public function linePercent(Promotion $offer, float $qty): float
    {
        if ($offer->type === 'percent') {
            return min(max((float) $offer->value, 0), 100);
        }
        // Buy X get Y free: in every X+Y units, Y are free.
        $buy = (float) $offer->buy_qty;
        $get = (float) $offer->get_qty;
        if ($buy <= 0 || $get <= 0 || $qty < $buy + $get) {
            return 0.0;
        }
        $free = floor($qty / ($buy + $get) + 0.000001) * $get;

        return $free / $qty * 100;
    }

    private function matches(Promotion $offer, Product $product, ?int $parentCategory): bool
    {
        return match ($offer->applies_to) {
            'category' => $offer->category_id && ((int) $product->category_id === (int) $offer->category_id || (int) $parentCategory === (int) $offer->category_id),
            'products' => $offer->products->contains('id', $product->id),
            default => true,
        };
    }
}
