<?php

namespace App\Http\Controllers\Inventory;

use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\Production;
use App\Models\Recipe;
use App\Models\Warehouse;
use App\Services\ProductionService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class ProductionController extends Controller
{
    public function __construct(private ProductionService $service) {}

    public function index(Request $request): View
    {
        $this->allow('production.view');
        $runs = Production::with(['product:id,name', 'variant:id,name'])
            ->when($request->filled('from'), fn ($q) => $q->whereDate('date', '>=', $request->date('from')))
            ->when($request->filled('to'), fn ($q) => $q->whereDate('date', '<=', $request->date('to')))
            ->when($request->integer('product_id'), fn ($q, $p) => $q->where('product_id', $p))
            ->latest('date')->latest('id')->paginate(30)->withQueryString();
        $totals = Production::query()
            ->when($request->filled('from'), fn ($q) => $q->whereDate('date', '>=', $request->date('from')))
            ->when($request->filled('to'), fn ($q) => $q->whereDate('date', '<=', $request->date('to')))
            ->selectRaw('COUNT(*) n, SUM(material_cost) material, SUM(labour_cost) labour, SUM(total_cost) total')->first();

        return view('production.index', compact('runs', 'totals'));
    }

    public function create(Request $request): View
    {
        $this->allow('production.create');
        $recipes = Recipe::with(['product:id,name,track_batches,unit_id', 'product.unit:id,short_name', 'variant:id,name', 'items.product:id,name,unit_id,track_stock', 'items.product.unit:id,short_name', 'items.variant:id,name'])
            ->where('is_active', true)->orderBy('name')->get();
        $warehouse = Warehouse::where('is_default', true)->value('id') ?? Warehouse::value('id');

        return view('production.form', [
            'recipes' => $recipes,
            'recipe' => $recipes->firstWhere('id', $request->integer('recipe')),
            'warehouses' => Warehouse::where('is_active', true)->orderBy('name')->pluck('name', 'id'),
            'warehouse' => $warehouse,
            'canMake' => $recipes->mapWithKeys(fn ($r) => [$r->id => $this->service->canMake($r, $warehouse)]),
            'recipeData' => $recipes->mapWithKeys(fn ($r) => [$r->id => [
                'product_id' => $r->product_id, 'variant_id' => $r->variant_id, 'name' => $r->label(), 'output' => (float) $r->output_quantity, 'labour' => (float) $r->labour_cost,
                'items' => $r->items->map(fn ($i) => ['product_id' => $i->product_id, 'variant_id' => $i->variant_id, 'quantity' => (float) $i->quantity,
                    'name' => $i->product?->name.($i->variant ? ' — '.$i->variant->name : ''), 'unit' => $i->product?->unit?->short_name,
                    'stock' => $i->product?->track_stock ? app(\App\Services\StockService::class)->onHand($i->product_id, $warehouse, $i->variant_id) : null])->values(),
            ]]),
            'oldLines' => collect(old('items', []))->map(function ($i) {
                $p = \App\Models\Product::with('unit')->find($i['product_id'] ?? 0);
                $v = ! empty($i['variant_id']) ? \App\Models\ProductVariant::find($i['variant_id']) : null;

                return ['product_id' => $i['product_id'] ?? null, 'variant_id' => $i['variant_id'] ?? null, 'quantity' => (float) ($i['quantity'] ?? 0),
                    'name' => $p ? $p->name.($v ? ' — '.$v->name : '') : '?', 'unit' => $p?->unit?->short_name];
            })->values(),
            'accounts' => Account::where('is_group', false)->where('is_active', true)->whereIn('type', ['expense', 'liability', 'asset'])
                ->where(fn ($q) => $q->whereNull('subtype')->orWhereNotIn('subtype', ['receivable', 'payable', 'inventory']))->orderBy('code')->get(['id', 'code', 'name', 'system_key']),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->allow('production.create');
        $data = $request->validate([
            'date' => ['required', 'date', 'before_or_equal:today'],
            'recipe_id' => ['nullable', $this->owned('recipes')],
            'warehouse_id' => ['required', $this->owned('warehouses')],
            'output_warehouse_id' => ['nullable', $this->owned('warehouses')],
            'product_id' => ['required', $this->owned('products')],
            'variant_id' => ['nullable', $this->owned('product_variants')],
            'quantity' => ['required', 'numeric', 'gt:0'],
            'batch_no' => ['nullable', 'string', 'max:50'],
            'expiry_date' => ['nullable', 'date'],
            'labour_cost' => ['nullable', 'numeric', 'min:0'],
            'labour_account_id' => ['nullable', $this->owned('accounts')],
            'notes' => ['nullable', 'string', 'max:500'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => ['required', $this->owned('products')],
            'items.*.variant_id' => ['nullable', $this->owned('product_variants')],
            'items.*.quantity' => ['required', 'numeric', 'min:0'],
            'items.*.batch_no' => ['nullable', 'string', 'max:50'],
        ], ['items.required' => __('Add the raw materials used.')]);
        $run = $this->service->save($data);

        return redirect()->route('production.show', $run)->with('success', __(':n saved: :q made at :c each.', ['n' => $run->number, 'q' => qty($run->quantity), 'c' => money($run->unit_cost)]));
    }

    public function show(Production $production): View
    {
        $this->allow('production.view');
        $production->load(['product.unit', 'variant', 'items.product.unit', 'items.variant', 'warehouse', 'outputWarehouse', 'recipe', 'creator']);

        return view('production.show', ['run' => $production]);
    }

    public function destroy(Production $production): RedirectResponse
    {
        $this->allow('production.delete');
        $this->service->delete($production);

        return redirect()->route('production.index')->with('success', __('Deleted. Raw materials are back in stock.'));
    }
}
