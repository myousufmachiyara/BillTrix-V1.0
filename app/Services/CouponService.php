<?php

namespace App\Services;

use App\Models\Account;
use App\Models\Coupon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Discount coupons and prepaid gift vouchers. */
class CouponService
{
    public function __construct(private LedgerService $ledger) {}

    public function find(?string $code, string $kind): ?Coupon
    {
        $code = strtoupper(trim((string) $code));

        return $code === '' ? null : Coupon::where('code', $code)->where('kind', $kind)->first();
    }

    /** Checks a coupon can be used today on a bill of this size. */
    public function usable(Coupon $coupon, float $billTotal, ?int $partyId = null, ?int $exceptInvoiceId = null): ?string
    {
        $today = now()->startOfDay();

        return match (true) {
            ! $coupon->is_active => __('Voucher :c is switched off.', ['c' => $coupon->code]),
            $coupon->starts_on && $coupon->starts_on->gt($today) => __('Voucher :c starts on :d.', ['c' => $coupon->code, 'd' => $coupon->starts_on->format('d-m-Y')]),
            $coupon->expires_on && $coupon->expires_on->lt($today) => __('Voucher :c expired on :d.', ['c' => $coupon->code, 'd' => $coupon->expires_on->format('d-m-Y')]),
            $coupon->party_id && $partyId && (int) $coupon->party_id !== $partyId => __('Voucher :c belongs to another customer.', ['c' => $coupon->code]),
            ! $coupon->isGift() && $coupon->min_amount && $billTotal + 0.001 < (float) $coupon->min_amount => __('Voucher :c needs a bill of :m or more.', ['c' => $coupon->code, 'm' => money($coupon->min_amount)]),
            ! $coupon->isGift() && $coupon->max_uses && $coupon->uses()->where('invoice_id', '!=', (int) $exceptInvoiceId)->distinct('invoice_id')->count('invoice_id') >= $coupon->max_uses
                => __('Voucher :c has already been used.', ['c' => $coupon->code]),
            $coupon->isGift() && $coupon->balance() <= 0 => __('Gift voucher :c has nothing left on it.', ['c' => $coupon->code]),
            default => null,
        };
    }

    /** Rs off a bill for a discount coupon. */
    public function discountFor(Coupon $coupon, float $billTotal): float
    {
        $off = $coupon->value_type === 'percent' ? $billTotal * min((float) $coupon->value, 100) / 100 : (float) $coupon->value;

        return round(min(max($off, 0), max($billTotal, 0)), 2);
    }

    /** The liability that holds money paid for gift vouchers until they're spent. */
    public static function liability(): Account
    {
        try {
            return Account::system('gift_vouchers');
        } catch (\RuntimeException) {
            $parent = Account::where('code', '21')->where('is_group', true)->first() ?? Account::where('type', 'liability')->where('is_group', true)->orderBy('code')->first();
            $code = '2106';
            for ($n = 1; Account::where('code', $code)->exists(); $n++) {
                $code = '2106'.$n;
            }
            Account::flushSystemCache();

            return Account::create(['parent_id' => $parent?->id, 'code' => $code, 'name' => 'Gift Vouchers Outstanding', 'type' => 'liability', 'system_key' => 'gift_vouchers']);
        }
    }

    /** New voucher code, e.g. GV-7KQ2-9483 (no 0/O or 1/I to misread). */
    public function newCode(string $prefix = 'GV'): string
    {
        $letters = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';
        do {
            $code = $prefix.'-'.implode('', array_map(fn () => $letters[random_int(0, strlen($letters) - 1)], range(1, 4))).'-'.random_int(1000, 9999);
        } while (Coupon::where('code', $code)->exists());

        return $code;
    }

    /**
     * Gift voucher sold: Dr cash / bank, Cr Gift Vouchers Outstanding.
     *
     * @param  array  $data  code?, value, account_id, party_id?, expires_on?, notes?, date?
     */
    public function issueGift(array $data): Coupon
    {
        return DB::transaction(function () use ($data) {
            $account = Account::cashOrBank()->whereKey($data['account_id'] ?? 0)->first()
                ?? throw ValidationException::withMessages(['account_id' => __('Choose a cash or bank account for the payment.')]);
            $coupon = Coupon::create([
                'code' => strtoupper(trim((string) ($data['code'] ?? ''))) ?: $this->newCode(),
                'kind' => 'gift', 'value_type' => 'amount', 'value' => round((float) $data['value'], 2),
                'party_id' => $data['party_id'] ?? null, 'expires_on' => $data['expires_on'] ?? null, 'notes' => $data['notes'] ?? null,
                'created_by' => auth()->id(),
            ]);
            $entry = $this->ledger->post([
                'type' => 'receipt', 'date' => $data['date'] ?? now()->toDateString(), 'source' => $coupon, 'party_id' => $coupon->party_id,
                'reference' => $coupon->code, 'narration' => __('Gift voucher :c sold', ['c' => $coupon->code]),
            ], [
                ['account' => $account, 'debit' => (float) $coupon->value],
                ['account' => self::liability(), 'credit' => (float) $coupon->value],
            ]);
            $coupon->update(['issue_entry_id' => $entry->id]);

            return $coupon;
        });
    }

    public function delete(Coupon $coupon): void
    {
        if ($coupon->uses()->exists()) {
            throw ValidationException::withMessages(['coupon' => __('This voucher has been used, so it can only be switched off.')]);
        }
        DB::transaction(function () use ($coupon) {
            $this->ledger->deleteForSource($coupon);
            $coupon->delete();
        });
    }
}
