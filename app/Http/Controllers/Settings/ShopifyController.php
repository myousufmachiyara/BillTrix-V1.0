<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\ShopifyOrder;
use App\Models\ShopifyStore;
use App\Models\Warehouse;
use App\Services\ShopifyService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** Settings → Shopify: connect stores, move products, stock, prices and orders. */
class ShopifyController extends Controller
{
    public function __construct(private ShopifyService $shopify) {}

    public function index(): View
    {
        $this->allow('shopify.manage');

        return view('settings.shopify.index', [
            'stores' => ShopifyStore::withCount(['links', 'orders as failed_orders_count' => fn ($q) => $q->where('status', 'failed')])->orderBy('name')->get(),
            'warehouses' => Warehouse::where('is_active', true)->orderBy('name')->pluck('name', 'id'),
            'accounts' => Account::cashOrBank()->where('is_group', false)->orderBy('code')->pluck('name', 'id'),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->allow('shopify.manage');
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'shop_domain' => ['required', 'string', 'max:190'],
            'method' => ['required', 'in:token,client'],
            'token' => ['required_if:method,token', 'nullable', 'string', 'max:255'],
            'client_id' => ['required_if:method,client', 'nullable', 'string', 'max:255'],
            'client_secret' => ['required_if:method,client', 'nullable', 'string', 'max:255'],
            'warehouse_id' => ['nullable', $this->owned('warehouses')],
            'account_id' => ['nullable', $this->owned('accounts')],
        ]);
        $domain = ShopifyStore::normalizeDomain($data['shop_domain']);
        if (! $domain) {
            return back()->withInput($request->except('token', 'client_secret'))->withErrors(['shop_domain' => __('Use the store\'s *.myshopify.com address, e.g. yourstore.myshopify.com (Shopify Admin → Settings → Domains).')]);
        }
        if (ShopifyStore::where('shop_domain', $domain)->where('status', 'connected')->exists()) {
            return back()->withInput($request->except('token', 'client_secret'))->withErrors(['shop_domain' => __('This store is already connected.')]);
        }
        $store = ShopifyStore::updateOrCreate(['shop_domain' => $domain], ['name' => $data['name'], 'status' => 'pending',
            'warehouse_id' => $data['warehouse_id'] ?? Warehouse::where('is_default', true)->value('id'), 'account_id' => $data['account_id'] ?? null]);
        if ($data['method'] === 'token') {
            $store->setToken(trim($data['token']));
        } else {
            $store->setClientCredentials(trim($data['client_id']), trim($data['client_secret']));
            if ($error = $store->requestToken()) {
                $store->update(['status' => 'failed', 'last_error' => $error]);

                return back()->withInput($request->except('token', 'client_secret'))->withErrors(['shop_domain' => $error]);
            }
        }
        if ($error = $this->shopify->verify($store->fresh())) {
            $store->update(['status' => 'failed', 'last_error' => $error]);

            return back()->withInput($request->except('token', 'client_secret'))->withErrors(['shop_domain' => $error]);
        }
        $this->shopify->party($store->fresh());

        return redirect()->route('shopify.show', $store)->with('success', __(':n connected. Next: import its products so they are linked to your items.', ['n' => $store->name]));
    }

    public function show(ShopifyStore $shopify): View
    {
        $this->allow('shopify.manage');

        return view('settings.shopify.show', [
            'store' => $shopify->loadCount('links'),
            'warehouses' => Warehouse::where('is_active', true)->orderBy('name')->pluck('name', 'id'),
            'accounts' => Account::cashOrBank()->where('is_group', false)->orderBy('code')->pluck('name', 'id'),
            'pushable' => $this->shopify->pushable($shopify)->count(),
            'orders' => $shopify->orders()->with('invoice:id,number')->latest('ordered_at')->limit(50)->get(),
            'logs' => $shopify->logs()->with('user:id,name')->latest('id')->limit(15)->get(),
        ]);
    }

    public function update(Request $request, ShopifyStore $shopify): RedirectResponse
    {
        $this->allow('shopify.manage');
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'warehouse_id' => ['required', $this->owned('warehouses')],
            'account_id' => ['nullable', $this->owned('accounts')],
            'location_id' => ['nullable', 'string', 'max:40', 'regex:/^\d+$/'],
            'brands' => ['nullable', 'string', 'max:2000'],
        ]);
        $shopify->update($data + ['sync_orders' => $request->boolean('sync_orders'), 'sync_stock' => $request->boolean('sync_stock')]);

        return back()->with('success', __('Saved.'));
    }

    public function action(Request $request, ShopifyStore $shopify, string $action): RedirectResponse
    {
        $this->allow('shopify.manage');
        abort_unless($shopify->isConnected(), 409, __('Connect the store first.'));
        @set_time_limit(600);
        try {
            $message = match ($action) {
                'import-products' => (fn ($r) => __('Products: :c new, :l linked, :f failed.', ['c' => $r['created'], 'l' => $r['linked'], 'f' => $r['failed']]))($this->shopify->importProducts($shopify, $request->boolean('opening_stock'))),
                'push-products' => (fn ($r) => __('Pushed: :c created as drafts, :l already there, :f failed.', ['c' => $r['created'], 'l' => $r['linked'], 'f' => $r['failed']]).($r['left'] ? ' '.__(':n more — push again.', ['n' => $r['left']]) : ''))($this->shopify->pushProducts($shopify)),
                'push-stock' => (fn ($r) => __('Stock sent for :n items.', ['n' => $r['done']]).($r['failed'] ? ' '.__(':n failed.', ['n' => $r['failed']]) : ''))($this->shopify->pushStock($shopify)),
                'push-prices' => (fn ($r) => __('Prices sent for :n items.', ['n' => $r['done']]).($r['failed'] ? ' '.__(':n failed.', ['n' => $r['failed']]) : ''))($this->shopify->pushPrices($shopify)),
                'import-orders' => (fn ($r) => __('Orders: :i billed, :f need attention.', ['i' => $r['imported'], 'f' => $r['failed']]))($this->shopify->importOrders($shopify)),
                default => abort(404),
            };
        } catch (\RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', $message);
    }

    public function retry(ShopifyStore $shopify, ShopifyOrder $order): RedirectResponse
    {
        $this->allow('shopify.manage');
        abort_unless($order->shopify_store_id === $shopify->id && $order->status === 'failed' && $order->payload, 404);
        $r = $this->shopify->importOrder($shopify, $order->payload);

        return back()->with($r['status'] === 'imported' ? 'success' : 'error', $r['status'] === 'imported' ? __('Order :n billed.', ['n' => $order->name]) : $r['message']);
    }

    public function destroy(ShopifyStore $shopify): RedirectResponse
    {
        $this->allow('shopify.manage');
        $shopify->delete();   // invoices already made from its orders stay

        return redirect()->route('shopify.index')->with('success', __('Store disconnected. Bills made from its orders are kept.'));
    }
}
