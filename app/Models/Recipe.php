<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToBusiness;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A recipe / bill of materials: what one batch of a finished item uses. */
class Recipe extends Model
{
    use Auditable, BelongsToBusiness;

    protected $attributes = ['is_active' => true];

    protected $fillable = ['name', 'product_id', 'variant_id', 'output_quantity', 'labour_cost', 'notes', 'is_active'];

    protected function casts(): array
    {
        return ['output_quantity' => 'decimal:4', 'labour_cost' => 'decimal:2', 'is_active' => 'boolean'];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function variant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(RecipeItem::class);
    }

    public function productions(): HasMany
    {
        return $this->hasMany(Production::class);
    }

    public function label(): string
    {
        return $this->product?->name.($this->variant ? ' — '.$this->variant->name : '');
    }
}
