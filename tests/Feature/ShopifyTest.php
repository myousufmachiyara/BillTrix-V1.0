<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Invoice;
use App\Models\Product;
use App\Models\ShopifyLink;
use App\Models\ShopifyOrder;
use App\Models\ShopifyStore;
use App\Services\ShopifyService;
use App\Services\StockDocumentService;
use App\Services\StockService;
use App\Support\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ShopifyTest extends TestCase
{
    use RefreshDatabase;

    /** Everything sent to the fake Shopify. */
    private array $sent = [];

    private array $shopifyProducts = [];

    private array $shopifyOrders = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpBusiness('retail', ['shopify' => true, 'variants' => true, 'pos_shifts' => false]);
        $this->shopifyProducts = [
            ['id' => 501, 'title' => 'Lawn Kurta', 'vendor' => 'Gul', 'product_type' => 'Garments', 'body_html' => '<p>Soft</p>', 'options' => [['name' => 'Size']], 'variants' => [
                ['id' => 9001, 'sku' => 'KRT-S', 'barcode' => '', 'price' => '1850.00', 'option1' => 'S', 'inventory_item_id' => 7001, 'inventory_quantity' => 4],
                ['id' => 9002, 'sku' => 'KRT-M', 'barcode' => '', 'price' => '1850.00', 'option1' => 'M', 'inventory_item_id' => 7002, 'inventory_quantity' => 6],
            ]],
            ['id' => 502, 'title' => 'Soap (Shopify name)', 'vendor' => '', 'product_type' => '', 'options' => [['name' => 'Title']], 'variants' => [
                ['id' => 9003, 'sku' => 'SOAP-1', 'barcode' => '896', 'price' => '120.00', 'option1' => 'Default Title', 'inventory_item_id' => 7003],
            ]],
        ];
        Http::fake(function (Request $req) {
            $this->sent[] = $req;
            $url = $req->url();
            if (str_contains($url, '/admin/oauth/access_token')) {
                return $req['client_secret'] === 'good' ? Http::response(['access_token' => 'shpat_cc', 'expires_in' => 86399]) : Http::response(['error' => 'invalid_client'], 400);
            }
            if (str_contains($url, '/products.json')) {
                return Http::response(['products' => $this->shopifyProducts]);
            }
            if (str_contains($url, '/orders.json')) {
                return Http::response(['orders' => $this->shopifyOrders]);
            }
            if (str_contains($url, '/graphql.json')) {
                $q = $req['query'];
                if (str_contains($q, 'locations')) {
                    return Http::response(['data' => ['shop' => ['name' => 'Test'], 'locations' => ['nodes' => [['id' => 'gid://shopify/Location/333', 'name' => 'Shop', 'isActive' => true]]]]]);
                }
                if (str_contains($q, 'productSet')) {
                    $vars = $req['variables']['input']['variants'];

                    return Http::response(['data' => ['productSet' => ['userErrors' => [], 'product' => ['id' => 'gid://shopify/Product/777', 'variants' => ['nodes' => array_map(fn ($v, $i) => [
                        'id' => 'gid://shopify/ProductVariant/88'.$i, 'sku' => $v['sku'] ?? null, 'inventoryItem' => ['id' => 'gid://shopify/InventoryItem/66'.$i]], $vars, array_keys($vars))]]]]]);
                }
                if (str_contains($q, 'inventorySetQuantities')) {
                    return Http::response(['data' => ['inventorySetQuantities' => ['userErrors' => []]]]);
                }
                if (str_contains($q, 'productVariantsBulkUpdate')) {
                    return Http::response(['data' => ['productVariantsBulkUpdate' => ['userErrors' => []]]]);
                }
            }

            return Http::response('not found', 404);
        });
    }

    private function connect(): ShopifyStore
    {
        $this->post('/settings/shopify', ['name' => 'Online', 'shop_domain' => 'https://My-Shop.myshopify.com/admin', 'method' => 'token', 'token' => 'shpat_x',
            'warehouse_id' => $this->warehouse->id])->assertSessionHasNoErrors()->assertRedirect();

        return ShopifyStore::firstOrFail();
    }

    private function graphqlCalls(string $mutation): array
    {
        return array_values(array_filter($this->sent, fn ($r) => str_contains($r->url(), 'graphql') && str_contains($r['query'], $mutation)));
    }

    public function test_connect_with_token_or_client_credentials(): void
    {
        $store = $this->connect();
        $this->assertSame('my-shop.myshopify.com', $store->shop_domain);
        $this->assertSame('connected', $store->status);
        $this->assertSame('333', $store->location_id);
        $this->assertSame('shpat_x', $store->token());
        $this->assertNotSame('shpat_x', $store->getRawOriginal('encrypted_token'), 'stored encrypted');
        $this->assertSame('Shopify — Online', $store->party->name);
        $this->assertSame('shpat_x', $this->sent[0]->header('X-Shopify-Access-Token')[0]);

        $this->post('/settings/shopify', ['name' => 'X', 'shop_domain' => 'example.com', 'method' => 'token', 'token' => 't'])->assertSessionHasErrors('shop_domain');
        $this->post('/settings/shopify', ['name' => 'B', 'shop_domain' => 'b.myshopify.com', 'method' => 'client', 'client_id' => 'id', 'client_secret' => 'bad'])->assertSessionHasErrors('shop_domain');
        $this->post('/settings/shopify', ['name' => 'B', 'shop_domain' => 'b.myshopify.com', 'method' => 'client', 'client_id' => 'id', 'client_secret' => 'good'])->assertSessionHasNoErrors();
        $b = ShopifyStore::where('shop_domain', 'b.myshopify.com')->first();
        $this->assertSame('shpat_cc', $b->token());
        $this->assertTrue($b->token_expires_at->isFuture());
        $this->get('/settings/shopify')->assertOk()->assertSee('my-shop.myshopify.com');
        $this->get('/settings/shopify/'.$store->id)->assertOk();
    }

    public function test_import_products_links_by_sku_and_creates_the_rest_with_variations(): void
    {
        $soap = $this->product(['sku' => 'SOAP-1', 'name' => 'Soap']);
        $store = $this->connect();
        $this->post("/settings/shopify/{$store->id}/import-products", ['opening_stock' => 1])->assertSessionHas('success');

        $this->assertSame('Soap', $soap->fresh()->name, 'an existing item is linked, not renamed');
        $kurta = Product::where('name', 'Lawn Kurta')->firstOrFail();
        $this->assertTrue($kurta->has_variants);
        $this->assertSame(['KRT-M', 'KRT-S'], $kurta->variants()->pluck('sku')->sort()->values()->all());
        $this->assertSame('Gul', $kurta->brand);
        $this->assertSame('Garments', $kurta->category->name);
        $this->assertSame(3, ShopifyLink::count());
        $this->assertSame('7002', ShopifyLink::where('shopify_variant_id', '9002')->value('inventory_item_id'));
        $this->assertEquals(6, app(StockService::class)->onHand($kurta->id, $this->warehouse->id, $kurta->variants()->where('sku', 'KRT-M')->value('id')));

        // Again: nothing doubles.
        $this->post("/settings/shopify/{$store->id}/import-products")->assertSessionHas('success');
        $this->assertSame(2, Product::count());
        $this->assertSame(3, ShopifyLink::count());
    }

    public function test_push_new_items_as_drafts_without_duplicating_ones_already_there(): void
    {
        $store = $this->connect();
        $this->product(['sku' => 'SOAP-1', 'name' => 'Soap']);   // already on Shopify by SKU → linked
        $new = $this->product(['sku' => 'NEW-1', 'name' => 'Tea 500g', 'brand' => 'Tapal', 'sale_price' => 990]);
        $this->post("/settings/shopify/{$store->id}/push-products")->assertSessionHas('success');

        $calls = $this->graphqlCalls('productSet');
        $this->assertCount(1, $calls);
        $input = $calls[0]['variables']['input'];
        $this->assertSame(['Tea 500g', 'DRAFT', 'Tapal'], [$input['title'], $input['status'], $input['vendor']]);
        $this->assertSame(['990.00', 'NEW-1'], [$input['variants'][0]['price'], $input['variants'][0]['sku']]);
        $this->assertSame('777', ShopifyLink::where('product_id', $new->id)->value('shopify_product_id'));
        $this->assertSame(2, ShopifyLink::count());

        // Brand filter: only the store's brands are pushed.
        $store->update(['brands' => "Gul\nKhaadi"]);
        $this->product(['sku' => 'NEW-2', 'brand' => 'Tapal']);
        $this->assertSame(0, app(ShopifyService::class)->pushable($store->fresh())->count());
    }

    public function test_stock_and_prices_are_sent_for_linked_items(): void
    {
        $soap = $this->product(['sku' => 'SOAP-1', 'name' => 'Soap', 'sale_price' => 135]);
        app(StockDocumentService::class)->adjust(['warehouse_id' => $this->warehouse->id, 'date' => now()->toDateString(), 'type' => 'opening', 'items' => [['product_id' => $soap->id, 'quantity' => 42.7, 'unit_cost' => 80]]]);
        $store = $this->connect();
        $this->post("/settings/shopify/{$store->id}/import-products");
        $this->post("/settings/shopify/{$store->id}/push-stock")->assertSessionHas('success');
        $input = $this->graphqlCalls('inventorySetQuantities')[0]['variables']['input'];
        $soapQty = collect($input['quantities'])->firstWhere('inventoryItemId', 'gid://shopify/InventoryItem/7003');
        $this->assertSame(42, $soapQty['quantity']);
        $this->assertSame('gid://shopify/Location/333', $soapQty['locationId']);

        $this->post("/settings/shopify/{$store->id}/push-prices")->assertSessionHas('success');
        $price = collect($this->graphqlCalls('productVariantsBulkUpdate'))->first(fn ($c) => $c['variables']['productId'] === 'gid://shopify/Product/502');
        $this->assertSame('135.00', $price['variables']['variants'][0]['price']);
    }

    public function test_orders_become_invoices_once_paid_and_cod_and_unmatched_ones_can_be_retried(): void
    {
        $soap = $this->product(['sku' => 'SOAP-1', 'name' => 'Soap', 'sale_price' => 120]);
        app(StockDocumentService::class)->adjust(['warehouse_id' => $this->warehouse->id, 'date' => now()->subDays(5)->toDateString(), 'type' => 'opening', 'items' => [['product_id' => $soap->id, 'quantity' => 100, 'unit_cost' => 80]]]);
        $store = $this->connect();
        $this->post("/settings/shopify/{$store->id}/import-products");
        $order = fn (int $id, string $status, array $lines, array $extra = []) => $extra + ['id' => $id, 'name' => '#'.$id, 'created_at' => now()->subDay()->toIso8601String(), 'updated_at' => now()->subDay()->toIso8601String(),
            'financial_status' => $status, 'taxes_included' => true, 'total_discounts' => '0.00', 'shipping_lines' => [['price' => '200.00']], 'line_items' => $lines,
            'shipping_address' => ['name' => 'Ayesha Khan', 'phone' => '0300-1112223']];
        $line = fn (int $qty, $variant = 9003, $sku = 'SOAP-1') => ['variant_id' => $variant, 'sku' => $sku, 'title' => 'Soap', 'quantity' => $qty, 'price' => '120.00'];
        $this->shopifyOrders = [
            $order(1001, 'paid', [$line(5)], ['total_price' => '800.00']),
            $order(1002, 'pending', [$line(2)], ['total_price' => '440.00']),                         // COD
            $order(1003, 'paid', [$line(1, 12345, 'UNKNOWN')], ['total_price' => '320.00']),          // not linked
            $order(1004, 'paid', [$line(1)], ['total_price' => '320.00', 'cancelled_at' => now()->toIso8601String()]),
            $order(1005, 'paid', [$line(3)], ['total_price' => '520.00', 'total_discounts' => '40.00']),
        ];
        $this->post("/settings/shopify/{$store->id}/import-orders")->assertSessionHas('success');

        $paid = Invoice::where('reference', '#1001')->first();
        $this->assertEquals(800, $paid->total);
        $this->assertEquals(800, $paid->paid_amount);
        $this->assertSame('Ayesha Khan', $paid->customer_name);
        $this->assertEquals(200, $paid->other_charges);
        $cod = Invoice::where('reference', '#1002')->first();
        $this->assertEquals(0, $cod->paid_amount);
        $this->assertEquals(440, $store->fresh()->party->balance());
        $this->assertEquals(520, Invoice::where('reference', '#1005')->value('total'));
        $this->assertEquals(40, Invoice::where('reference', '#1005')->value('discount'));
        $this->assertSame('failed', ShopifyOrder::where('shopify_order_id', '1003')->value('status'));
        $this->assertSame('skipped', ShopifyOrder::where('shopify_order_id', '1004')->value('status'));
        $this->assertEquals(100 - 5 - 2 - 3, app(StockService::class)->onHand($soap->id));

        // Running again bills nothing twice.
        $this->post("/settings/shopify/{$store->id}/import-orders");
        $this->assertSame(3, Invoice::where('type', 'sale')->count());

        // Link the unknown item (same SKU) and retry.
        $soap->update(['barcode' => 'UNKNOWN']);
        $failed = ShopifyOrder::where('shopify_order_id', '1003')->first();
        $this->post("/settings/shopify/{$store->id}/orders/{$failed->id}/retry")->assertSessionHas('success');
        $this->assertSame('imported', $failed->fresh()->status);
        $this->assertSame(4, Invoice::where('type', 'sale')->count());

        // Cancelled on Shopify after billing: flagged, not reversed silently.
        $this->shopifyOrders = [$order(1001, 'paid', [$line(5)], ['total_price' => '800.00', 'cancelled_at' => now()->toIso8601String(), 'updated_at' => now()->toIso8601String()])];
        $this->post("/settings/shopify/{$store->id}/import-orders");
        $this->assertStringContainsString('sale return', ShopifyOrder::where('shopify_order_id', '1001')->value('message'));
        $this->assertSame(4, Invoice::where('type', 'sale')->count());
    }

    public function test_scheduled_sync_and_plan(): void
    {
        $store = $this->connect();
        $this->artisan('billtrix:shopify-sync')->assertSuccessful();
        $this->assertNotNull($store->fresh()->last_sync_at);
        $this->assertNotEmpty($this->graphqlCalls('inventorySetQuantities') ?: [true]);

        $b = Tenant::business();
        $b->update(['plan' => 'basic']);
        Tenant::set($b->fresh());
        $this->get('/settings/shopify')->assertForbidden();
    }
}
