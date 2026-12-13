<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Invoice;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\InvoiceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BranchRestrictionTest extends TestCase
{
    use RefreshDatabase;

    private Branch $city;

    private Warehouse $cityStore;

    private User $cashier;

    private Invoice $mainSale;

    private Invoice $citySale;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpBusiness('wholesale', ['pos' => true, 'pos_shifts' => false]);
        $this->city = Branch::create(['name' => 'City Branch', 'code' => 'CITY']);
        $this->cityStore = Warehouse::create(['branch_id' => $this->city->id, 'name' => 'City Store']);
        $this->cashier = User::create(['name' => 'City Cashier', 'email' => 'cc@t.pk', 'password' => 'secret123', 'branch_id' => $this->city->id, 'restrict_to_branch' => true]);
        $this->cashier->assignRole('Cashier');

        $p = $this->product(['name' => 'Soap', 'track_stock' => true]);
        foreach ([$this->warehouse, $this->cityStore] as $wh) {
            app(\App\Services\StockDocumentService::class);
            $this->post('/stock-adjustments', ['type' => 'opening', 'warehouse_id' => $wh->id, 'date' => now()->toDateString(), 'items' => [['product_id' => $p->id, 'quantity' => $wh->is($this->warehouse) ? 40 : 7, 'unit_cost' => 50]]]);
        }
        $sell = fn ($wh, $qty) => app(InvoiceService::class)->save('sale', ['date' => now()->toDateString(), 'party_id' => \App\Models\Party::where('is_walk_in', true)->value('id'),
            'warehouse_id' => $wh->id, 'items' => [['product_id' => $p->id, 'unit_id' => $p->unit_id, 'quantity' => $qty, 'price' => 100]], 'paid_amount' => $qty * 100]);
        $this->mainSale = $sell($this->warehouse, 3);
        $this->citySale = $sell($this->cityStore, 2);
    }

    public function test_restricted_cashier_sees_only_their_branch(): void
    {
        $this->actingAs($this->cashier);

        $list = $this->get('/sales')->assertOk();
        $list->assertSee($this->citySale->number)->assertDontSee($this->mainSale->number);
        $this->get("/sales/{$this->mainSale->id}")->assertNotFound();
        $this->get("/sales/{$this->citySale->id}")->assertOk();

        // Their stock and their warehouses only.
        $this->assertSame(['City Store'], Warehouse::pluck('name')->all());
        $this->assertEquals(5, \App\Models\StockBalance::sum('quantity'));
        $this->get('/sales/create')->assertOk()->assertSee('City Store')->assertDontSee('Main Store');
        $this->get('/pos')->assertOk()->assertSee('City');

        // Mobile app: same rule.
        $token = $this->cashier->createToken('phone')->plainTextToken;
        $numbers = collect($this->withToken($token)->getJson('/api/v1/invoices')->assertOk()->json('data'))->pluck('number')->all();
        $this->assertSame([$this->citySale->number], $numbers);
    }

    public function test_restricted_cashier_cannot_work_in_another_branch(): void
    {
        $this->actingAs($this->cashier);
        $p = \App\Models\Product::firstOrFail();
        $walkIn = \App\Models\Party::where('is_walk_in', true)->value('id');

        // Another branch's warehouse is invisible to them.
        $this->post('/sales', ['date' => now()->toDateString(), 'party_id' => $walkIn, 'warehouse_id' => $this->warehouse->id, 'payment_mode' => 'cash', 'paid_amount' => 100,
            'items' => [['product_id' => $p->id, 'unit_id' => $p->unit_id, 'quantity' => 1, 'price' => 100]]])->assertNotFound();
        $this->postJson('/pos', ['party_id' => $walkIn, 'warehouse_id' => $this->warehouse->id, 'items' => [['product_id' => $p->id, 'unit_id' => $p->unit_id, 'quantity' => 1, 'price' => 100]],
            'payments' => [['account_id' => \App\Models\Account::system('cash')->id, 'amount' => 100]]])->assertNotFound();

        // A voucher or cheque forced onto another branch is refused.
        $this->cashier->givePermissionTo('vouchers.create');
        $this->post('/vouchers/receipt', ['date' => now()->toDateString(), 'branch_id' => $this->owner->branch_id, 'cash_account_id' => \App\Models\Account::system('cash')->id,
            'counter_account_id' => \App\Models\Account::system('other_income')->id, 'amount' => 50])->assertForbidden();
        $this->post('/cheques', ['direction' => 'received', 'party_id' => $this->party('customer')->id, 'branch_id' => $this->owner->branch_id, 'bank_name' => 'HBL',
            'cheque_no' => '1', 'cheque_date' => now()->toDateString(), 'amount' => 10])->assertForbidden();

        // In their own branch everything works.
        $this->post('/sales', ['date' => now()->toDateString(), 'party_id' => $walkIn, 'warehouse_id' => $this->cityStore->id, 'payment_mode' => 'cash', 'paid_amount' => 100,
            'items' => [['product_id' => $p->id, 'unit_id' => $p->unit_id, 'quantity' => 1, 'price' => 100]]])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame($this->city->id, Invoice::latest('id')->first()->branch_id);
    }

    public function test_credit_limit_counts_the_whole_balance_for_a_restricted_user(): void
    {
        $this->owner->business->update(['settings' => ['credit_limits' => true, 'pos' => true]]);
        \App\Support\Tenant::set($this->owner->business->fresh());
        $customer = $this->party('customer', ['credit_limit' => 1000]);
        $p = $this->product(['track_stock' => false, 'sale_price' => 900]);
        app(InvoiceService::class)->save('sale', ['date' => now()->toDateString(), 'party_id' => $customer->id, 'warehouse_id' => $this->warehouse->id,
            'items' => [['product_id' => $p->id, 'unit_id' => $p->unit_id, 'quantity' => 1, 'price' => 900]], 'paid_amount' => 0, 'payment_mode' => 'credit']);

        $this->actingAs($this->cashier);
        $this->post('/sales', ['date' => now()->toDateString(), 'party_id' => $customer->id, 'warehouse_id' => $this->cityStore->id, 'payment_mode' => 'credit', 'paid_amount' => 0,
            'items' => [['product_id' => $p->id, 'unit_id' => $p->unit_id, 'quantity' => 1, 'price' => 900]]])->assertSessionHasErrors('party_id');
    }

    public function test_owner_sees_all_branches_and_can_filter_to_one(): void
    {
        $this->get('/sales')->assertSee($this->mainSale->number)->assertSee($this->citySale->number);
        $this->get('/sales?view_branch='.$this->city->id)->assertSee($this->citySale->number)->assertDontSee($this->mainSale->number)->assertSee('All branches');
        $this->get('/reports/stock?view_branch='.$this->city->id)->assertOk()->assertViewHas('rows', fn ($rows) => (float) $rows->sum('qty') === 5.0);
        $this->get('/reports/stock')->assertViewHas('rows', fn ($rows) => (float) $rows->sum('qty') === 42.0);

        // The filter never applies to saves or lookups.
        $this->getJson('/products/lookup?q=Soap&warehouse_id='.$this->warehouse->id.'&view_branch='.$this->city->id)->assertJsonPath('results.0.stock', 37);

        // Branch-wise summary on the dashboard.
        $rows = $this->get('/')->assertOk()->assertSee('Branch-wise')->viewData('branches')->keyBy('name');
        $this->assertEquals([300.0, 200.0], [$rows['Main Branch']->today, $rows['City Branch']->today]);
        $this->assertNull($this->get('/?view_branch='.$this->city->id)->viewData('branches'));

        // Switching restriction off gives the cashier everything again.
        $this->cashier->update(['restrict_to_branch' => false]);
        $this->actingAs($this->cashier->fresh());
        $this->get('/sales')->assertSee($this->mainSale->number);
    }

    public function test_user_form_sets_the_switch(): void
    {
        $this->get('/settings/users/create')->assertOk()->assertSee('Restrict to own branch');
        $this->post('/settings/users', ['name' => 'Store', 'email' => 's@t.pk', 'branch_id' => $this->city->id, 'role' => 'Storekeeper', 'is_active' => 1,
            'restrict_to_branch' => 1, 'password' => 'secret123', 'password_confirmation' => 'secret123'])->assertRedirect();
        $this->assertTrue(User::where('email', 's@t.pk')->sole()->restrict_to_branch);
        $this->put("/settings/users/{$this->owner->id}", ['name' => 'Owner', 'email' => $this->owner->email, 'branch_id' => $this->owner->branch_id, 'role' => 'Owner',
            'is_active' => 1, 'restrict_to_branch' => 1])->assertRedirect();
        $this->assertFalse($this->owner->fresh()->restrict_to_branch, 'the owner always sees every branch');
    }
}
