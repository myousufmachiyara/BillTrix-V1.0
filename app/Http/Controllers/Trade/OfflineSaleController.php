<?php

namespace App\Http\Controllers\Trade;

use App\Http\Controllers\Controller;
use App\Models\Invoice;
use App\Models\Party;
use App\Models\Product;
use App\Services\InvoiceService;
use App\Support\Books;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Sale invoices made with no internet: the form keeps a copy of items and customers on the device,
 * queues bills there with their own id, and sends them here (once) when the connection is back.
 */
class OfflineSaleController extends Controller
{
    public function catalog(Request $request): JsonResponse
    {
        $this->allow('sales.create');
        $warehouseId = $request->integer('warehouse_id') ?: null;
        $walkIn = Party::where('is_walk_in', true)->first();
        $products = Product::with(['unit', 'units.unit', 'prices', 'taxRate'])->where('is_active', true)->orderBy('name')->limit(10000)->get();

        return response()->json([
            'generated_at' => now()->toIso8601String(),
            'products' => app(PosController::class)->rows($products, $warehouseId, $walkIn?->price_level_id)->values(),
            'customers' => Party::customers()->where('is_active', true)->orderBy('name')->limit(20000)
                ->get(['id', 'name', 'code', 'phone', 'credit_limit', 'is_walk_in', 'is_filer', 'wht_exempt', 'price_level_id'])
                ->map(fn ($p) => ['id' => $p->id, 'text' => $p->name.($p->phone ? ' · '.$p->phone : ''), 'code' => $p->code, 'walk_in' => $p->is_walk_in,
                    'credit_limit' => (float) $p->credit_limit, 'is_filer' => $p->is_filer, 'wht_exempt' => $p->wht_exempt, 'price_level_id' => $p->price_level_id]),
        ]);
    }

    public function store(Request $request, InvoiceService $invoices): JsonResponse
    {
        $this->allow('sales.create');
        $data = $request->validate([
            'client_uuid' => ['required', 'uuid'],
            'sold_at' => ['required', 'date', 'before_or_equal:today', 'after_or_equal:'.now()->subDays(7)->toDateString()],
            'party_id' => ['required', $this->owned('parties')->whereIn('type', ['customer', 'both'])],
            'warehouse_id' => ['required', $this->owned('warehouses')],
            'reference' => ['nullable', 'string', 'max:100'],
            'customer_name' => ['nullable', 'string', 'max:100'],
            'customer_phone' => ['nullable', 'string', 'max:30'],
            'discount' => ['nullable', 'numeric', 'min:0'],
            'other_charges' => ['nullable', 'numeric', 'min:0'],
            'round_off' => ['nullable', 'numeric', 'between:-100,100'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'payment_mode' => ['nullable', 'in:cash,credit'],
            'paid_amount' => ['nullable', 'numeric', 'min:0'],
            'payment_account_id' => ['nullable', $this->owned('accounts')->whereIn('subtype', ['cash', 'bank'])],
            'apply_offers' => ['boolean'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => ['required', $this->owned('products')],
            'items.*.variant_id' => ['nullable', $this->owned('product_variants')],
            'items.*.unit_id' => ['required', $this->owned('units')],
            'items.*.quantity' => ['required', 'numeric', 'gt:0'],
            'items.*.price' => ['required', 'numeric', 'min:0'],
            'items.*.discount_percent' => ['nullable', 'numeric', 'between:0,100'],
            'items.*.tax_rate' => ['nullable', 'numeric', 'between:0,100'],
            'items.*.batch_no' => ['nullable', 'string', 'max:50'],
        ]);

        // Sent twice (the reply got lost)? Answer with the bill already saved.
        if ($existing = Invoice::where('client_uuid', $data['client_uuid'])->first()) {
            return $this->saved($existing, true);
        }
        $date = substr($data['sold_at'], 0, 10);
        if (Books::isClosed($date)) {
            $data['notes'] = trim(__('Made offline on :date.', ['date' => \Carbon\Carbon::parse($date)->format('d-m-Y')]).' '.($data['notes'] ?? ''));
            $date = Books::firstOpenDate()->toDateString();
        }
        try {
            $invoice = Books::asDevice(fn () => $invoices->save('sale', collect($data)->except('sold_at')->all() + ['date' => $date]));
        } catch (\Illuminate\Database\UniqueConstraintViolationException $e) {
            return $this->saved(Invoice::where('client_uuid', $data['client_uuid'])->first() ?? throw $e, true);
        }

        return $this->saved($invoice);
    }

    private function saved(Invoice $invoice, bool $duplicate = false): JsonResponse
    {
        return response()->json(['id' => $invoice->id, 'number' => $invoice->number, 'total' => (float) $invoice->total, 'duplicate' => $duplicate,
            'url' => route('invoices.show', ['sales', $invoice])]);
    }
}
