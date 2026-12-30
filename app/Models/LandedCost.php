<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToBusiness;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Extra purchase expenses spread over the items of one or more purchase bills. */
class LandedCost extends Model
{
    use Auditable, BelongsToBranch, BelongsToBusiness;

    public const METHODS = ['value' => 'By value', 'quantity' => 'By quantity'];

    protected $fillable = ['branch_id', 'number', 'date', 'method', 'total', 'to_stock', 'to_cogs', 'notes', 'last_movement_id', 'created_by'];

    protected function casts(): array
    {
        return ['date' => 'date', 'total' => 'decimal:2', 'to_stock' => 'decimal:2', 'to_cogs' => 'decimal:2'];
    }

    public function invoices(): BelongsToMany
    {
        return $this->belongsToMany(Invoice::class, 'landed_cost_invoices');
    }

    public function charges(): HasMany
    {
        return $this->hasMany(LandedCostCharge::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(LandedCostItem::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
