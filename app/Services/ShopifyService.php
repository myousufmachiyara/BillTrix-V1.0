<?php

namespace App\Services;

use App\Imports\CategoryResolver;
use App\Imports\ProductResolver;
use App\Models\Account;
use App\Models\AttributeValue;
use App\Models\Party;
use App\Models\Product;
use App\Models\ProductAttribute;
use App\Models\ShopifyLink;
use App\Models\ShopifyLog;
use App\Models\ShopifyOrder;
use App\Models\ShopifyStore;
use App\Models\StockBalance;
use App\Models\Unit;
use App\Models\Warehouse;
use App\Support\Books;
use App\Support\Importing;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * BillTrix ⇄ Shopify (several stores per business). Built on the HJ-2 integration:
 *  - products: import from Shopify (link by SKU / barcode, create the rest); push new BillTrix products as drafts;
 *  - stock: BillTrix is the stock book — quantities of the store's warehouse are sent to the Shopify location;
 *  - prices: sale prices sent to Shopify;
 *  - orders: Shopify orders become sale invoices (paid ones settled, COD / unpaid on the Shopify customer's account).
 */
class ShopifyService
{
    public const API_VERSION = '2026-07';

    /** Products pushed per click (keeps each request short on shared hosting). */
    public const PUSH_BATCH = 100;

    // ── API ────────────────────────────────────────────────────────────────

    private function base(ShopifyStore $store): string
    {
        return "https://{$store->shop_domain}/admin/api/".config('services.shopify.api_version', self::API_VERSION);
    }

    private function http(ShopifyStore $store)
    {
        $token = $store->validToken() ?? throw new RuntimeException(__('No valid Shopify access token — reconnect the store.'));

        return Http::timeout(60)->acceptJson()->withHeaders(['X-Shopify-Access-Token' => $token]);
    }

    /** GET with paging (Link: rel="next") and throttling; returns all items under $key. */
    public function getAll(ShopifyStore $store, string $path, string $key, array $query = [], int $max = 20000): array
    {
        $all = [];
        $url = $this->base($store).$path.'?'.http_build_query($query + ['limit' => 250]);
        while ($url && count($all) < $max) {
            $res = $this->retry(fn () => $this->http($store)->get($url));
            $this->fail($res);
            $all = array_merge($all, $res->json($key) ?? []);
            $url = preg_match('/<([^>]+)>;\s*rel="next"/', (string) $res->header('Link'), $m) ? $m[1] : null;
        }

        return $all;
    }

    public function graphql(ShopifyStore $store, string $query, array $variables = []): array
    {
        $res = $this->retry(fn () => $this->http($store)->post($this->base($store).'/graphql.json', ['query' => $query, 'variables' => $variables ?: new \stdClass]),
            fn (Response $r) => collect($r->json('errors') ?? [])->contains(fn ($e) => ($e['extensions']['code'] ?? null) === 'THROTTLED'));
        $this->fail($res);
        if ($errors = $res->json('errors')) {
            throw new RuntimeException(Str::limit(is_array($errors) ? collect($errors)->pluck('message')->filter()->implode('; ') : (string) $errors, 300));
        }

        return $res->json('data') ?? [];
    }

    private function retry(callable $call, ?callable $throttled = null): Response
    {
        for ($attempt = 1; ; $attempt++) {
            $res = $call();
            if (($res->status() === 429 || ($throttled && $throttled($res))) && $attempt < 5) {
                usleep(app()->runningUnitTests() ? 0 : 1_500_000 * $attempt);

                continue;
            }

            return $res;
        }
    }

    private function fail(Response $res): void
    {
        if (in_array($res->status(), [401, 403], true)) {
            throw new RuntimeException(__('Shopify refused access (HTTP :s). Check the app\'s permissions (read/write products, inventory and orders) and reconnect.', ['s' => $res->status()]));
        }
        if (! $res->successful()) {
            throw new RuntimeException(__('Shopify error (HTTP :s): :b', ['s' => $res->status(), 'b' => Str::limit($res->body(), 200)]));
        }
    }

    private function gid(string $type, string|int $id): string
    {
        return str_starts_with((string) $id, 'gid://') ? (string) $id : "gid://shopify/{$type}/{$id}";
    }

    private function num(?string $gid): ?string
    {
        return $gid === null ? null : Str::afterLast($gid, '/');
    }

    // ── connect ────────────────────────────────────────────────────────────

    /** Checks the connection and picks the Shopify location for stock. Returns an error or null. */
    public function verify(ShopifyStore $store): ?string
    {
        try {
            $data = $this->graphql($store, '{ shop { name } locations(first: 10) { nodes { id name isActive } } }');
        } catch (\Throwable $e) {
            return $e->getMessage();
        }
        $location = collect($data['locations']['nodes'] ?? [])->firstWhere('isActive', true) ?? ($data['locations']['nodes'][0] ?? null);
        $store->update(['status' => 'connected', 'last_error' => null, 'location_id' => $store->location_id ?: $this->num($location['id'] ?? null)]);

        return null;
    }

    /** The customer account Shopify orders are billed to. */
    public function party(ShopifyStore $store): Party
    {
        if ($store->party) {
            return $store->party;
        }
        $party = Party::create(['type' => 'customer', 'name' => 'Shopify — '.$store->name, 'code' => app(SequenceService::class)->next('customer')]);
        $store->update(['party_id' => $party->id]);

        return $party;
    }

    // ── products: Shopify → BillTrix ───────────────────────────────────────

    /** @return array{linked:int, created:int, failed:int, errors:array} */
    public function importProducts(ShopifyStore $store, bool $openingStock = false): array
    {
        $products = $this->getAll($store, '/products.json', 'products');
        $out = ['linked' => 0, 'created' => 0, 'failed' => 0, 'errors' => []];
        $resolver = new ProductResolver;
        $categories = new CategoryResolver;
        $opening = [];

        foreach ($products as $shp) {
            try {
                DB::transaction(function () use ($store, $shp, $resolver, $categories, $openingStock, &$out, &$opening) {
                    $variants = $shp['variants'] ?? [];
                    $single = count($variants) === 1 && in_array($variants[0]['option1'] ?? null, ['Default Title', null], true);
                    $matches = [];
                    foreach ($variants as $v) {
                        $link = ShopifyLink::where('shopify_store_id', $store->id)->where('shopify_variant_id', (string) $v['id'])->first();
                        $matches[$v['id']] = $link ? [$link->product, $link->variant] : $this->match($resolver, $v);
                    }
                    $product = collect($matches)->map(fn ($m) => $m[0])->filter()->first();
                    if (! $product) {
                        [$categoryId] = $categories->resolve((string) ($shp['product_type'] ?? ''));
                        $product = Product::create([
                            'name' => mb_substr($shp['title'], 0, 150), 'sku' => $single && filled($variants[0]['sku'] ?? null) && ! $resolver->isTaken('sku', $variants[0]['sku']) ? $variants[0]['sku'] : null,
                            'barcode' => $single && filled($variants[0]['barcode'] ?? null) && ! $resolver->isTaken('barcode', $variants[0]['barcode']) ? $variants[0]['barcode'] : null,
                            'brand' => ($shp['vendor'] ?? '') ?: null, 'category_id' => $categoryId, 'description' => trim(strip_tags($shp['body_html'] ?? '')) ?: null,
                            'unit_id' => (Unit::where('short_name', 'pcs')->first() ?? Unit::first())->id, 'sale_price' => (float) ($variants[0]['price'] ?? 0),
                            'has_variants' => ! $single,
                        ]);
                        $resolver->add($product);
                        $made = $single ? [] : $this->createVariants($product, $shp, $resolver);
                        $out['created']++;
                        foreach ($variants as $v) {
                            $matches[$v['id']] = [$product, $made[$v['id']] ?? null];
                            if ($openingStock && (float) ($v['inventory_quantity'] ?? 0) > 0 && $product->track_stock) {
                                $opening[] = ['product_id' => $product->id, 'variant_id' => $matches[$v['id']][1]?->id, 'quantity' => (float) $v['inventory_quantity'], 'unit_cost' => 0];
                            }
                        }
                    } else {
                        $out['linked']++;
                    }
                    foreach ($variants as $v) {
                        [$p, $var] = $matches[$v['id']];
                        if (! $p || ($p->id !== $product->id && ! $var)) {
                            continue;
                        }
                        ShopifyLink::updateOrCreate(['shopify_store_id' => $store->id, 'shopify_variant_id' => (string) $v['id']],
                            ['product_id' => $p->id, 'variant_id' => $var?->id, 'shopify_product_id' => (string) $shp['id'], 'inventory_item_id' => isset($v['inventory_item_id']) ? (string) $v['inventory_item_id'] : null]);
                    }
                });
            } catch (\Throwable $e) {
                $out['failed']++;
                $out['errors'][] = ($shp['title'] ?? $shp['id']).': '.($e instanceof ValidationException ? implode(' ', $e->validator->errors()->all()) : $e->getMessage());
            }
        }
        if ($opening && ($wh = $store->warehouse_id ?? Warehouse::where('is_default', true)->value('id'))) {
            app(StockDocumentService::class)->adjust(['warehouse_id' => $wh, 'date' => now()->toDateString(), 'type' => 'opening', 'notes' => __('Opening stock from Shopify :s', ['s' => $store->name]), 'items' => $opening]);
        }
        $this->log($store, 'import_products', $out['created'] + $out['linked'], $out['failed'], $out['errors'],
            __(':c new, :l linked to existing items', ['c' => $out['created'], 'l' => $out['linked']]));

        return $out;
    }

    private function match(ProductResolver $resolver, array $v): array
    {
        foreach ([$v['sku'] ?? '', $v['barcode'] ?? ''] as $code) {
            if (($code = trim((string) $code)) !== '' && ($hit = $resolver->find($code))[0]) {
                return $hit;
            }
        }

        return [null, null];
    }

    private function variantSku(Product $product, array $v): string
    {
        return trim((string) ($v['sku'] ?? '')) ?: 'SHP-'.$v['id'];
    }

    /** Creates the variations of a new product; returns Shopify variant id => ProductVariant. */
    private function createVariants(Product $product, array $shp, ProductResolver $resolver): array
    {
        $attrs = [];
        foreach ($shp['options'] ?? [] as $i => $opt) {
            $attrs['option'.($i + 1)] = ProductAttribute::all()->first(fn ($a) => mb_strtolower($a->name) === mb_strtolower($opt['name']))
                ?? ProductAttribute::create(['name' => mb_substr($opt['name'], 0, 60), 'sort' => ProductAttribute::count()]);
        }
        $rows = [];
        $combos = [];
        foreach ($shp['variants'] as $v) {
            $ids = [];
            foreach ($attrs as $key => $attr) {
                if (! filled($v[$key] ?? null)) {
                    continue;
                }
                $value = AttributeValue::where('attribute_id', $attr->id)->get()->first(fn ($x) => mb_strtolower($x->value) === mb_strtolower($v[$key]))
                    ?? AttributeValue::create(['attribute_id' => $attr->id, 'value' => mb_substr($v[$key], 0, 60), 'sort' => AttributeValue::where('attribute_id', $attr->id)->count()]);
                $ids[] = $value->id;
            }
            sort($ids);
            $combo = implode('-', $ids);
            if (isset($combos[$combo])) {
                continue;   // Shopify had two variants with the same options: the first one wins
            }
            $combos[$combo] = $v['id'];
            $sku = $this->variantSku($product, $v);
            $rows[] = ['value_ids' => $ids, 'sku' => $resolver->isTaken('sku', $sku) ? null : $sku,
                'barcode' => filled($v['barcode'] ?? null) && ! $resolver->isTaken('barcode', $v['barcode']) ? $v['barcode'] : null, 'sale_price' => (float) ($v['price'] ?? 0)];
        }
        app(VariantService::class)->sync($product, $rows);
        $made = [];
        foreach ($product->variants()->with('values')->get() as $variant) {
            $resolver->add($product, $variant);
            $made[$combos[$variant->values->pluck('id')->sort()->implode('-')] ?? 0] = $variant;
        }

        return $made;
    }

    // ── products: BillTrix → Shopify ───────────────────────────────────────

    /** Active products not yet on this store (and of its brands). */
    public function pushable(ShopifyStore $store)
    {
        $brands = $store->brandList();

        return Product::where('is_active', true)
            ->whereDoesntHave('shopifyLinks', fn ($q) => $q->where('shopify_store_id', $store->id))
            ->when($brands, fn ($q) => $q->whereIn(DB::raw('LOWER(TRIM(brand))'), $brands));
    }

    /** @return array{created:int, linked:int, failed:int, errors:array, left:int} */
    public function pushProducts(ShopifyStore $store, ?array $ids = null): array
    {
        $out = ['created' => 0, 'linked' => 0, 'failed' => 0, 'errors' => [], 'left' => 0];
        $query = $this->pushable($store)->when($ids, fn ($q) => $q->whereIn('id', $ids));
        $total = (clone $query)->count();
        $products = $query->with(['variants' => fn ($v) => $v->where('is_active', true)->with('values.attribute'), 'category'])->orderBy('id')->limit(self::PUSH_BATCH)->get();
        $out['left'] = max($total - $products->count(), 0);
        if ($products->isEmpty()) {
            return $out;
        }

        // What's already on Shopify (by SKU / barcode) is linked, never created twice.
        $existing = [];
        foreach ($this->getAll($store, '/products.json', 'products', ['fields' => 'id,variants']) as $p) {
            foreach ($p['variants'] ?? [] as $v) {
                foreach (['sku', 'barcode'] as $k) {
                    if (filled($v[$k] ?? null)) {
                        $existing[mb_strtolower(trim($v[$k]))] = ['product' => (string) $p['id'], 'variant' => (string) $v['id'], 'item' => isset($v['inventory_item_id']) ? (string) $v['inventory_item_id'] : null];
                    }
                }
            }
        }

        foreach ($products as $product) {
            try {
                $rows = $product->has_variants ? $product->variants : collect([null]);
                $hits = $rows->map(fn ($v) => $existing[mb_strtolower((string) ($v?->sku ?? $product->sku))] ?? ($existing[mb_strtolower((string) ($v?->barcode ?? $product->barcode))] ?? null));
                if ($hits->filter()->isNotEmpty()) {
                    foreach ($rows->values() as $i => $v) {
                        if ($h = $hits[$i]) {
                            ShopifyLink::updateOrCreate(['shopify_store_id' => $store->id, 'shopify_variant_id' => $h['variant']],
                                ['product_id' => $product->id, 'variant_id' => $v?->id, 'shopify_product_id' => $h['product'], 'inventory_item_id' => $h['item']]);
                        }
                    }
                    $out['linked']++;

                    continue;
                }
                $data = $this->graphql($store, 'mutation P($input: ProductSetInput!) { productSet(synchronous: true, input: $input) {
                    product { id variants(first: 250) { nodes { id sku barcode inventoryItem { id } } } } userErrors { field message } } }', ['input' => $this->productInput($product)]);
                if ($errors = $data['productSet']['userErrors'] ?? []) {
                    throw new RuntimeException(collect($errors)->map(fn ($e) => trim(implode('.', (array) ($e['field'] ?? [])).' '.($e['message'] ?? '')))->implode('; '));
                }
                $gid = $data['productSet']['product']['id'] ?? throw new RuntimeException(__('Shopify did not return the new product.'));
                foreach ($data['productSet']['product']['variants']['nodes'] ?? [] as $node) {
                    $variant = $product->has_variants ? $product->variants->first(fn ($v) => $v->sku === ($node['sku'] ?? null)) : null;
                    if ($product->has_variants && ! $variant) {
                        continue;
                    }
                    ShopifyLink::updateOrCreate(['shopify_store_id' => $store->id, 'shopify_variant_id' => $this->num($node['id'])],
                        ['product_id' => $product->id, 'variant_id' => $variant?->id, 'shopify_product_id' => $this->num($gid), 'inventory_item_id' => $this->num($node['inventoryItem']['id'] ?? null)]);
                }
                $out['created']++;
            } catch (\Throwable $e) {
                $out['failed']++;
                $out['errors'][] = ($product->sku ?: $product->name).': '.$e->getMessage();
            }
        }
        $this->log($store, 'push_products', $out['created'] + $out['linked'], $out['failed'], $out['errors'],
            __(':c created as drafts, :l already there (linked)', ['c' => $out['created'], 'l' => $out['linked']]).($out['left'] ? ' · '.__(':n more to push', ['n' => $out['left']]) : ''));

        return $out;
    }

    /** ProductSetInput: title, options, variants with price, SKU, barcode; created as a draft with stock tracked. */
    public function productInput(Product $product): array
    {
        $variant = fn (array $values, float $price, ?string $sku, ?string $barcode) => array_filter([
            'optionValues' => $values, 'price' => number_format($price, 2, '.', ''), 'inventoryItem' => ['tracked' => true],
            'sku' => $sku ?: null, 'barcode' => $barcode ?: null,
        ], fn ($x) => $x !== null);

        if (! $product->has_variants) {
            $options = [['name' => 'Title', 'position' => 1, 'values' => [['name' => 'Default Title']]]];
            $variants = [$variant([['optionName' => 'Title', 'name' => 'Default Title']], (float) $product->sale_price, $product->sku, $product->barcode)];
        } else {
            $names = [];
            foreach ($product->variants as $v) {
                foreach ($v->values as $val) {
                    $names[$val->attribute->name][$val->value] = true;
                }
            }
            if (count($names) > 3) {
                throw new RuntimeException(__('Shopify allows at most 3 options (e.g. Size, Colour).'));
            }
            $variants = [];
            $seen = [];
            foreach ($product->variants as $v) {
                $values = array_map(fn ($n) => ['optionName' => $n, 'name' => $v->values->first(fn ($x) => $x->attribute->name === $n)?->value ?? '-'], array_keys($names));
                $key = mb_strtolower(implode('|', array_column($values, 'name')));
                if (isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;
                $variants[] = $variant($values, (float) ($v->sale_price ?? $product->sale_price), $v->sku, $v->barcode);
            }
            $pos = 1;
            $options = array_map(fn ($n) => ['name' => $n, 'position' => $pos++, 'values' => array_map(fn ($x) => ['name' => (string) $x], array_keys($names[$n]))], array_keys($names));
        }

        return array_filter([
            'title' => $product->name, 'status' => 'DRAFT', 'productOptions' => $options, 'variants' => $variants,
            'descriptionHtml' => filled($product->description) ? nl2br(e($product->description)) : null,
            'vendor' => $product->brand ?: null, 'productType' => $product->category?->name,
        ], fn ($x) => $x !== null);
    }

    // ── stock and prices ───────────────────────────────────────────────────

    /** Sends BillTrix stock of the store's warehouse to the Shopify location. */
    public function pushStock(ShopifyStore $store): array
    {
        $out = ['done' => 0, 'failed' => 0, 'errors' => []];
        if (! $store->location_id) {
            throw new RuntimeException(__('No Shopify location is set for this store. Check the connection.'));
        }
        $wh = $store->warehouse_id ?? Warehouse::where('is_default', true)->value('id');
        $links = $store->links()->whereNotNull('inventory_item_id')->with('product:id,track_stock')->get()->filter(fn ($l) => $l->product?->track_stock);
        $stock = StockBalance::where('warehouse_id', $wh)->whereIn('product_id', $links->pluck('product_id'))
            ->selectRaw('product_id, variant_id, SUM(quantity) q')->groupBy('product_id', 'variant_id')->get()
            ->mapWithKeys(fn ($r) => [$r->product_id.'-'.(int) $r->variant_id => (float) $r->q]);

        foreach ($links->chunk(250) as $chunk) {
            $quantities = $chunk->map(fn ($l) => ['inventoryItemId' => $this->gid('InventoryItem', $l->inventory_item_id), 'locationId' => $this->gid('Location', $store->location_id),
                'quantity' => (int) floor(max($stock[$l->product_id.'-'.(int) $l->variant_id] ?? 0, 0))])->values()->all();
            try {
                $data = $this->graphql($store, 'mutation S($input: InventorySetQuantitiesInput!) { inventorySetQuantities(input: $input) { userErrors { field message } } }',
                    ['input' => ['name' => 'available', 'reason' => 'correction', 'ignoreCompareQuantity' => true, 'quantities' => $quantities]]);
                if ($errors = $data['inventorySetQuantities']['userErrors'] ?? []) {
                    throw new RuntimeException(collect($errors)->pluck('message')->implode('; '));
                }
                $out['done'] += count($quantities);
            } catch (\Throwable $e) {
                $out['failed'] += count($quantities);
                $out['errors'][] = $e->getMessage();
            }
        }
        $this->log($store, 'push_stock', $out['done'], $out['failed'], $out['errors'], __(':n items updated', ['n' => $out['done']]));

        return $out;
    }

    public function pushPrices(ShopifyStore $store): array
    {
        $out = ['done' => 0, 'failed' => 0, 'errors' => []];
        $links = $store->links()->with(['product:id,sale_price', 'variant:id,sale_price,product_id'])->get()->groupBy('shopify_product_id');
        foreach ($links as $shopifyProductId => $group) {
            $variants = $group->filter(fn ($l) => $l->product)->map(fn ($l) => ['id' => $this->gid('ProductVariant', $l->shopify_variant_id),
                'price' => number_format((float) ($l->variant?->sale_price ?? $l->product->sale_price), 2, '.', '')])->values()->all();
            try {
                $data = $this->graphql($store, 'mutation V($productId: ID!, $variants: [ProductVariantsBulkInput!]!) { productVariantsBulkUpdate(productId: $productId, variants: $variants) { userErrors { field message } } }',
                    ['productId' => $this->gid('Product', $shopifyProductId), 'variants' => $variants]);
                if ($errors = $data['productVariantsBulkUpdate']['userErrors'] ?? []) {
                    throw new RuntimeException(collect($errors)->pluck('message')->implode('; '));
                }
                $out['done'] += count($variants);
            } catch (\Throwable $e) {
                $out['failed'] += count($variants);
                $out['errors'][] = $e->getMessage();
            }
        }
        $this->log($store, 'push_prices', $out['done'], $out['failed'], $out['errors'], __(':n prices updated', ['n' => $out['done']]));

        return $out;
    }

    // ── orders: Shopify → sale invoices ────────────────────────────────────

    /** @return array{imported:int, failed:int, skipped:int, errors:array} */
    public function importOrders(ShopifyStore $store): array
    {
        $since = $store->orders_since ?? now()->subDays(7);
        $orders = $this->getAll($store, '/orders.json', 'orders', ['status' => 'any', 'updated_at_min' => $since->toIso8601String(), 'order' => 'updated_at asc']);
        $out = ['imported' => 0, 'failed' => 0, 'skipped' => 0, 'errors' => []];
        $latest = $since;
        foreach ($orders as $o) {
            $latest = max($latest, CarbonImmutable::parse($o['updated_at'] ?? $o['created_at']));
            $result = $this->importOrder($store, $o);
            $out[$result['status'] === 'imported' ? 'imported' : ($result['status'] === 'failed' ? 'failed' : 'skipped')] += $result['new'] ? 1 : 0;
            if ($result['status'] === 'failed') {
                $out['errors'][] = ($o['name'] ?? $o['id']).': '.$result['message'];
            }
        }
        $store->update(['orders_since' => $latest, 'last_sync_at' => now()]);
        $this->log($store, 'import_orders', $out['imported'], $out['failed'], $out['errors'], __(':n orders billed', ['n' => $out['imported']]));

        return $out;
    }

    /** One order (also used for Retry). Never bills the same order twice. */
    public function importOrder(ShopifyStore $store, array $o): array
    {
        $row = ShopifyOrder::firstOrNew(['shopify_store_id' => $store->id, 'shopify_order_id' => (string) $o['id']]);
        $new = ! $row->exists || $row->status === 'failed';
        $row->fill(['name' => $o['name'] ?? '#'.$o['id'], 'ordered_at' => CarbonImmutable::parse($o['created_at']), 'total' => (float) ($o['total_price'] ?? 0), 'payload' => $o]);

        if ($row->invoice_id) {
            if (! empty($o['cancelled_at']) && $row->status === 'imported') {
                $row->fill(['message' => __('Cancelled on Shopify after it was billed — make a sale return for :n if the goods came back.', ['n' => $row->invoice?->number])])->save();
            }

            return ['status' => 'imported', 'new' => false, 'message' => null];
        }
        if (! empty($o['cancelled_at']) || ($o['test'] ?? false)) {
            $row->fill(['status' => 'skipped', 'message' => ! empty($o['cancelled_at']) ? __('Cancelled on Shopify.') : __('Test order.')])->save();

            return ['status' => 'skipped', 'new' => $new, 'message' => $row->message];
        }

        try {
            $invoice = Importing::during(fn () => Books::asDevice(fn () => DB::transaction(fn () => $this->bill($store, $o))));
            $row->fill(['status' => 'imported', 'invoice_id' => $invoice->id, 'message' => null])->save();

            return ['status' => 'imported', 'new' => $new, 'message' => null];
        } catch (\Throwable $e) {
            $message = $e instanceof ValidationException ? implode(' ', $e->validator->errors()->all()) : $e->getMessage();
            $row->fill(['status' => 'failed', 'message' => Str::limit($message, 480)])->save();

            return ['status' => 'failed', 'new' => $new, 'message' => $message];
        }
    }

    private function bill(ShopifyStore $store, array $o)
    {
        $resolver = new ProductResolver;
        $items = [];
        foreach ($o['line_items'] ?? [] as $line) {
            if (($line['quantity'] ?? 0) <= 0) {
                continue;
            }
            $link = filled($line['variant_id'] ?? null) ? ShopifyLink::where('shopify_store_id', $store->id)->where('shopify_variant_id', (string) $line['variant_id'])->first() : null;
            [$product, $variant] = $link ? [$link->product, $link->variant] : $this->match($resolver, $line);
            if (! $product) {
                throw new RuntimeException(__('":t" (SKU :s) is not linked to an item in BillTrix. Import products or give it the same SKU, then retry.', ['t' => $line['title'] ?? '?', 's' => $line['sku'] ?: '—']));
            }
            $items[] = ['product_id' => $product->id, 'variant_id' => $variant?->id, 'unit_id' => $product->unit_id, 'quantity' => (float) $line['quantity'], 'price' => (float) $line['price'], 'tax_rate' => 0];
        }
        if (! $items) {
            throw new RuntimeException(__('The order has no items.'));
        }
        $shipping = round(collect($o['shipping_lines'] ?? [])->sum(fn ($s) => (float) ($s['discounted_price'] ?? $s['price'] ?? 0)), 2);
        $tax = ! ($o['taxes_included'] ?? true) ? (float) ($o['total_tax'] ?? 0) : 0.0;
        $discount = round((float) ($o['total_discounts'] ?? 0), 2);
        $calc = round(collect($items)->sum(fn ($i) => $i['quantity'] * $i['price']) - $discount + $shipping + $tax, 2);
        $total = round((float) ($o['total_price'] ?? $calc), 2);

        $date = CarbonImmutable::parse($o['created_at'])->setTimezone(config('app.timezone'))->toDateString();
        if (Books::isClosed($date)) {
            $date = Books::firstOpenDate()->toDateString();
        }
        $paid = match ($o['financial_status'] ?? '') {
            'paid' => $total,
            'partially_paid', 'partially_refunded' => max($total - (float) ($o['total_outstanding'] ?? 0), 0),
            default => 0.0,
        };
        $address = $o['shipping_address'] ?? $o['billing_address'] ?? [];
        $name = trim(($address['name'] ?? '') ?: trim(($o['customer']['first_name'] ?? '').' '.($o['customer']['last_name'] ?? '')));

        return app(InvoiceService::class)->save('sale', [
            'date' => $date, 'party_id' => $this->party($store)->id,
            'warehouse_id' => $store->warehouse_id ?? Warehouse::where('is_default', true)->value('id'),
            'reference' => $o['name'] ?? null, 'customer_name' => mb_substr($name, 0, 100) ?: null,
            'customer_phone' => mb_substr((string) ($address['phone'] ?? $o['phone'] ?? ''), 0, 30) ?: null,
            'notes' => trim(__('Shopify :s order :n', ['s' => $store->name, 'n' => $o['name'] ?? '']).' '.(! $paid ? '('.str_replace('_', ' ', (string) ($o['financial_status'] ?? 'unpaid')).')' : '')),
            'items' => $items, 'discount' => $discount, 'other_charges' => round($shipping + $tax, 2), 'round_off' => round($total - $calc, 2),
            'payments' => [['account_id' => $store->account_id ?? Account::system('bank')->id, 'amount' => $paid]],
            'payment_mode' => $paid >= $total ? 'cash' : 'credit',
        ]);
    }

    // ── sync (scheduler) ───────────────────────────────────────────────────

    public function sync(ShopifyStore $store): void
    {
        try {
            if ($store->sync_orders) {
                $this->importOrders($store);
            }
            if ($store->sync_stock && $store->location_id) {
                $this->pushStock($store);
            }
            $store->update(['last_sync_at' => now(), 'last_error' => null]);
        } catch (\Throwable $e) {
            $store->update(['last_error' => Str::limit($e->getMessage(), 480)]);
            $this->log($store, 'sync', 0, 1, [$e->getMessage()], __('Sync failed'));
        }
    }

    private function log(ShopifyStore $store, string $action, int $done, int $failed, array $errors, string $summary): void
    {
        ShopifyLog::create(['shopify_store_id' => $store->id, 'action' => $action, 'status' => $failed ? ($done ? 'partial' : 'failed') : 'ok', 'done' => $done, 'failed' => $failed,
            'message' => Str::limit($summary.($errors ? "\n".implode("\n", array_slice($errors, 0, 50)) : ''), 5000), 'user_id' => auth()->id()]);
    }
}
