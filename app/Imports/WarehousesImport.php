<?php

namespace App\Imports;

use App\Models\Branch;
use App\Models\Warehouse;
use App\Support\Importing;

class WarehousesImport extends Importer
{
    public function key(): string { return 'warehouses'; }

    public function title(): string { return 'Warehouses / godowns'; }

    public function permission(): string { return 'branches.create'; }

    public function feature(): ?string { return 'multi_warehouse'; }

    public function description(): string
    {
        return 'Stock locations under each branch.';
    }

    public function columns(): array
    {
        return [
            ['Branch', true, 'Branch name or code (add branches in Settings first)', 'Main Branch'],
            ['Warehouse', true, '', 'Godown 2'],
            ['Default', false, 'yes = stock goes here unless another warehouse is chosen', 'no'],
        ];
    }

    public function lists(): array
    {
        return ['Branch' => Branch::orderBy('name')->pluck('name')->all()];
    }

    public function existing(): ?int
    {
        return Warehouse::count();
    }

    protected function import(array $rows): void
    {
        $branches = Branch::all();
        foreach ($rows as $line => $r) {
            $msgs = $this->required($r, 'branch', 'warehouse');
            $b = Importing::text($r['branch'] ?? '');
            $branch = $branches->first(fn ($x) => strcasecmp($x->name, $b) === 0 || strcasecmp((string) $x->code, $b) === 0);
            if ($b !== '' && ! $branch) {
                $msgs[] = __('Branch ":b" does not exist. Add it under Settings → Branches first.', ['b' => $b]);
            }
            if ($msgs) {
                $this->fail($line, $msgs);

                continue;
            }
            $this->each($line, function () use ($r, $branch) {
                $name = Importing::text($r['warehouse']);
                $wh = Warehouse::where('branch_id', $branch->id)->get()->first(fn ($w) => strcasecmp($w->name, $name) === 0);
                $default = Importing::yes($r['default'] ?? null);
                if ($default) {
                    Warehouse::where('is_default', true)->update(['is_default' => false]);
                }
                if ($wh) {
                    $wh->update(['is_active' => true] + ($default ? ['is_default' => true] : []));
                    $this->updated();
                } else {
                    Warehouse::create(['branch_id' => $branch->id, 'name' => $name, 'is_default' => $default]);
                    $this->created();
                }
            });
        }
    }
}
