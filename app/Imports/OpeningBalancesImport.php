<?php

namespace App\Imports;

use App\Models\Account;
use App\Models\JournalEntry;
use App\Services\LedgerService;
use App\Support\Importing;

class OpeningBalancesImport extends Importer
{
    public const REFERENCE = 'Opening balances (import)';

    public function key(): string { return 'opening-balances'; }

    public function title(): string { return 'Opening balances'; }

    public function permission(): string { return 'imports.opening'; }

    public function needsDate(): bool { return true; }

    public function description(): string
    {
        return 'Cash, bank, capital, loans and other account balances on your go-live date.';
    }

    public function columns(): array
    {
        return [
            ['Account code', true, 'From the chart of accounts', '1101'],
            ['Debit', false, 'Assets and expenses', 85000],
            ['Credit', false, 'Liabilities, capital and income', ''],
            ['Note', false, '', 'Cash counted on go-live day'],
        ];
    }

    public function examples(): array
    {
        return [['1101', 85000, '', 'Cash in hand'], ['110201', 412000, '', 'Bank statement balance'], ['2201', '', 250000, 'Bank loan'], ['3101', '', 247000, 'Capital']];
    }

    public function notes(): array
    {
        return [
            'One entry is posted on the opening date. Any difference between debits and credits goes to Opening Balance Equity.',
            'Customer and supplier balances go in the Customers & suppliers sheet; stock goes in the Opening stock sheet.',
            'Each import adds a new opening entry. To correct one, delete its journal voucher and import again.',
        ];
    }

    public function lists(): array
    {
        return ['Accounts you can use (code — name)' => Account::where('is_group', false)->where('is_active', true)->where(fn ($q) => $q->whereNull('subtype')->orWhereNotIn('subtype', ['receivable', 'payable', 'inventory']))
            ->orderBy('code')->get()->map(fn ($a) => $a->code.' — '.$a->name)->all()];
    }

    public function existing(): ?int
    {
        return JournalEntry::where('type', 'opening')->where('reference', self::REFERENCE)->count();
    }

    protected function import(array $rows): void
    {
        $accounts = Account::all()->keyBy(fn ($a) => mb_strtolower($a->code));
        $lines = [];
        foreach ($rows as $line => $r) {
            $msgs = $this->required($r, 'account_code');
            $account = $accounts->get(mb_strtolower(Importing::text($r['account_code'] ?? '')));
            $dr = Importing::number($r['debit'] ?? null);
            $cr = Importing::number($r['credit'] ?? null);
            if (Importing::text($r['account_code'] ?? '') !== '' && ! $account) {
                $msgs[] = __('No account with code :c.', ['c' => $r['account_code']]);
            } elseif ($account?->is_group) {
                $msgs[] = __('":n" is a head (group). Use one of its ledger accounts.', ['n' => $account->name]);
            } elseif ($account && in_array($account->subtype, ['receivable', 'payable'], true)) {
                $msgs[] = __('Customer and supplier balances go in the Customers & suppliers sheet (Opening balance column).');
            } elseif ($account && $account->subtype === 'inventory') {
                $msgs[] = __('Stock value comes from the Opening stock sheet.');
            }
            foreach (['debit' => $r['debit'] ?? null, 'credit' => $r['credit'] ?? null] as $k => $raw) {
                if ($raw !== null && $raw !== '' && (Importing::number($raw) === null || Importing::number($raw) < 0)) {
                    $msgs[] = __(':c must be a number of 0 or more.', ['c' => __(ucfirst($k))]);
                }
            }
            if (! $msgs && round(($dr ?? 0) - ($cr ?? 0), 2) == 0) {
                $msgs[] = __('Give a debit or a credit amount.');
            }
            if ($msgs) {
                $this->fail($line, $msgs);

                continue;
            }
            $lines[] = ['account' => $account, 'debit' => $dr ?? 0, 'credit' => $cr ?? 0, 'memo' => Importing::text($r['note'] ?? '') ?: null];
            $this->created();
        }
        if ($this->errors || ! $lines) {
            return;
        }
        $net = round(array_sum(array_column($lines, 'debit')) - array_sum(array_column($lines, 'credit')), 2);
        if ($net != 0) {
            $lines[] = ['account' => 'opening_equity', 'debit' => max(-$net, 0), 'credit' => max($net, 0), 'memo' => null];
            $this->note(__('The difference of :a goes to Opening Balance Equity.', ['a' => number_format(abs($net), 2).($net > 0 ? ' Cr' : ' Dr')]));
        }
        if ($this->existing()) {
            $this->note(__('Opening balances were imported before; this adds a new opening entry.'));
        }
        $this->each(array_keys($rows), fn () => app(LedgerService::class)->post([
            'type' => 'opening', 'date' => $this->date(), 'reference' => self::REFERENCE, 'narration' => __('Opening balances imported from a spreadsheet'),
        ], $lines));
    }
}
