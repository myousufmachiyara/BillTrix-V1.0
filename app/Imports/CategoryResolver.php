<?php

namespace App\Imports;

use App\Models\Category;

/** Finds or creates "Category › Subcategory" by name (case-insensitive). */
class CategoryResolver
{
    private array $cache = [];

    /** @return array{0:?int, 1:int} category id to use, how many categories were created */
    public function resolve(string $category, string $sub = ''): array
    {
        $category = trim($category);
        $sub = trim($sub);
        if ($category === '') {
            return [null, 0];
        }
        $made = 0;
        $parent = $this->find($category, null, $made);
        if ($sub === '') {
            return [$parent, $made];
        }

        return [$this->find($sub, $parent, $made), $made];
    }

    private function find(string $name, ?int $parentId, int &$made): int
    {
        $key = ($parentId ?? 0).'|'.mb_strtolower($name);
        if (! isset($this->cache[$key])) {
            $existing = Category::where('parent_id', $parentId)->get()->first(fn ($c) => mb_strtolower($c->name) === mb_strtolower($name));
            if (! $existing) {
                $existing = Category::create(['name' => mb_substr($name, 0, 120), 'parent_id' => $parentId]);
                $made++;
            }
            $this->cache[$key] = $existing->id;
        }

        return $this->cache[$key];
    }
}
