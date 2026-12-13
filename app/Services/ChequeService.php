<?php

namespace App\Services;

use App\Models\Account;
use App\Models\Cheque;
use App\Models\ChequeEvent;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\Party;
use App\Support\Audit;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Post-dated cheques from entry until they clear or bounce.
 *  pending / deposited / cancelled / returned: no ledger effect.
 *  cleared: posts a receipt (received) or payment (issued) through VoucherService.
 *  bounced: if it had cleared, that voucher is reversed; an optional charge goes on the customer.
 */
class ChequeService
{
    public function __construct(private VoucherService $vouchers, private LedgerService $ledger, private InvoiceService $invoices) {}

    public function save(array $data, ?Cheque $cheque = null): Cheque
    {
        if ($cheque && ! $cheque->isOpen()) {
            throw ValidationException::withMessages(['cheque' => __('Only pending or deposited cheques can be edited.')]);
        }

        return DB::transaction(function () use ($data, $cheque) {
            $party = Party::findOrFail($data['party_id']);
            $this->guardParty($data['direction'], $party);
            $allocations = $this->cleanAllocations($data['allocations'] ?? [], $data['direction'], $party, (float) $data['amount']);

            $values = [
                'direction' => $data['direction'],
                'party_id' => $party->id,
                'branch_id' => $data['branch_id'] ?? $cheque?->branch_id ?? auth()->user()?->branch_id,
                'bank_name' => trim($data['bank_name']),
                'bank_account_id' => $data['bank_account_id'] ?? null,
                'cheque_no' => trim($data['cheque_no']),
                'cheque_date' => $data['cheque_date'],
                'amount' => round((float) $data['amount'], 2),
                'allocations' => $allocations ?: null,
                'remarks' => $data['remarks'] ?? null,
                'updated_by' => auth()->id(),
            ];
            if (array_key_exists('image_path', $data)) {
                $values['image_path'] = $data['image_path'];
            }

            $this->guardUnique($values, $cheque);

            if ($cheque) {
                $cheque->update($values);

                return $cheque;
            }

            $cheque = Cheque::create($values + ['status' => 'pending', 'status_date' => now()->toDateString(), 'created_by' => auth()->id()]);
            $this->event($cheque, 'pending', now()->toDateString(), __('Entered'));

            return $cheque;
        });
    }

    /** Received cheque handed to the bank. No ledger effect yet. */
    public function deposit(Cheque $cheque, string $date, ?string $remarks = null, ?int $bankAccountId = null): Cheque
    {
        $this->guardAction($cheque, 'deposit');

        return DB::transaction(function () use ($cheque, $date, $remarks, $bankAccountId) {
            $cheque->update(['status' => 'deposited', 'status_date' => $date, 'updated_by' => auth()->id()]
                + ($bankAccountId ? ['bank_account_id' => $this->bank($bankAccountId)->id] : []));
            $this->event($cheque, 'deposited', $date, $remarks);

            return $cheque;
        });
    }

    /** The money has moved: post the receipt or payment and settle the invoices chosen. */
    public function clear(Cheque $cheque, string $date, ?string $remarks = null, ?int $bankAccountId = null): Cheque
    {
        $this->guardAction($cheque, 'clear');

        $cheque = DB::transaction(function () use ($cheque, $date, $remarks, $bankAccountId) {
            $bank = $this->bank($bankAccountId ?? $cheque->bank_account_id);
            $type = $cheque->isReceived() ? 'receipt' : 'payment';

            $voucher = $this->vouchers->save($type, [
                'date' => $date,
                'branch_id' => $cheque->branch_id,
                'cash_account_id' => $bank->id,
                'party_id' => $cheque->party_id,
                'amount' => (float) $cheque->amount,
                'reference' => __('Cheque').' '.$cheque->cheque_no,
                'narration' => trim(__('Cheque :no (:bank) cleared', ['no' => $cheque->cheque_no, 'bank' => $cheque->bank_name]).'. '.($remarks ?? '')),
                'allocations' => $this->openAllocations($cheque),
            ]);
            // The voucher belongs to the cheque: it is changed through the cheque, never edited on its own.
            $voucher->forceFill(['source_type' => $cheque->getMorphClass(), 'source_id' => $cheque->id])->saveQuietly();

            $cheque->update(['status' => 'cleared', 'status_date' => $date, 'bank_account_id' => $bank->id, 'voucher_id' => $voucher->id, 'updated_by' => auth()->id()]);
            $this->event($cheque, 'cleared', $date, $remarks);

            return $cheque;
        });

        $this->alert($cheque);

        return $cheque;
    }

