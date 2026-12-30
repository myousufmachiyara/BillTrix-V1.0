<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ShopifyOrder extends Model
{
    protected $fillable = ['shopify_store_id', 'shopify_order_id', 'name', 'ordered_at', 'total', 'invoice_id', 'status', 'message', 'payload'];

    protected function casts(): array
    {
        return ['ordered_at' => 'datetime', 'total' => 'decimal:2', 'payload' => 'array'];
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(ShopifyStore::class, 'shopify_store_id');
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }
}
