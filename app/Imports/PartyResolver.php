<?php

namespace App\Imports;

use App\Models\Party;

/** Finds a customer / supplier by code or exact name. */
class PartyResolver
{
    private array $cache = [];

    public function find(string $codeOrName, string $side): ?Party
    {
        $key = mb_strtolower(trim($codeOrName)).'|'.$side;
        if ($codeOrName === '') {
            return null;
        }
        if (! array_key_exists($key, $this->cache)) {
            $q = fn () => Party::query()->when($side === 'customer', fn ($x) => $x->customers(), fn ($x) => $x->suppliers());
            $party = $q()->where('code', trim($codeOrName))->first();
            if (! $party) {
                $byName = $q()->where('name', trim($codeOrName))->get();
                $party = $byName->count() === 1 ? $byName->first() : null;
            }
            $this->cache[$key] = $party;
        }

        return $this->cache[$key];
    }

    public function remember(string $codeOrName, string $side, Party $party): void
    {
        $this->cache[mb_strtolower(trim($codeOrName)).'|'.$side] = $party;
    }
}