    /** Dishonoured. A cleared cheque's voucher is reversed, so the party owes (or is owed) the amount again. */
    public function bounce(Cheque $cheque, string $date, ?string $remarks = null, float $charge = 0): Cheque
    {
        $this->guardAction($cheque, 'bounce');
        $charge = round(max($charge, 0), 2);
        if ($charge > 0 && ! $cheque->isReceived()) {
            throw ValidationException::withMessages(['bounce_charge' => __('A bounce charge can only be added to a cheque received from a customer.')]);
        }

        $cheque = DB::transaction(function () use ($cheque, $date, $remarks, $charge) {
            $reversal = null;
            if ($cheque->status === 'cleared' && $cheque->voucher) {
                $reversal = $this->reverse($cheque, $date);
            }
            if ($charge > 0) {
                $this->ledger->post([
                    'type' => 'journal', 'date' => $date, 'source' => $cheque, 'party_id' => $cheque->party_id, 'branch_id' => $cheque->branch_id,
                    'reference' => __('Cheque').' '.$cheque->cheque_no, 'narration' => __('Bounced cheque charge'),
                ], [
                    ['account' => 'receivable', 'party_id' => $cheque->party_id, 'debit' => $charge, 'memo' => __('Bounced cheque charge')],
                    ['account' => 'other_income', 'credit' => $charge, 'memo' => __('Bounced cheque charge')],
                ]);
            }

            $cheque->update(['status' => 'bounced', 'status_date' => $date, 'reversal_id' => $reversal?->id ?? $cheque->reversal_id,
                'bounce_charge' => $charge, 'updated_by' => auth()->id()]);
            $this->event($cheque, 'bounced', $date, trim(($remarks ?? '').($charge > 0 ? ' · '.__('Charge').' '.number_format($charge, 2) : '')) ?: null);

            return $cheque;
        });

        $this->alert($cheque);

        return $cheque;
    }

    /** Cancelled (never presented) or returned to the party. No ledger effect; the history is kept. */
    public function close(Cheque $cheque, string $action, string $date, ?string $remarks = null): Cheque
    {
        $this->guardAction($cheque, $action);
        $status = $action === 'cancel' ? 'cancelled' : 'returned';

        return DB::transaction(function () use ($cheque, $status, $date, $remarks) {
            $cheque->update(['status' => $status, 'status_date' => $date, 'updated_by' => auth()->id()]);
            $this->event($cheque, $status, $date, $remarks);

            return $cheque;
        });
    }

    public function delete(Cheque $cheque): void
    {
        if ($cheque->voucher_id || $cheque->reversal_id || $cheque->status === 'cleared') {
            throw ValidationException::withMessages(['cheque' => __('This cheque has been posted to the accounts. Bounce it instead of deleting it.')]);
        }
        DB::transaction(function () use ($cheque) {
            JournalEntry::where('source_type', $cheque->getMorphClass())->where('source_id', $cheque->id)->get()->each->delete();
            $cheque->delete();
        });
    }

    // ── internals ──────────────────────────────────────────────────────────

    private function reverse(Cheque $cheque, string $date): JournalEntry
    {
        $voucher = $cheque->voucher()->with('lines')->firstOrFail();
        $invoiceIds = $voucher->allocations()->pluck('invoice_id')->all();
        $voucher->allocations()->delete();
        foreach ($invoiceIds as $id) {
            $this->invoices->refreshPaid(Invoice::find($id));
        }

        return $this->ledger->post([
            'type' => 'journal', 'date' => $date, 'source' => $cheque, 'party_id' => $cheque->party_id, 'branch_id' => $voucher->branch_id,
            'reference' => __('Cheque').' '.$cheque->cheque_no,
            'narration' => __('Cheque :no (:bank) bounced — reverses :v', ['no' => $cheque->cheque_no, 'bank' => $cheque->bank_name, 'v' => $voucher->number]),
        ], $voucher->lines->map(fn ($l) => [
            'account' => $l->account_id, 'party_id' => $l->party_id, 'memo' => __('Cheque bounced'),
            'debit' => (float) $l->credit, 'credit' => (float) $l->debit,
        ])->all());
    }

