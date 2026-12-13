<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Invoice;
use App\Models\PriceLevel;
use App\Models\ProductPrice;
use App\Models\ProductUnit;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PriceChangeTest extends TestCase
{
    use RefreshDatabase;

    private User $cashier;

    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpBusiness('retail', ['pos' => true, 'pos_shifts' => false, 'customer_prices' => true, 'quotations' => true, 'sales_orders' => true]);
        foreach (['Cashier', 'Manager'] as $role) {
            $u = User::create(['name' => $role, 'email' => strtolower($role).'@t.pk', 'password' => 'secret123', 'branch_id' => $this->owner->branch_id]);
            $u->assignRole($role);
            $this->{strtolower($role)} = $u;
        }
    }

    private function sale(array $line, array $extra = [], ?int $partyId = null)
    {
        $p = $line['product'];
        unset($line['product']);

        return $this->post('/sales', $extra + ['date' => now()->toDateString(), 'party_id' => $partyId ?? \App\Models\Party::where('is_walk_in', true)->value('id'),
            'warehouse_id' => $this->warehouse->id, 'payment_mode' => 'cash', 'paid_amount' => 99999,
            'items' => [$line + ['product_id' => $p->id, 'unit_id' => $p->unit_id, 'quantity' => 1]]]);
    }

    public function test_cashier_sells_at_the_set_price_only(): void
    {
        $p = $this->product(['track_stock' => false, 'sale_price' => 250]);
        $this->actingAs($this->cashier);

        $this->get('/sales/create')->assertOk()->assertSee('lockPrice: true', false);
        $this->sale(['product' => $p, 'price' => 250])->assertSessionHasNoErrors();
        $this->sale(['product' => $p, 'price' => 200])->assertSessionHasErrors('items.0.price');
        $this->sale(['product' => $p, 'price' => 250, 'discount_percent' => 10])->assertSessionHasErrors('items.0.price');
        $this->sale(['product' => $p, 'price' => 250], ['discount' => 20])->assertSessionHasErrors('discount');
        $this->sale(['product' => $p, 'price' => 250], ['round_off' => -15])->assertSessionHasErrors('round_off');
        $this->sale(['product' => $p, 'price' => 250], ['round_off' => 5])->assertSessionHasNoErrors();
        $this->assertSame(2, Invoice::count());

        // POS, online and an offline bill syncing later: the same rule on the server.
        $walkIn = \App\Models\Party::where('is_walk_in', true)->value('id');
        $bill = fn ($price, $disc = 0) => $this->postJson('/pos', ['party_id' => $walkIn, 'warehouse_id' => $this->warehouse->id, 'client_uuid' => (string) \Illuminate\Support\Str::uuid(),
            'sold_at' => now()->toDateString(), 'items' => [['product_id' => $p->id, 'unit_id' => $p->unit_id, 'quantity' => 2, 'price' => $price, 'discount_percent' => $disc]],
            'payments' => [['account_id' => \App\Models\Account::system('cash')->id, 'amount' => 1000]]]);
        $bill(250)->assertOk();
        $bill(1)->assertUnprocessable()->assertJsonValidationErrors('items.0.price');
        $bill(250, 50)->assertUnprocessable();
        $this->get('/pos')->assertOk()->assertSee('lockPrice: true', false);

        // Quotations too.
        $this->post('/quotations', ['date' => now()->toDateString(), 'party_id' => $this->party('customer')->id, 'warehouse_id' => $this->warehouse->id,
            'items' => [['product_id' => $p->id, 'unit_id' => $p->unit_id, 'quantity' => 1, 'price' => 99]]])->assertSessionHasErrors('items.0.price');
    }

    public function test_list_price_follows_customer_price_level_and_pack_price(): void
    {
        $p = $this->product(['track_stock' => false, 'sale_price' => 100]);
        $wholesale = PriceLevel::where('name', 'Wholesale')->firstOrFail();
        ProductPrice::create(['product_id' => $p->id, 'price_level_id' => $wholesale->id, 'price' => 90]);
        $dozen = Unit::where('short_name', 'dzn')->firstOrFail();
        ProductUnit::create(['product_id' => $p->id, 'unit_id' => $dozen->id, 'factor' => 12, 'sale_price' => 1100]);
        $trader = $this->party('customer', ['price_level_id' => $wholesale->id]);
        $special = $this->party('customer');
        \App\Models\PartyPrice::create(['party_id' => $special->id, 'product_id' => $p->id, 'price' => 85]);

        $this->actingAs($this->cashier);
        $this->sale(['product' => $p, 'price' => 90], [], $trader->id)->assertSessionHasNoErrors();               // price level
        $this->sale(['product' => $p, 'price' => 100], [], $trader->id)->assertSessionHasErrors('items.0.price');
        $this->sale(['product' => $p, 'price' => 85], [], $special->id)->assertSessionHasNoErrors();              // customer's own price
        $this->sale(['product' => $p, 'price' => 1100, 'unit_id' => $dozen->id])->assertSessionHasNoErrors();      // fixed pack price
        $this->sale(['product' => $p, 'price' => 1020, 'unit_id' => $dozen->id], [], $special->id)->assertSessionHasNoErrors(); // 85 × 12
    }

    public function test_manager_may_change_and_it_is_audited(): void
    {
        $p = $this->product(['track_stock' => false, 'sale_price' => 250]);
        $this->actingAs($this->manager);
        $this->get('/sales/create')->assertOk()->assertSee('lockPrice: false', false);
        $this->sale(['product' => $p, 'price' => 230, 'discount_percent' => 5])->assertSessionHasNoErrors();

        $log = AuditLog::where('event', 'price_override')->sole();
        $this->assertSame([['line' => 1, 'name' => $p->name, 'list_price' => 250, 'charged' => 230, 'discount_percent' => 5]], $log->new_values['lines']);
        $this->sale(['product' => $p, 'price' => 250])->assertSessionHasNoErrors();
        $this->assertSame(1, AuditLog::where('event', 'price_override')->count(), 'list-price sales are not logged as overrides');
    }

    public function test_agreed_order_price_carries_to_the_invoice(): void
    {
        $p = $this->product(['track_stock' => false, 'sale_price' => 250]);
        $customer = $this->party('customer');
        $this->actingAs($this->manager);
        $order = app(\App\Services\OrderService::class)->save('sale_order', ['date' => now()->toDateString(), 'party_id' => $customer->id, 'warehouse_id' => $this->warehouse->id,
            'items' => [['product_id' => $p->id, 'unit_id' => $p->unit_id, 'quantity' => 3, 'price' => 210]]]);

        $this->cashier->givePermissionTo('sales_orders.view');
        $this->actingAs($this->cashier);
        $this->sale(['product' => $p, 'price' => 210, 'order_item_id' => $order->items->first()->id], ['payment_mode' => 'credit', 'paid_amount' => 0], $customer->id)
            ->assertSessionHasNoErrors();
    }
}
