<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToBusiness;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A discount coupon (code for Rs / % off a bill) or a prepaid gift voucher (spent like money). */
class Coupon extends Model
{
    use Auditable, BelongsToBusiness;

    public const KINDS = ['discount' => 'Discount coupon', 'gift' => 'Gift voucher'];

    protected $attributes = ['is_active' => true, 'value_type' => 'amount'];

    protected $fillable = ['code', 'kind', 'value_type', 'value', 'min_amount', 'max_uses', 'starts_on', 'expires_on', 'party_id', 'issue_entry_id', 'is_active', 'notes', 'created_by'];

    protected function casts(): array
    {
        return ['value' => 'decimal:2', 'min_amount' => 'decimal:2', 'starts_on' => 'date', 'expires_on' => 'date', 'is_active' => 'boolean'];
    }

    public function uses(): HasMany
    {
        return $this->hasMany(CouponUse::class);
    }

    public function party(): BelongsTo
    {
        return $this->belongsTo(Party::class);
    }

    public function isGift(): bool
    {
        return $this->kind === 'gift';
    }

    public function used(): float
    {
        return round((float) $this->uses()->sum('amount'), 2);
    }

    /** Gift vouchers: value left to spend. */
    public function balance(): float
    {
        return $this->isGift() ? max(round((float) $this->value - $this->used(), 2), 0) : 0.0;
    }

    public function timesUsed(): int
    {
        return $this->uses()->distinct('invoice_id')->count('invoice_id');
    }

    public function status(): string
    {
        return match (true) {
            ! $this->is_active => 'off',
            $this->expires_on && $this->expires_on->endOfDay()->isPast() => 'expired',
            $this->starts_on && $this->starts_on->isFuture() => 'upcoming',
            $this->isGift() && $this->balance() <= 0 => 'used',
            ! $this->isGift() && $this->max_uses && $this->timesUsed() >= $this->max_uses => 'used',
            default => 'active',
        };
    }

    public function describe(): string
    {
        return $this->isGift()
            ? __('Gift voucher :v', ['v' => money($this->value)])
            : ($this->value_type === 'percent' ? __(':v% off', ['v' => (float) $this->value]) : __(':v off', ['v' => money($this->value)]));
    }
}