    /** Planned invoice allocations that still have something outstanding (capped at what is left). */
    private function openAllocations(Cheque $cheque): array
    {
        $left = (float) $cheque->amount;
        $out = [];
        foreach ($cheque->allocations ?? [] as $a) {
            $invoice = Invoice::where('party_id', $cheque->party_id)->find($a['invoice_id'] ?? 0);
            if (! $invoice) {
                continue;
            }
            $this->invoices->refreshPaid($invoice);
            $amount = round(min((float) $a['amount'], (float) $invoice->balance, $left), 2);
            if ($amount > 0) {
                $out[] = ['invoice_id' => $invoice->id, 'amount' => $amount];
                $left -= $amount;
            }
        }

        return $out;
    }

    private function cleanAllocations(array $rows, string $direction, Party $party, float $amount): array
    {
        $types = $direction === 'received' ? ['sale', 'purchase_return'] : ['purchase', 'sale_return'];
        $out = [];
        $total = 0;
        foreach (array_values($rows) as $i => $r) {
            $value = round((float) ($r['amount'] ?? 0), 2);
            if ($value <= 0) {
                continue;
            }
            $invoice = Invoice::where('party_id', $party->id)->whereIn('type', $types)->find($r['invoice_id'] ?? 0)
                ?? throw ValidationException::withMessages(["allocations.$i.invoice_id" => __('Invalid invoice.')]);
            if ($value > (float) $invoice->balance + 0.004) {
                throw ValidationException::withMessages(["allocations.$i.amount" => "{$invoice->number} only has ".number_format((float) $invoice->balance, 2).' outstanding.']);
            }
            $out[] = ['invoice_id' => $invoice->id, 'amount' => $value];
            $total += $value;
        }
        if ($total > $amount + 0.004) {
            throw ValidationException::withMessages(['allocations' => __('Allocated amounts exceed the cheque amount.')]);
        }

        return $out;
    }

    private function guardParty(string $direction, Party $party): void
    {
        if ($party->is_walk_in) {
            throw ValidationException::withMessages(['party_id' => __('Choose a registered customer or supplier, not walk-in.')]);
        }
    }

    private function guardUnique(array $values, ?Cheque $cheque): void
    {
        $exists = Cheque::withoutGlobalScope('branch')->where('party_id', $values['party_id'])->where('bank_name', $values['bank_name'])
            ->where('cheque_no', $values['cheque_no'])->when($cheque, fn ($q) => $q->whereKeyNot($cheque->id))->exists();
        if ($exists) {
            throw ValidationException::withMessages(['cheque_no' => __('This cheque number is already recorded for this party and bank.')]);
        }
    }

    private function guardAction(Cheque $cheque, string $action): void
    {
        if (! in_array($action, $cheque->actions(), true)) {
            throw ValidationException::withMessages(['cheque' => __('A :status cheque cannot be marked :action.', [
                'status' => strtolower(__(Cheque::STATUSES[$cheque->status])), 'action' => __($action),
            ])]);
        }
    }

    private function bank(?int $id): Account
    {
        if (! $id) {
            throw ValidationException::withMessages(['bank_account_id' => __('Choose the bank account the cheque goes through.')]);
        }

        return Account::cashOrBank()->where('subtype', 'bank')->find($id)
            ?? throw ValidationException::withMessages(['bank_account_id' => __('Choose one of your bank accounts.')]);
    }

    private function event(Cheque $cheque, string $status, string $date, ?string $remarks): void
    {
        ChequeEvent::create(['cheque_id' => $cheque->id, 'status' => $status, 'date' => $date, 'remarks' => $remarks, 'user_id' => auth()->id()]);
        Audit::event('cheque_'.$status, $cheque, ['amount' => (float) $cheque->amount, 'date' => $date, 'remarks' => $remarks]);
    }

    /** Cleared / bounced alerts to the owner and whoever entered the cheque (never blocks the action). */
    private function alert(Cheque $cheque): void
    {
        try {
            app(Alerts::class)->chequeStatusChanged($cheque);
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
