<?php

namespace App\Http\Controllers\Trade;

use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\Invoice;
use App\Models\LandedCost;
use App\Services\LandedCostService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** Extra purchase expenses (landed cost) on purchase bills. */
class LandedCostController extends Controller
{
    public function __construct(private LandedCostService $service) {}

    public function index(Request $request): View
    {
        $this->allow('purchases.view');
        $docs = LandedCost::with(['invoices:id,number,party_id', 'invoices.party:id,name'])
            ->when($request->filled('from'), fn ($q) => $q->whereDate('date', '>=', $request->date('from')))
            ->when($request->filled('to'), fn ($q) => $q->whereDate('date', '<=', $request->date('to')))
            ->latest('date')->latest('id')->paginate(30)->withQueryString();

        return view('purchases.landed-costs.index', compact('docs'));
    }

    public function create(Request $request): View
    {
        $this->allow('purchases.create');
        $bills = Invoice::with('party:id,name')->where('type', 'purchase')->latest('date')->latest('id')->limit(300)->get(['id', 'number', 'date', 'party_id', 'total', 'reference']);
        $selected = collect((array) $request->input('invoice', []))->map(fn ($v) => (int) $v)->all();
        if ($selected && ($missing = Invoice::with('party:id,name')->where('type', 'purchase')->whereIn('id', array_diff($selected, $bills->pluck('id')->all()))->get())->isNotEmpty()) {
            $bills = $bills->concat($missing);
        }

        return view('purchases.landed-costs.form', [
            'bills' => $bills,
            'selected' => $selected,
            'accounts' => Account::cashOrBank()->where('is_group', false)->where('is_active', true)->orderBy('code')->get(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->allow('purchases.create');
        $data = $request->validate([
            'date' => ['required', 'date', 'before_or_equal:today'],
            'method' => ['required', 'in:value,quantity'],
            'notes' => ['nullable', 'string', 'max:500'],
            'invoice_ids' => ['required', 'array', 'min:1'],
            'invoice_ids.*' => ['integer', $this->owned('invoices')],
            'charges' => ['required', 'array', 'min:1'],
            'charges.*.description' => ['nullable', 'string', 'max:120'],
            'charges.*.amount' => ['nullable', 'numeric', 'min:0'],
            'charges.*.party_id' => ['nullable', $this->owned('parties')],
            'charges.*.account_id' => ['nullable', $this->owned('accounts')],
        ], ['invoice_ids.required' => __('Choose the purchase bills these expenses belong to.')]);
        // Each line is either paid now from an account, or owed to a supplier.
        $data['charges'] = array_map(fn ($c) => ! empty($c['account_id']) ? ['party_id' => null] + $c : $c, $data['charges']);
        $doc = $this->service->create($data);

        return redirect()->route('landed-costs.show', $doc)->with('success', __(':n saved: :a added to the cost of the items.', ['n' => $doc->number, 'a' => money($doc->total)]));
    }

    public function show(LandedCost $landedCost): View
    {
        $this->allow('purchases.view');
        $landedCost->load(['invoices.party:id,name', 'charges.party:id,name', 'charges.account:id,code,name', 'items.product:id,name,sku', 'items.variant:id,name', 'creator:id,name']);

        return view('purchases.landed-costs.show', ['doc' => $landedCost]);
    }

    public function destroy(LandedCost $landedCost): RedirectResponse
    {
        $this->allow('purchases.delete');
        $this->service->delete($landedCost);

        return redirect()->route('landed-costs.index')->with('success', __('Deleted.'));
    }
}
