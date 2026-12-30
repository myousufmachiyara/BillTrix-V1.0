<?php

namespace App\Imports;

use App\Models\Recipe;
use App\Support\Importing;

class RecipesImport extends Importer
{
    public function key(): string { return 'recipes'; }

    public function title(): string { return 'Recipes (BOM)'; }

    public function permission(): string { return 'production.recipes'; }

    public function feature(): ?string { return 'production'; }

    public function description(): string
    {
        return 'What one batch of each finished item uses: one row per raw material.';
    }

    public function columns(): array
    {
        return [
            ['Recipe', true, 'Rows with the same recipe name are one recipe', 'Lawn Suit 3pc'],
            ['Finished SKU', true, 'SKU or barcode of the finished item (or its variation)', 'LS-3PC'],
            ['Batch makes', false, 'Base units one batch makes; blank = 1', 1],
            ['Labour per batch', false, 'Rs', 400],
            ['Material SKU', true, 'SKU or barcode of the raw material', 'FAB-LAWN'],
            ['Material qty', true, 'Base units per batch', 4.5],
        ];
    }

    public function examples(): array
    {
        return [['Lawn Suit 3pc', 'LS-3PC', 1, 400, 'FAB-LAWN', 4.5], ['Lawn Suit 3pc', 'LS-3PC', 1, 400, 'THREAD', 2]];
    }

    public function notes(): array
    {
        return ['A recipe with the same name is replaced by the one in the file.'];
    }

    public function existing(): ?int
    {
        return Recipe::count();
    }

    protected function import(array $rows): void
    {
        $products = new ProductResolver;
        $groups = [];
        foreach ($rows as $line => $r) {
            $msgs = $this->required($r, 'recipe', 'finished_sku', 'material_sku', 'material_qty');
            [$fp, $fv] = $products->find(Importing::text($r['finished_sku'] ?? ''));
            [$mp, $mv] = $products->find(Importing::text($r['material_sku'] ?? ''));
            if (Importing::text($r['finished_sku'] ?? '') !== '' && ! $fp) {
                $msgs[] = __('No product with SKU or barcode :s.', ['s' => $r['finished_sku']]);
            } elseif ($fp?->has_variants && ! $fv) {
                $msgs[] = __('":n" has variations: use the SKU of the variation.', ['n' => $fp->name]);
            }
            if (Importing::text($r['material_sku'] ?? '') !== '' && ! $mp) {
                $msgs[] = __('No product with SKU or barcode :s.', ['s' => $r['material_sku']]);
            } elseif ($mp?->has_variants && ! $mv) {
                $msgs[] = __('":n" has variations: use the SKU of the variation.', ['n' => $mp->name]);
            }
            if ($fp && $mp && $fp->id === $mp->id && $fv?->id === $mv?->id) {
                $msgs[] = __('An item can\'t be used to make itself.');
            }
            foreach (['batch_makes', 'labour_per_batch', 'material_qty'] as $k) {
                if (($r[$k] ?? '') !== '' && $r[$k] !== null && (Importing::number($r[$k]) === null || Importing::number($r[$k]) < 0)) {
                    $msgs[] = __(':c must be a number of 0 or more.', ['c' => __($this->headingFor($k))]);
                }
            }
            if ($msgs) {
                $this->fail($line, $msgs);

                continue;
            }
            $groups[mb_strtolower(Importing::text($r['recipe']))][$line] = $r + ['_fp' => $fp, '_fv' => $fv, '_mp' => $mp, '_mv' => $mv];
        }
        foreach ($groups as $group) {
            $first = reset($group);
            $this->each(array_keys($group), function () use ($group, $first) {
                $name = Importing::text($first['recipe']);
                $recipe = Recipe::all()->first(fn ($x) => mb_strtolower($x->name) === mb_strtolower($name));
                $values = ['name' => $name, 'product_id' => $first['_fp']->id, 'variant_id' => $first['_fv']?->id,
                    'output_quantity' => Importing::number($first['batch_makes'] ?? null) ?: 1, 'labour_cost' => Importing::number($first['labour_per_batch'] ?? null) ?? 0, 'is_active' => true];
                $recipe ? $recipe->update($values) : $recipe = Recipe::create($values);
                $recipe->wasRecentlyCreated ? $this->created() : $this->updated();
                $recipe->items()->delete();
                $seen = [];
                foreach ($group as $line => $r) {
                    $key = $r['_mp']->id.'-'.(int) $r['_mv']?->id;
                    if (isset($seen[$key])) {
                        $this->fail($line, __('This material is listed twice.'));

                        continue;
                    }
                    $seen[$key] = true;
                    $recipe->items()->create(['product_id' => $r['_mp']->id, 'variant_id' => $r['_mv']?->id, 'quantity' => Importing::number($r['material_qty'])]);
                }
            });
        }
    }
}
