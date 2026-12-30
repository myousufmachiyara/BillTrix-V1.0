<?php

namespace App\Imports;

use App\Models\Party;
use App\Models\PriceLevel;
use App\Services\SequenceService;
use App\Services\StockDocumentService;
use App\Support\Importing;
use App\Support\Pakistan;
use App\Support\Tenant;
use Illuminate\Support\Facades\Validator;

class PartiesImport extends Importer
{
    public function key(): string { return 'parties'; }

    public function title(): string { return 'Customers & suppliers'; }

    public function permission(): string { return 'imports.parties'; }

    public function needsDate(): bool { return true; }

    public function description(): string
    {
        return 'Your khata: customers and suppliers with what they owe (udhaar) or you owe them.';
    }

    public function columns(): array
    {
        $cols = [
            ['Type', true, 'customer, supplier or both', 'customer'],
            ['Name', true, '', 'Madina General Store'],
            ['Code', false, 'A row with an existing code updates it; blank = numbered automatically', 'C-1001'],
            ['Contact person', false, '', 'Haji Aslam'],
            ['Phone', false, '', '0300-1234567'],
            ['Email', false, '', ''],
            ['Address', false, '', 'Main Bazaar'],
            ['City', false, '', 'Karachi'],
            ['Province', false, '', 'Sindh'],
            ['NTN', false, '', ''],
            ['CNIC', false, '', '42101-1234567-1'],
            ['Filer', false, 'yes if on the Active Taxpayer List', 'no'],
            ['Credit limit', false, '', 100000],
            ['Credit days', false, '', 15],
            ['Opening balance', false, '+ they owe you, − you owe them (on the opening date)', 18500],
        ];
        if (Tenant::business()?->feature('price_levels')) {
            array_splice($cols, 12, 0, [['Price level', false, 'e.g. Wholesale', '']]);
        }

        return $cols;
    }

    public function notes(): array
    {
        return [
            'Opening balance: positive = they owe you (receivable), negative = you owe them (payable).',
            'Importing a party again with an opening balance replaces its previous opening balance.',
        ];
    }

    public function lists(): array
    {
        return ['Type' => ['customer', 'supplier', 'both'], 'Province' => Pakistan::PROVINCES] + (Tenant::business()?->feature('price_levels') ? ['Price level' => PriceLevel::pluck('name')->all()] : []);
    }

    public function existing(): ?int
    {
        return Party::where('is_walk_in', false)->count();
    }

    protected function import(array $rows): void
    {
        $levels = PriceLevel::all();
        $seen = [];
        foreach ($rows as $line => $r) {
            $r['type'] = strtolower(Importing::text($r['type'] ?? ''));
            $v = Validator::make($r, [
                'type' => ['required', 'in:customer,supplier,both'],
                'name' => ['required', 'max:120'],
                'email' => ['nullable', 'email'],
                'phone' => ['nullable', 'max:30'],
            ], ['type.in' => __('Type must be customer, supplier or both.')], ['type' => __('Type'), 'name' => __('Name')]);
            $msgs = $v->errors()->all();
            foreach (['credit_limit', 'credit_days'] as $k) {
                if (($r[$k] ?? '') !== '' && $r[$k] !== null && (Importing::number($r[$k]) === null || Importing::number($r[$k]) < 0)) {
                    $msgs[] = __(':c must be a number of 0 or more.', ['c' => __($this->headingFor($k))]);
                }
            }
            if (($r['opening_balance'] ?? '') !== '' && $r['opening_balance'] !== null && Importing::number($r['opening_balance']) === null) {
                $msgs[] = __('Opening balance must be a number.');
            }
            if (! Importing::isYesNo($r['filer'] ?? null)) {
                $msgs[] = __(':c must be yes or no.', ['c' => __('Filer')]);
            }
            $province = Importing::text($r['province'] ?? '');
            if ($province !== '' && ! collect(Pakistan::PROVINCES)->contains(fn ($p) => strcasecmp($p, $province) === 0)) {
                $msgs[] = __('Province must be one of: :p.', ['p' => implode(', ', Pakistan::PROVINCES)]);
            }
            $level = null;
            if (($l = Importing::text($r['price_level'] ?? '')) !== '') {
                $level = $levels->first(fn ($x) => strcasecmp($x->name, $l) === 0);
                if (! $level) {
                    $msgs[] = __('Price level ":l" does not exist.', ['l' => $l]);
                }
            }
            $code = Importing::text($r['code'] ?? '');
            if ($code !== '' && isset($seen[mb_strtolower($code)])) {
                $msgs[] = __('Code :c is in the file twice (row :r).', ['c' => $code, 'r' => $seen[mb_strtolower($code)]]);
            }
            if ($code !== '') {
                $seen[mb_strtolower($code)] = $line;
            }
            if ($msgs) {
                $this->fail($line, $msgs);

                continue;
            }
            $this->each($line, function () use ($r, $code, $level, $province) {
                $values = array_filter([
                    'type' => $r['type'], 'name' => Importing::text($r['name']),
                    'contact_person' => Importing::text($r['contact_person'] ?? ''), 'phone' => Importing::text($r['phone'] ?? ''),
                    'email' => Importing::text($r['email'] ?? ''), 'address' => Importing::text($r['address'] ?? ''), 'city' => Importing::text($r['city'] ?? ''),
                    'province' => $province !== '' ? collect(Pakistan::PROVINCES)->first(fn ($p) => strcasecmp($p, $province) === 0) : '',
                    'ntn' => Importing::text($r['ntn'] ?? ''), 'cnic' => Importing::text($r['cnic'] ?? ''),
                    'price_level_id' => $level?->id,
                ], fn ($v) => $v !== null && $v !== '');
                foreach (['credit_limit' => 'float', 'credit_days' => 'int'] as $k => $cast) {
                    if (($r[$k] ?? '') !== '' && $r[$k] !== null) {
                        $values[$k] = $cast === 'int' ? (int) Importing::number($r[$k]) : Importing::number($r[$k]);
                    }
                }
                if (($r['filer'] ?? '') !== '' && $r['filer'] !== null) {
                    $values['is_filer'] = Importing::yes($r['filer']);
                }
                $party = $code !== '' ? Party::where('code', $code)->first() : null;
                if ($party) {
                    $party->update($values);
                    $this->updated();
                } else {
                    $party = Party::create($values + ['code' => $code ?: app(SequenceService::class)->next($r['type'] === 'supplier' ? 'supplier' : 'customer')]);
                    $this->created();
                }
                if (($r['opening_balance'] ?? '') !== '' && $r['opening_balance'] !== null) {
                    app(StockDocumentService::class)->partyOpening($party, Importing::number($r['opening_balance']), $this->date());
                }
            });
        }
    }
}
