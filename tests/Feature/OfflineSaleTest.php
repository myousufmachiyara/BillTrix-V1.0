<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Invoice;
use App\Models\Party;
use App\Models\User;
use App\Services\StockDocumentService;
use App\Support\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class OfflineSaleTest extends TestCase
{
    use RefreshDatabase;

    public function test_catalog_and_queued_bills_are_saved_once_with_their_day(): void
    {
        $this->setUpBusiness('wholesale', ['customer_prices' => true]);
        $p = $this->product(['sku' => 'OIL', 'sale_price' => 500]);
        app(StockDocumentService::class)->adjust(['warehouse_id' => $this->warehouse->id, 'date' => now()->subDays(9)->toDateString(), 'type' => 'opening', 'items' => [['product_id' => $p->id, 'quantity' => 50, 'unit_cost' => 400]]]);
        $c = $this->party('customer', ['name' => 'Madina Store', 'phone' => '0300']);

        $this->get('/sales/create')->assertOk()->assertSee('bt-sale-queue-', false);
        $cat = $this->getJson('/offline/sales/catalog?warehouse_id='.$this->warehouse->id)->assertOk()->json();
        $this->assertSame('OIL', collect($cat['products'])->firstWhere('product_id', $p->id)['sku']);
        $this->assertEquals(50, collect($cat['products'])->firstWhere('product_id', $p->id)['stock']);
        $this->assertTrue(collect($cat['customers'])->contains('text', 'Madina Store · 0300'));

        $uuid = (string) Str::uuid();
        $body = ['client_uuid' => $uuid, 'sold_at' => now()->subDays(2)->toDateString(), 'party_id' => $c->id, 'warehouse_id' => $this->warehouse->id,
            'payment_mode' => 'credit', 'paid_amount' => 300, 'payment_account_id' => Account::system('cash')->id,
            'items' => [['product_id' => $p->id, 'unit_id' => $p->unit_id, 'quantity' => 4, 'price' => 500]]];
        $first = $this->postJson('/offline/sales', $body)->assertOk()->json();
        $again = $this->postJson('/offline/sales', $body)->assertOk()->json();
        $this->assertSame($first['id'], $again['id']);
        $this->assertTrue($again['duplicate']);
        $inv = Invoice::find($first['id']);
        $this->assertSame(now()->subDays(2)->toDateString(), $inv->date->toDateString());
        $this->assertEquals(2000 - 300, $c->balance());
        $this->assertSame(1, Invoice::where('type', 'sale')->count());

        // Too old or in the future: refused.
        $this->postJson('/offline/sales', ['client_uuid' => (string) Str::uuid(), 'sold_at' => now()->subDays(10)->toDateString()] + $body)->assertStatus(422);
        $this->postJson('/offline/sales', ['client_uuid' => (string) Str::uuid(), 'sold_at' => now()->addDay()->toDateString()] + $body)->assertStatus(422);
    }

    public function test_staff_limits_still_apply_but_the_back_date_window_does_not(): void
    {
        $this->setUpBusiness('retail', ['pos_shifts' => false, 'backdate_days' => 0]);
        $p = $this->product(['track_stock' => false, 'sale_price' => 100]);
        $cashier = User::create(['name' => 'C', 'email' => 'c@t.pk', 'password' => 'secret123', 'branch_id' => $this->owner->branch_id]);
        $cashier->assignRole('Cashier');
        $walkIn = Party::where('is_walk_in', true)->value('id');
        $body = fn (array $over = []) => $over + ['client_uuid' => (string) Str::uuid(), 'sold_at' => now()->subDays(3)->toDateString(), 'party_id' => $walkIn, 'warehouse_id' => $this->warehouse->id,
            'payment_mode' => 'cash', 'paid_amount' => 100, 'items' => [['product_id' => $p->id, 'unit_id' => $p->unit_id, 'quantity' => 1, 'price' => 100]]];

        $id = $this->actingAs($cashier)->postJson('/offline/sales', $body())->assertOk()->json('id');
        $this->assertSame(now()->subDays(3)->toDateString(), Invoice::find($id)->date->toDateString());
        $this->actingAs($cashier)->postJson('/offline/sales', $body(['items' => [['product_id' => $p->id, 'unit_id' => $p->unit_id, 'quantity' => 1, 'price' => 80]]]))->assertStatus(422);

        // That day got closed meanwhile: the bill moves to the first open day.
        $b = Tenant::business();
        $b->update(['settings' => array_merge($b->settings, ['closed_through' => now()->subDays(2)->toDateString()])]);
        Tenant::set($b->fresh());
        $id = $this->actingAs($cashier)->postJson('/offline/sales', $body())->assertOk()->json('id');
        $this->assertSame(now()->subDay()->toDateString(), Invoice::find($id)->date->toDateString());

        $store = User::create(['name' => 'S', 'email' => 's@t.pk', 'password' => 'secret123', 'branch_id' => $this->owner->branch_id]);
        $store->assignRole('Storekeeper');
        $this->actingAs($store)->getJson('/offline/sales/catalog')->assertForbidden();
        $this->actingAs($store)->postJson('/offline/sales', $body())->assertForbidden();
    }
}
