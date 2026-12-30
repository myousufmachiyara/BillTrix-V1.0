<?php

namespace App\Http\Controllers\Trade;

use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\Product;
use App\Models\Promotion;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** Offers applied automatically on sales. */
class PromotionController extends Controller
{
    public function index(): View
    {
        $this->allow('promotions.view');
        $offers = Promotion::with('category:id,name')->withCount('products')->withSum('uses', 'amount')->withCount('uses')
            ->orderByDesc('is_active')->latest('id')->get();

        return view('promotions.index', compact('offers'));
    }

    public function create(): View
    {
        $this->allow('promotions.manage');

        return $this->form(new Promotion(['type' => 'percent', 'applies_to' => 'all', 'starts_on' => today()]));
    }

    public function store(Request $request): RedirectResponse
    {
        $this->allow('promotions.manage');
        $offer = Promotion::create($data = $this->validated($request));
        $offer->products()->sync($data['applies_to'] === 'products' ? $request->input('product_ids', []) : []);

        return redirect()->route('promotions.index')->with('success', __('Offer ":n" saved.', ['n' => $offer->name]));
    }

    public function edit(Promotion $promotion): View
    {
        $this->allow('promotions.manage');

        return $this->form($promotion->load('products:id,name,sku'));
    }

    public function update(Request $request, Promotion $promotion): RedirectResponse
    {
        $this->allow('promotions.manage');
        $promotion->update($data = $this->validated($request));
        $promotion->products()->sync($data['applies_to'] === 'products' ? $request->input('product_ids', []) : []);

        return redirect()->route('promotions.index')->with('success', __('Offer ":n" saved.', ['n' => $promotion->name]));
    }

    public function destroy(Promotion $promotion): RedirectResponse
    {
        $this->allow('promotions.manage');
        if ($promotion->uses()->exists()) {
            $promotion->update(['is_active' => false]);

            return back()->with('success', __('This offer has been used on bills, so it was switched off instead of deleted.'));
        }
        $promotion->delete();

        return back()->with('success', __('Deleted.'));
    }

    private function form(Promotion $offer): View
    {
        return view('promotions.form', [
            'offer' => $offer,
            'categories' => Category::orderBy('name')->get(['id', 'name', 'parent_id']),
            'chosen' => $offer->exists ? $offer->products : Product::whereIn('id', old('product_ids', []))->get(['id', 'name', 'sku']),
        ]);
    }

    private function validated(Request $request): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'type' => ['required', Rule::in(array_keys(Promotion::TYPES))],
            'value' => ['nullable', 'required_if:type,percent', 'required_if:type,bill', 'numeric', 'gt:0', 'max:100'],
            'applies_to' => ['required', Rule::in(array_keys(Promotion::TARGETS))],
            'category_id' => ['nullable', 'required_if:applies_to,category', $this->owned('categories')],
            'product_ids' => ['nullable', 'required_if:applies_to,products', 'array'],
            'product_ids.*' => [$this->owned('products')],
            'buy_qty' => ['nullable', 'required_if:type,buy_get', 'numeric', 'gt:0'],
            'get_qty' => ['nullable', 'required_if:type,buy_get', 'numeric', 'gt:0'],
            'min_amount' => ['nullable', 'required_if:type,bill', 'numeric', 'min:0'],
            'starts_on' => ['nullable', 'date'],
            'ends_on' => ['nullable', 'date', 'after_or_equal:starts_on'],
            'is_active' => ['boolean'],
        ], [
            'value.required_if' => __('Give the % off.'),
            'category_id.required_if' => __('Choose the category.'),
            'product_ids.required_if' => __('Choose at least one item.'),
            'buy_qty.required_if' => __('Give how many to buy and how many are free.'),
            'get_qty.required_if' => __('Give how many to buy and how many are free.'),
            'min_amount.required_if' => __('Give the smallest bill the offer works on.'),
        ]);
        if ($data['type'] === 'bill') {
            $data['applies_to'] = 'all';
        }
        if ($data['type'] === 'buy_get') {
            $data['value'] = 0;
        }
        $data['is_active'] = $request->boolean('is_active');

        return collect($data)->except('product_ids')->all() + ['category_id' => null];
    }
}
