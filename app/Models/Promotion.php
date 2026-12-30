<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToBusiness;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** An offer applied automatically on sales: % off items, buy X get Y free, or % off a bill above an amount. */
class Promotion extends Model
{
    use Auditable, BelongsToBusiness;

    public const TYPES = ['percent' => '% off items', 'buy_get' => 'Buy X get Y free', 'bill' => '% off the bill'];

    public const TARGETS = ['all' => 'All items', 'category' => 'A category', 'products' => 'Chosen items'];

    protected $attributes = ['is_active' => true, 'applies_to' => 'all'];

    protected $fillable = ['name', 'type', 'value', 'applies_to', 'category_id', 'buy_qty', 'get_qty', 'min_amount', 'starts_on', 'ends_on', 'is_active'];

    protected function casts(): array
    {
        return ['value' => 'decimal:2', 'buy_qty' => 'decimal:4', 'get_qty' => 'decimal:4', 'min_amount' => 'decimal:2',
            'starts_on' => 'date', 'ends_on' => 'date', 'is_active' => 'boolean'];
    }

    /** Running on the given day. */
    public function scopeRunning(Builder $q, ?string $date = null): void
    {
        $date ??= now()->toDateString();
        $q->where('is_active', true)
            ->where(fn ($w) => $w->whereNull('starts_on')->orWhereDate('starts_on', '<=', $date))
            ->where(fn ($w) => $w->whereNull('ends_on')->orWhereDate('ends_on', '>=', $date));
    }

    public function products(): BelongsToMany
    {
        return $this->belongsToMany(Product::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function uses(): HasMany
    {
        return $this->hasMany(PromotionUse::class);
    }

    public function status(): string
    {
        return match (true) {
            ! $this->is_active => 'off',
            $this->starts_on && $this->starts_on->isFuture() => 'upcoming',
            $this->ends_on && $this->ends_on->endOfDay()->isPast() => 'ended',
            default => 'running',
        };
    }

    /** What the customer sees: "20% off Garments", "Buy 2 get 1 free" … */
    public function summary(): string
    {
        $target = match ($this->applies_to) {
            'category' => $this->category?->name ?? __('a category'),
            'products' => trans_choice(':count item|:count items', $this->products_count ?? $this->products()->count()),
            default => __('everything'),
        };

        return match ($this->type) {
            'percent' => __(':v% off :t', ['v' => (float) $this->value, 't' => $target]),
            'buy_get' => __('Buy :b get :g free (:t)', ['b' => (float) $this->buy_qty, 'g' => (float) $this->get_qty, 't' => $target]),
            'bill' => __(':v% off bills of :m or more', ['v' => (float) $this->value, 'm' => money($this->min_amount ?? 0)]),
            default => $this->name,
        };
    }
}
