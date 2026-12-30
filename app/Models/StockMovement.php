<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToBusiness;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

class StockMovement extends Model
{
    use BelongsToBranch, BelongsToBusiness;

    /** Entries on closed days (or outside the user's back-date window) can't be changed or deleted. */
    protected static function booted(): void
    {
        static::deleting(fn (self $row) => \App\Support\Books::check($row->getOriginal('date') ?? $row->date, changing: true));
        static::updating(function (self $row) {
            if ($row->isDirty('date')) {
                \App\Support\Books::check($row->getOriginal('date'), changing: true);
                \App\Support\Books::check($row->date);
            }
        });
    }

    /** How this model belongs to a branch (see BelongsToBranch). */
    protected static string $branchVia = 'warehouse_id';

    public const TYPES = [
        'opening' => 'Opening', 'purchase' => 'Purchase', 'sale' => 'Sale', 'purchase_return' => 'Purchase Return',
        'sale_return' => 'Sale Return', 'adjustment' => 'Adjustment', 'transfer_in' => 'Transfer In', 'transfer_out' => 'Transfer Out', 'delivery' => 'Delivery Challan',
        'production_in' => 'Production (made)', 'production_out' => 'Production (used)', 'landed_cost' => 'Extra purchase expenses',
    ];

    protected $fillable = ['product_id', 'variant_id', 'warehouse_id', 'batch_id', 'date', 'type', 'quantity', 'unit_cost', 'source_type', 'source_id', 'reason'];

    protected function casts(): array
    {
        return ['date' => 'date', 'quantity' => 'decimal:4', 'unit_cost' => 'decimal:4'];
    }

    public function variant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class, 'variant_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(Batch::class);
    }

    public function source(): MorphTo
    {
        return $this->morphTo();
    }
}
