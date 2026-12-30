<?php

namespace App\Http\Controllers\Inventory;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\Recipe;
use App\Models\Warehouse;
use App\Services\ProductionService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/** Recipes / bills of materials. */
class RecipeController extends Controller
{
    public function index(ProductionService $service): View
    {
        $this->allow('production.view');
        $recipes = Recipe::with(['product:id,name,unit_id', 'product.unit:id,short_name', 'variant:id,name', 'items.product:id,name,avg_cost,track_stock', 'items.variant:id,avg_cost'])
            ->withCount('productions')->orderByDesc('is_active')->orderBy('name')->get();
        $warehouse = Warehouse::where('is_default', true)->value('id') ?? Warehouse::value('id');

        return view('production.recipes', [
            'recipes' => $recipes,
            'canMake' => $recipes->mapWithKeys(fn ($r) => [$r->id => $service->canMake($r, $warehouse)]),
        ]);
    }

    public function create(): View
    {
        $this->allow('production.recipes');

        return view('production.recipe-form', ['recipe' => new Recipe(['output_quantity' => 1]), 'lines' => []]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->allow('production.recipes');
        $recipe = DB::transaction(function () use ($request) {
            $recipe = Recipe::create($this->validated($request));
            $this->syncItems($recipe, $request->input('items', []));

            return $recipe;
        });

        return redirect()->route('recipes.index')->with('success', __('Recipe ":n" saved.', ['n' => $recipe->name]));
    }

    public function edit(Recipe $recipe): View
    {
        $this->allow('production.recipes');
        $recipe->load(['product', 'variant', 'items.product.unit', 'items.variant']);

        return view('production.recipe-form', ['recipe' => $recipe, 'lines' => $recipe->items->map(fn ($i) => [
            'product_id' => $i->product_id, 'variant_id' => $i->variant_id, 'quantity' => (float) $i->quantity,
            'name' => $i->product->name.($i->variant ? ' — '.$i->variant->name : ''), 'unit' => $i->product->unit?->short_name,
        ])->all()]);
    }

    public function update(Request $request, Recipe $recipe): RedirectResponse
    {
        $this->allow('production.recipes');
        DB::transaction(function () use ($request, $recipe) {
            $recipe->update($this->validated($request));
            $this->syncItems($recipe, $request->input('items', []));
        });

        return redirect()->route('recipes.index')->with('success', __('Recipe ":n" saved.', ['n' => $recipe->name]));
    }

    public function destroy(Recipe $recipe): RedirectResponse
    {
        $this->allow('production.recipes');
        if ($recipe->productions()->exists()) {
            $recipe->update(['is_active' => false]);

            return back()->with('success', __('This recipe has been used, so it was switched off instead of deleted.'));
        }
        $recipe->delete();

        return back()->with('success', __('Deleted.'));
    }

    private function validated(Request $request): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'product_id' => ['required', $this->owned('products')],
            'variant_id' => ['nullable', $this->owned('product_variants')],
            'output_quantity' => ['required', 'numeric', 'gt:0'],
            'labour_cost' => ['nullable', 'numeric', 'min:0'],
            'notes' => ['nullable', 'string', 'max:500'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => ['required', $this->owned('products')],
            'items.*.variant_id' => ['nullable', $this->owned('product_variants')],
            'items.*.quantity' => ['required', 'numeric', 'gt:0'],
        ], ['items.required' => __('Add the raw materials one batch uses.')]);
        $product = Product::findOrFail($data['product_id']);
        if ($product->has_variants && empty($data['variant_id'])) {
            throw ValidationException::withMessages(['product_id' => __('Choose a variation (size, colour…) for ":name".', ['name' => $product->name])]);
        }

        return collect($data)->except('items')->all() + ['labour_cost' => $data['labour_cost'] ?? 0, 'is_active' => $request->boolean('is_active', true)];
    }

    private function syncItems(Recipe $recipe, array $items): void
    {
        $recipe->items()->delete();
        $seen = [];
        foreach (array_values($items) as $i => $item) {
            $key = $item['product_id'].'-'.($item['variant_id'] ?? '');
            if ((int) $item['product_id'] === (int) $recipe->product_id && (int) ($item['variant_id'] ?? 0) === (int) $recipe->variant_id) {
                throw ValidationException::withMessages(["items.$i.product_id" => __('An item can\'t be used to make itself.')]);
            }
            if (isset($seen[$key])) {
                throw ValidationException::withMessages(["items.$i.product_id" => __('This material is listed twice.')]);
            }
            $seen[$key] = true;
            $recipe->items()->create(['product_id' => $item['product_id'], 'variant_id' => ($item['variant_id'] ?? null) ?: null, 'quantity' => $item['quantity']]);
        }
    }
}
