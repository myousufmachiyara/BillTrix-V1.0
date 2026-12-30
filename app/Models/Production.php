<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToBusiness;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A production run: raw materials issued, finished goods received at material + labour cost. */
class Production extends Model
{
    use Auditable, BelongsToBranch, BelongsToBusiness;

    protected static string $branchVia = 'warehouse_id';

    protected $fillable = ['warehouse_id', 'output_warehouse_id', 'recipe_id', 'number', 'date', 'product_id', 'variant_id', 'quantity', 'batch_no', 'expiry_date',
        'material_cost', 'labour_cost', 'labour_account_id', 'total_cost', 'unit_cost', 'notes', 'created_by'];

    protected function casts(): array
    {
        return ['date' => 'date', 'expiry_date' => 'date', 'quantity' => 'decimal:4', 'material_cost' => 'decimal:2', 'labour_cost' => 'decimal:2',
            'total_cost' => 'decimal:2', 'unit_cost' => 'decimal:4'];
    }

    public function items(): HasMany
    {
        return $this->hasMany(ProductionItem::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function variant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class);
    }

    public function recipe(): BelongsTo
    {
        return $this->belongsTo(Recipe::class);
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function outputWarehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class, 'output_warehouse_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
