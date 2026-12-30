<?php

namespace Tests\Feature;

use App\Models\Invoice;
use App\Models\JournalLine;
use App\Models\Party;
use App\Models\Product;
use App\Models\User;
use App\Services\BusinessProvisioner;
use App\Services\InvoiceService;
use App\Support\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class RestoreTest extends TestCase
{
    use RefreshDatabase;

    private function sell(Party $customer, Product $p, float $price): Invoice
    {
        return app(InvoiceService::class)->save('sale', ['date' => now()->toDateString(), 'party_id' => $customer->id, 'warehouse_id' => \App\Models\Warehouse::value('id'),
            'items' => [['product_id' => $p->id, 'unit_id' => $p->unit_id, 'quantity' => 1, 'price' => $price]], 'paid_amount' => 0, 'payment_mode' => 'credit']);
    }

    /** Snapshot of what restore must bring back, counted straight from the tables. */
    private function snapshot(int $businessId): array
    {
        $count = fn ($t) => DB::table($t)->where('business_id', $businessId)->count();

        return [
            'products' => $count('products'), 'parties' => DB::table('parties')->where('business_id', $businessId)->orderBy('id')->pluck('name')->all(),
            'invoices' => DB::table('invoices')->where('business_id', $businessId)->orderBy('id')->pluck('number')->all(),
            'lines' => $count('journal_lines'), 'debits' => round((float) DB::table('journal_lines')->where('business_id', $businessId)->sum('debit'), 2),
            'cheques' => $count('cheques'), 'items' => DB::table('invoice_items')->whereIn('invoice_id', DB::table('invoices')->where('business_id', $businessId)->pluck('id'))->count(),
            'stock' => round((float) DB::table('stock_balances')->where('business_id', $businessId)->sum('quantity'), 4),
        ];
    }

    private function download(): string
    {
        $response = $this->get('/settings/backup/download')->assertOk();
        $copy = tempnam(sys_get_temp_dir(), 'bt-test-').'.zip';
        copy($response->baseResponse->getFile()->getPathname(), $copy);

        return $copy;
    }

    public function test_download_change_restore_and_other_businesses_untouched(): void
    {
        Storage::fake('local');
        // Another business on the same server.
        $other = app(BusinessProvisioner::class)->create(['name' => 'Other Shop', 'category' => 'retail'], ['name' => 'B', 'email' => 'b@t.pk', 'password' => 'secret123']);
        Tenant::run($other->business, function () {
            $p = $this->product(['track_stock' => false]);
            $this->sell($this->party('customer', ['name' => 'Other Customer']), $p, 500);
        });

        $this->setUpBusiness('wholesale');
        $p = $this->product(['name' => 'Rice 5kg', 'track_stock' => false]);
        $customer = $this->party('customer', ['name' => 'Usman Traders']);
        $this->sell($customer, $p, 1200);
        app(\App\Services\ChequeService::class)->save(['direction' => 'received', 'party_id' => $customer->id, 'bank_name' => 'HBL', 'cheque_no' => '77', 'cheque_date' => now()->toDateString(), 'amount' => 1200]);

        $before = $this->snapshot($this->owner->business_id);
        $otherBefore = $this->snapshot($other->business_id);
        $zip = $this->download();

        // Things change after the backup.
        $customer->update(['name' => 'Renamed']);
        $this->sell($customer, $this->product(['name' => 'New item', 'track_stock' => false]), 999);
        Party::where('name', 'Walk-in Customer')->update(['phone' => '0300']);
        $this->assertNotEquals($before, $this->snapshot($this->owner->business_id));

        // Upload → summary → confirm.
        $this->post('/settings/backup/restore', ['backup' => new UploadedFile($zip, 'backup.zip', 'application/zip', null, true)])->assertRedirect();
        $confirmUrl = $this->post('/settings/backup/restore', ['backup' => new UploadedFile($zip, 'backup.zip', 'application/zip', null, true)])->headers->get('Location');
        $page = $this->get($confirmUrl)->assertOk()->assertSee('Test Traders')->assertSee('Restore this backup');
        $this->assertEquals(1, $page->viewData('summary')['counts']['Invoices']);

        $this->post($confirmUrl, ['business_name' => 'Wrong', 'password' => 'secret123'])->assertSessionHasErrors('business_name');
        $this->post($confirmUrl, ['business_name' => 'test traders', 'password' => 'nope'])->assertSessionHasErrors('password');
        $this->post($confirmUrl, ['business_name' => 'Test Traders', 'password' => 'secret123'])->assertRedirect(route('settings.backup'))->assertSessionHas('success');

        \App\Models\Account::flushSystemCache();
        $this->assertEquals($before, $this->snapshot($this->owner->business_id), 'data matches the backup');
        $this->assertEquals($otherBefore, $this->snapshot($other->business_id), 'the other business is untouched');
        $this->assertSame('Usman Traders', Party::find($customer->id)->name);
        $this->assertEquals(1200, Party::find($customer->id)->balance());
        $this->assertTrue($this->owner->fresh()->is_active && $this->owner->fresh()->branch_id !== null, 'users keep working');
        $this->get('/')->assertOk();
        $this->get('/sales')->assertOk();

        // A copy from before the restore was kept and can be downloaded; the restore is in the audit trail.
        $point = $this->get('/settings/backup')->assertOk()->viewData('points')->sole();
        $this->get(route('settings.backup.point', $point['name']))->assertOk();
        $this->assertSame(1, \App\Models\AuditLog::where('event', 'restored')->count());
    }

    public function test_new_modules_round_trip_and_shopify_keys_stay_out_of_the_file(): void
    {
        Storage::fake('local');
        $this->setUpBusiness('wholesale', ['promotions' => true, 'production' => true, 'shopify' => true, 'allow_negative_stock' => true]);
        $cash = \App\Models\Account::system('cash');
        $raw = $this->product(['name' => 'Fabric']);
        $made = $this->product(['name' => 'Suit', 'sale_price' => 2000]);
        $bill = app(InvoiceService::class)->save('purchase', ['date' => now()->toDateString(), 'party_id' => $this->party('supplier')->id, 'warehouse_id' => $this->warehouse->id,
            'items' => [['product_id' => $raw->id, 'unit_id' => $raw->unit_id, 'quantity' => 20, 'price' => 100]]]);
        app(\App\Services\LandedCostService::class)->create(['date' => now()->toDateString(), 'method' => 'value', 'invoice_ids' => [$bill->id], 'charges' => [['description' => 'Cargo', 'amount' => 200, 'account_id' => $cash->id]]]);
        $recipe = \App\Models\Recipe::create(['name' => 'Suit', 'product_id' => $made->id, 'output_quantity' => 1]);
        $recipe->items()->create(['product_id' => $raw->id, 'quantity' => 2]);
        app(\App\Services\ProductionService::class)->save(['date' => now()->toDateString(), 'warehouse_id' => $this->warehouse->id, 'recipe_id' => $recipe->id, 'product_id' => $made->id, 'quantity' => 5, 'labour_cost' => 500,
            'items' => [['product_id' => $raw->id, 'quantity' => 10]]]);
        $promo = \App\Models\Promotion::create(['name' => '10%', 'type' => 'percent', 'value' => 10, 'applies_to' => 'all']);
        $gift = app(\App\Services\CouponService::class)->issueGift(['value' => 1000, 'account_id' => $cash->id]);
        app(InvoiceService::class)->save('sale', ['date' => now()->toDateString(), 'party_id' => Party::where('is_walk_in', true)->value('id'), 'warehouse_id' => $this->warehouse->id, 'apply_offers' => true,
            'items' => [['product_id' => $made->id, 'unit_id' => $made->unit_id, 'quantity' => 1, 'price' => 2000]], 'payments' => [['gift_code' => $gift->code, 'amount' => 1000], ['account_id' => $cash->id, 'amount' => 800]]]);
        $store = \App\Models\ShopifyStore::create(['name' => 'Web', 'shop_domain' => 'web.myshopify.com', 'status' => 'connected', 'warehouse_id' => $this->warehouse->id]);
        $store->setToken('shpat_secret_123');
        $store->links()->create(['product_id' => $made->id, 'shopify_product_id' => '1', 'shopify_variant_id' => '2', 'inventory_item_id' => '3']);

        $count = fn () => collect(['landed_costs', 'landed_cost_items', 'recipes', 'recipe_items', 'productions', 'production_items', 'promotions', 'promotion_uses', 'coupons', 'coupon_uses', 'shopify_stores', 'shopify_links'])
            ->mapWithKeys(fn ($t) => [$t => DB::table($t)->count()])->all();
        $before = $count() + ['stock' => $this->snapshot($this->owner->business_id)['stock'], 'gift' => $gift->fresh()->balance()];
        $this->assertTrue(collect($before)->except(['gift'])->every(fn ($n) => $n > 0), json_encode($before));

        $zip = $this->download();
        $za = new \ZipArchive;
        $za->open($zip);
        $all = '';
        for ($i = 0; $i < $za->numFiles; $i++) {
            $all .= $za->getFromIndex($i);
        }
        $this->assertStringNotContainsString($store->fresh()->getRawOriginal('encrypted_token'), $all, 'the encrypted key is not in the file');
        $this->assertStringNotContainsString('shpat_secret_123', $all);
        $this->assertSame('••••••', \App\Models\AuditLog::where('auditable_type', 'shopify_store')->get()->last(fn ($l) => isset($l->new_values['encrypted_token']))->new_values['encrypted_token']);
        $this->assertStringContainsString('web.myshopify.com', $all);

        // Change things, then restore.
        $promo->delete();
        DB::table('landed_cost_charges')->delete();
        $store->setToken('shpat_new_live');
        $confirmUrl = $this->post('/settings/backup/restore', ['backup' => new UploadedFile($zip, 'backup.zip', 'application/zip', null, true)])->headers->get('Location');
        $this->post($confirmUrl, ['business_name' => 'Test Traders', 'password' => 'secret123'])->assertSessionHas('success');

        \App\Models\Account::flushSystemCache();
        $this->assertEquals($before, $count() + ['stock' => $this->snapshot($this->owner->business_id)['stock'], 'gift' => $gift->fresh()->balance()]);
        $this->assertSame('shpat_new_live', \App\Models\ShopifyStore::first()->token(), 'the live Shopify key is kept');
        $this->assertSame(1, DB::table('landed_cost_charges')->count());
    }

    public function test_wrong_business_version_or_user_is_refused(): void
    {
        Storage::fake('local');
        $other = app(BusinessProvisioner::class)->create(['name' => 'Other Shop', 'category' => 'retail'], ['name' => 'B', 'email' => 'b@t.pk', 'password' => 'secret123']);
        $this->actingAs($other);
        Tenant::set($other->business);
        $otherZip = $this->download();
        auth()->logout();
        Tenant::forget();

        $this->setUpBusiness('wholesale');
        $upload = fn ($file) => $this->post('/settings/backup/restore', ['backup' => new UploadedFile($file, 'b.zip', 'application/zip', null, true)]);
        $upload($otherZip)->assertSessionHasErrors('backup');

        // Same business, made by a different version.
        $mine = $this->download();
        $z = new \ZipArchive;
        $z->open($mine);
        $z->addFromString('manifest.json', json_encode(['app' => 'BillTrix', 'business_id' => $this->owner->business_id, 'schema' => '2099_01_01_000000_future']));
        $z->close();
        $upload($mine)->assertSessionHasErrors('backup');

        // Not a backup at all.
        $junk = tempnam(sys_get_temp_dir(), 'bt').'.zip';
        $z = new \ZipArchive;
        $z->open($junk, \ZipArchive::CREATE);
        $z->addFromString('hello.txt', 'hi');
        $z->close();
        $upload($junk)->assertSessionHasErrors('backup');

        // Only the owner may restore.
        $ownZip = $this->download();
        $manager = User::create(['name' => 'M', 'email' => 'm@t.pk', 'password' => 'secret123', 'branch_id' => $this->owner->branch_id]);
        $manager->assignRole('Manager');
        $this->actingAs($manager);
        $upload($ownZip)->assertForbidden();
    }
}
