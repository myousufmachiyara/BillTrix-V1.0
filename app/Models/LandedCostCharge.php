<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LandedCostCharge extends Model
{
    public $timestamps = false;

    protected $fillable = ['description', 'amount', 'party_id', 'account_id'];

    protected function casts(): array
    {
        return ['amount' => 'decimal:2'];
    }

    public function party(): BelongsTo
    {
        return $this->belongsTo(Party::class);
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }
}
