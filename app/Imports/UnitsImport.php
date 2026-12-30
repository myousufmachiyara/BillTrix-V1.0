<?php

namespace App\Imports;

use App\Models\Unit;
use App\Support\Importing;

class UnitsImport extends Importer
{
    public function key(): string { return 'units'; }

    public function title(): string { return 'Units'; }

    public function permission(): string { return 'imports.products'; }

    public function description(): string
    {
        return 'Units you buy and sell in (piece, dozen, kg, yard, than …).';
    }

    public function columns(): array
    {
        return [
            ['Name', true, '', 'Yard'],
            ['Short name', true, 'Used in the product sheet, e.g. yd', 'yd'],
            ['Decimals', false, 'yes if you sell parts, like 2.5 kg', 'yes'],
        ];
    }

    public function lists(): array
    {
        return ['Units already in BillTrix' => Unit::orderBy('name')->get()->map(fn ($u) => $u->short_name.' — '.$u->name)->all()];
    }

    public function existing(): ?int
    {
        return Unit::count();
    }

    protected function import(array $rows): void
    {
        $units = Unit::all();
        foreach ($rows as $line => $r) {
            $msgs = $this->required($r, 'name', 'short_name');
            if (! Importing::isYesNo($r['decimals'] ?? null)) {
                $msgs[] = __('Decimals must be yes or no.');
            }
            if ($msgs) {
                $this->fail($line, $msgs);

                continue;
            }
            $this->each($line, function () use ($r, &$units) {
                $short = Importing::text($r['short_name']);
                $unit = $units->first(fn ($u) => strcasecmp($u->short_name, $short) === 0);
                $values = ['name' => Importing::text($r['name']), 'short_name' => $short, 'allow_decimal' => Importing::yes($r['decimals'] ?? null)];
                if ($unit) {
                    $unit->update($values);
                    $this->updated();
                } else {
                    $units->push(Unit::create($values));
                    $this->created();
                }
            });
        }
    }
}
