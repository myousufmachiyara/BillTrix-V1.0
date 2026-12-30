<?php

namespace App\Imports;

use App\Models\Category;
use App\Support\Importing;

class CategoriesImport extends Importer
{
    public function key(): string { return 'categories'; }

    public function title(): string { return 'Categories'; }

    public function permission(): string { return 'imports.products'; }

    public function description(): string
    {
        return 'Product categories and their subcategories.';
    }

    public function columns(): array
    {
        return [
            ['Category', true, '', 'Garments'],
            ['Subcategory', false, 'Leave blank for a main category', 'Ladies Kurta'],
        ];
    }

    public function examples(): array
    {
        return [['Garments', 'Ladies Kurta'], ['Garments', 'Gents Shalwar Kameez'], ['Grocery', '']];
    }

    public function notes(): array
    {
        return ['Names are matched without caring about capitals; existing ones are left as they are. The products sheet can also create categories on the fly.'];
    }

    public function existing(): ?int
    {
        return Category::count();
    }

    protected function import(array $rows): void
    {
        $resolver = new CategoryResolver;
        foreach ($rows as $line => $r) {
            if ($msgs = $this->required($r, 'category')) {
                $this->fail($line, $msgs);

                continue;
            }
            $this->each($line, function () use ($r, $resolver) {
                [, $made] = $resolver->resolve(Importing::text($r['category']), Importing::text($r['subcategory'] ?? ''));
                if ($made) {
                    $this->created($made);
                }
            });
        }
    }
}
