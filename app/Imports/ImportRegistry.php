<?php

namespace App\Imports;

/** Every spreadsheet import, in the order a new business usually moves its data in. */
class ImportRegistry
{
    public const STEPS = [
        'Setup' => [AccountsImport::class, UnitsImport::class, CategoriesImport::class, WarehousesImport::class],
        'Items' => [ProductsImport::class, VariantsImport::class, PackingsImport::class, RecipesImport::class],
        'Customers & suppliers' => [PartiesImport::class, CustomerPricesImport::class],
        'Opening position' => [OpeningBalancesImport::class, OpeningStockImport::class],
        'Bills' => [PurchasesImport::class, SalesImport::class],
    ];

    /** @return array<string, Importer> key => importer */
    public static function all(): array
    {
        $out = [];
        foreach (self::STEPS as $classes) {
            foreach ($classes as $class) {
                $i = new $class;
                $out[$i->key()] = $i;
            }
        }

        return $out;
    }

    public static function get(string $key): Importer
    {
        return self::all()[$key] ?? abort(404);
    }

    /** @return array<string, array<string, Importer>> step title => importers */
    public static function steps(): array
    {
        $all = self::all();

        return array_map(fn ($classes) => collect($classes)->mapWithKeys(fn ($c) => [($i = new $c)->key() => $all[$i->key()]])->all(), self::STEPS);
    }
}
