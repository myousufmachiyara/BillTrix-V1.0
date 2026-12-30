<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LandedCostItem extends Model
{
    public $timestamps = false;

    protected $fillable = ['invoice_item_id', 'product_id', 'variant_id', 'quantity', 'share', 'on_hand', 'to_stock', 'to_cogs'];

    protected function casts(): array
    {
        return ['quantity' => 'decimal:4', 'share' => 'decimal:2', 'on_hand' => 'decimal:4', 'to_stock' => 'decimal:2', 'to_cogs' => 'decimal:2'];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function variant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class);
    }

    public function invoiceItem(): BelongsTo
    {
        return $this->belongsTo(InvoiceItem::class);
    }
}
