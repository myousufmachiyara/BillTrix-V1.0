<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToBusiness;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A post-dated cheque: received from a customer or issued to a supplier. Posts to the ledger only when it clears. */
class Cheque extends Model
{
    use Auditable, BelongsToBranch, BelongsToBusiness;

    public const DIRECTIONS = ['received' => 'Received', 'issued' => 'Issued'];

    public const STATUSES = ['pending' => 'Pending', 'deposited' => 'Deposited', 'cleared' => 'Cleared', 'bounced' => 'Bounced',
        'cancelled' => 'Cancelled', 'returned' => 'Returned'];

    /** Still to be cleared or bounced. */
    public const OPEN = ['pending', 'deposited'];

    public const BADGES = ['pending' => 'warning text-dark', 'deposited' => 'info text-dark', 'cleared' => 'success', 'bounced' => 'danger',
        'cancelled' => 'secondary', 'returned' => 'secondary'];

    protected $attributes = ['status' => 'pending', 'bounce_charge' => 0];

    protected $fillable = ['branch_id', 'direction', 'party_id', 'bank_name', 'bank_account_id', 'cheque_no', 'cheque_date', 'amount', 'status',
        'status_date', 'voucher_id', 'reversal_id', 'bounce_charge', 'allocations', 'remarks', 'image_path', 'created_by', 'updated_by'];

    protected function casts(): array
    {
        return ['cheque_date' => 'date', 'status_date' => 'date', 'amount' => 'decimal:2', 'bounce_charge' => 'decimal:2', 'allocations' => 'array'];
    }

    public function party(): BelongsTo
    {
        return $this->belongsTo(Party::class);
    }

    public function bankAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'bank_account_id');
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function voucher(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'voucher_id');
    }

    public function reversal(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'reversal_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function events(): HasMany
    {
        return $this->hasMany(ChequeEvent::class)->orderBy('id');
    }

    public function scopeOpen(Builder $q): void
    {
        $q->whereIn('status', self::OPEN);
    }

    public function isOpen(): bool
    {
        return in_array($this->status, self::OPEN, true);
    }

    public function isReceived(): bool
    {
        return $this->direction === 'received';
    }

    /** Days until the cheque date (negative = overdue). */
    public function dueInDays(): int
    {
        return (int) now()->startOfDay()->diffInDays($this->cheque_date->copy()->startOfDay(), false);
    }

    /** "1234567 · Meezan Bank" for messages and the audit trail. */
    public function getNumberAttribute(): string
    {
        return $this->cheque_no.' · '.$this->bank_name;
    }

    /** What can be done next from the current status. */
    public function actions(): array
    {
        return match ($this->status) {
            'pending' => $this->isReceived() ? ['deposit', 'clear', 'bounce', 'cancel', 'return'] : ['clear', 'bounce', 'cancel'],
            'deposited' => ['clear', 'bounce', 'return'],
            'cleared' => ['bounce'],
            default => [],
        };
    }
}
