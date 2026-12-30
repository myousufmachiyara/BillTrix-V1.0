<?php

namespace App\Imports;

use App\Models\Account;
use App\Support\Importing;

class AccountsImport extends Importer
{
    public function key(): string { return 'accounts'; }

    public function title(): string { return 'Chart of accounts'; }

    public function permission(): string { return 'imports.accounts'; }

    public function description(): string
    {
        return 'Heads, sub-heads and ledger accounts. Your own codes and names are kept.';
    }

    public function columns(): array
    {
        return [
            ['Code', true, 'Unique account code, e.g. 5210', '5210'],
            ['Name', true, '', 'Shop Rent'],
            ['Type', true, 'asset, liability, equity, income or expense', 'expense'],
            ['Parent code', false, 'Code of the head or sub-head it sits under', '52'],
            ['Group', false, 'yes = a head / sub-head that holds other accounts (no entries posted to it)', 'no'],
            ['Kind', false, 'cash or bank for money accounts; blank otherwise', ''],
            ['Description', false, '', ''],
        ];
    }

    public function examples(): array
    {
        return [
            ['53', 'Admin Expenses', 'expense', '5', 'yes', '', 'New sub-head'],
            ['5301', 'Office Rent', 'expense', '53', 'no', '', ''],
            ['110202', 'Meezan Bank Current A/c', 'asset', '1102', 'no', 'bank', ''],
        ];
    }

    public function notes(): array
    {
        return [
            'A row whose code already exists renames or moves that account; other rows add new accounts.',
            'Parents can be in the file or already in BillTrix. A child must have the same type as its parent.',
            'Built-in accounts (cash, receivable, sales, stock …) keep their type and job; only the name can change.',
            'Opening balances go in the "Opening balances" sheet.',
        ];
    }

    public function lists(): array
    {
        return ['Type' => array_keys(Account::TYPES), 'Kind' => ['cash', 'bank'],
            'Existing heads (code — name)' => Account::where('is_group', true)->orderBy('code')->get()->map(fn ($a) => $a->code.' — '.$a->name)->all()];
    }

    public function existing(): ?int
    {
        return Account::where('is_group', false)->count();
    }

    protected function import(array $rows): void
    {
        $accounts = Account::all()->keyBy('code');
        $fileGroup = [];
        $seen = [];
        foreach ($rows as $line => $r) {
            $code = Importing::text($r['code'] ?? '');
            if ($code !== '' && isset($seen[$code])) {
                $this->fail($line, __('Code :c is in the file twice (row :r).', ['c' => $code, 'r' => $seen[$code]]));
            }
            $seen[$code] = $line;
            $fileGroup[$code] = Importing::yes($r['group'] ?? null);
        }

        // First pass: create / update without parents, so rows can come in any order.
        $saved = [];
        foreach ($rows as $line => $r) {
            $code = Importing::text($r['code'] ?? '');
            $type = strtolower(Importing::text($r['type'] ?? ''));
            $kind = strtolower(Importing::text($r['kind'] ?? ''));
            $msgs = $this->required($r, 'code', 'name', 'type');
            if ($type !== '' && ! isset(Account::TYPES[$type])) {
                $msgs[] = __('Type must be asset, liability, equity, income or expense.');
            }
            if ($kind !== '' && ! in_array($kind, ['cash', 'bank'], true)) {
                $msgs[] = __('Kind must be cash, bank or blank.');
            }
            if ($kind !== '' && $type !== 'asset') {
                $msgs[] = __('Cash and bank accounts must be of type asset.');
            }
            if (! Importing::isYesNo($r['group'] ?? null)) {
                $msgs[] = __('Group must be yes or no.');
            }
            if (mb_strlen($code) > 20) {
                $msgs[] = __('Code can be at most 20 characters.');
            }
            if ($msgs) {
                $this->fail($line, $msgs);

                continue;
            }
            $this->each($line, function () use ($r, $code, $type, $kind, $line, $accounts, $fileGroup, &$saved) {
                $account = $accounts->get($code);
                $isGroup = $fileGroup[$code];
                if ($account) {
                    if ($account->system_key && $account->type !== $type) {
                        $this->fail($line, __('":n" is a built-in account; its type stays :t.', ['n' => $account->name, 't' => $account->type]));

                        return;
                    }
                    if ($account->is_group !== $isGroup && ($account->system_key || $account->lines()->exists() || ($account->is_group && $account->children()->exists()))) {
                        $this->fail($line, __('":n" can no longer change between head and ledger account.', ['n' => $account->name]));

                        return;
                    }
                    $account->update(['name' => $r['name'], 'type' => $type, 'is_group' => $isGroup, 'description' => $r['description'] ?? $account->description]
                        + ($account->system_key ? [] : ['subtype' => $kind ?: ($account->subtype === 'cash' || $account->subtype === 'bank' ? null : $account->subtype)]));
                    $this->updated();
                } else {
                    $account = Account::create(['code' => $code, 'name' => $r['name'], 'type' => $type, 'is_group' => $isGroup, 'subtype' => $kind ?: null, 'description' => $r['description'] ?? null]);
                    $accounts->put($code, $account);
                    $this->created();
                }
                $saved[$line] = $account;
            });
        }

        // Second pass: parents.
        foreach ($rows as $line => $r) {
            if (! isset($saved[$line]) || ($parentCode = Importing::text($r['parent_code'] ?? '')) === '') {
                continue;
            }
            $account = $saved[$line];
            $parent = $accounts->get($parentCode);
            if (! $parent) {
                $this->fail($line, __('Parent code :c does not exist.', ['c' => $parentCode]));
            } elseif (! $parent->is_group) {
                $this->fail($line, __('Parent :c is a ledger account. Mark it as a group (head) first.', ['c' => $parentCode]));
            } elseif ($parent->type !== $account->type) {
                $this->fail($line, __('Parent :c is :pt but this account is :t.', ['c' => $parentCode, 'pt' => $parent->type, 't' => $account->type]));
            } elseif ($parent->is($account) || $this->isDescendant($parent, $account, $accounts)) {
                $this->fail($line, __('An account cannot sit under itself.'));
            } else {
                $account->update(['parent_id' => $parent->id]);
            }
        }
    }

    private function isDescendant(Account $maybeChild, Account $of, $accounts): bool
    {
        $byId = $accounts->keyBy('id');
        for ($a = $maybeChild, $i = 0; $a && $i < 50; $a = $byId->get($a->parent_id), $i++) {
            if ($a->parent_id === $of->id) {
                return true;
            }
        }

        return false;
    }
}
