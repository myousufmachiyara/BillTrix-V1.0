<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Cheque;
use App\Models\JournalLine;
use App\Services\InvoiceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PdcTest extends TestCase
{
    use RefreshDatabase;

    private Account $bank;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpBusiness('wholesale');
        $this->bank = Account::system('bank');
    }

    private function bankBook(): float
    {
        return round((float) JournalLine::where('account_id', $this->bank->id)->sum('debit') - (float) JournalLine::where('account_id', $this->bank->id)->sum('credit'), 2);
    }

    private function creditSale($customer, float $amount)
    {
        $p = $this->product(['track_stock' => false]);

        return app(InvoiceService::class)->save('sale', ['date' => now()->toDateString(), 'party_id' => $customer->id, 'warehouse_id' => $this->warehouse->id,
            'items' => [['product_id' => $p->id, 'unit_id' => $p->unit_id, 'quantity' => 1, 'price' => $amount]], 'paid_amount' => 0, 'payment_mode' => 'credit']);
    }

    private function receive($customer, array $over = []): Cheque
    {
        $this->post('/cheques', $over + ['direction' => 'received', 'party_id' => $customer->id, 'bank_name' => 'Meezan Bank', 'cheque_no' => '100200',
            'cheque_date' => now()->addDays(5)->toDateString(), 'amount' => 25000])->assertRedirect();

        return Cheque::latest('id')->firstOrFail();
    }

    public function test_received_cheque_posts_only_when_it_clears(): void
    {
        $customer = $this->party('customer');
        $sale = $this->creditSale($customer, 25000);
        $cheque = $this->receive($customer, ['allocations' => [['invoice_id' => $sale->id, 'amount' => 25000]]]);

        $this->assertSame('pending', $cheque->status);
        $this->assertEquals(25000, $customer->balance());
        $this->assertEquals(0, $this->bankBook());

        $this->post("/cheques/{$cheque->id}/deposit", ['date' => now()->toDateString(), 'bank_account_id' => $this->bank->id])->assertRedirect();
        $this->assertSame('deposited', $cheque->fresh()->status);
        $this->assertEquals(25000, $customer->balance(), 'depositing does not post');

        $this->post("/cheques/{$cheque->id}/clear", ['date' => now()->toDateString(), 'remarks' => 'Credited'])->assertRedirect()->assertSessionHasNoErrors();
        $cheque->refresh();
        $this->assertSame('cleared', $cheque->status);
        $this->assertEquals(0, $customer->balance());
        $this->assertEquals(25000, $this->bankBook(), 'customer ledger and bank book move by the same amount');
        $this->assertSame('paid', $sale->fresh()->status);
        $this->assertSame('receipt', $cheque->voucher->type);
        $this->assertFalse($cheque->voucher->isVoucher(), 'the voucher is owned by the cheque');

        // A cleared cheque can't be edited, and its voucher can't be deleted on its own.
        $this->put("/cheques/{$cheque->id}", ['direction' => 'received', 'party_id' => $customer->id, 'bank_name' => 'X', 'cheque_no' => '1', 'cheque_date' => now()->toDateString(), 'amount' => 1])
            ->assertSessionHasErrors('cheque');
        $this->delete("/vouchers/receipt/{$cheque->voucher_id}")->assertSessionHas('error');

        $this->assertEquals(['pending', 'deposited', 'cleared'], $cheque->events()->pluck('status')->all());
    }

    public function test_bouncing_a_cleared_cheque_reverses_it(): void
    {
        $customer = $this->party('customer');
        $sale = $this->creditSale($customer, 25000);
        $cheque = $this->receive($customer, ['bank_account_id' => $this->bank->id, 'allocations' => [['invoice_id' => $sale->id, 'amount' => 25000]]]);
        $this->post("/cheques/{$cheque->id}/clear", ['date' => now()->toDateString()]);
        $this->assertEquals(0, $customer->balance());

        $this->post("/cheques/{$cheque->id}/bounce", ['date' => now()->toDateString(), 'remarks' => 'Insufficient funds', 'bounce_charge' => 500])->assertSessionHasNoErrors();
        $cheque->refresh();
        $this->assertSame('bounced', $cheque->status);
        $this->assertEquals(25500, $customer->balance(), 'balance returns, plus the bounce charge');
        $this->assertEquals(0, $this->bankBook());
        $this->assertSame('unpaid', $sale->fresh()->status);
        $this->assertNotNull($cheque->reversal_id);

        // Nothing more can happen to a bounced cheque except returning it; it can't be deleted.
        $this->post("/cheques/{$cheque->id}/clear", ['date' => now()->toDateString()])->assertSessionHasErrors('cheque');
        $this->delete("/cheques/{$cheque->id}")->assertSessionHasErrors('cheque');
    }

    public function test_issued_cheque_pays_the_supplier_from_the_bank(): void
    {
        $supplier = $this->party('supplier');
        $this->post('/cheques', ['direction' => 'issued', 'party_id' => $supplier->id, 'bank_name' => 'HBL', 'cheque_no' => '555', 'bank_account_id' => $this->bank->id,
            'cheque_date' => now()->addDays(3)->toDateString(), 'amount' => 10000])->assertRedirect();
        $cheque = Cheque::sole();
        $this->assertSame(['clear', 'bounce', 'cancel'], $cheque->actions(), 'issued cheques are not deposited');

        $this->post("/cheques/{$cheque->id}/clear", ['date' => now()->toDateString()]);
        $this->assertEquals(10000, $supplier->balance(), 'we paid the supplier: their account is debited');
        $this->assertEquals(-10000, $this->bankBook());
        $this->assertSame('payment', $cheque->fresh()->voucher->type);
    }

    public function test_cancel_return_and_duplicates(): void
    {
        $customer = $this->party('customer');
        $cheque = $this->receive($customer);
        $this->post('/cheques', ['direction' => 'received', 'party_id' => $customer->id, 'bank_name' => 'Meezan Bank', 'cheque_no' => '100200',
            'cheque_date' => now()->toDateString(), 'amount' => 1])->assertSessionHasErrors('cheque_no');
        $this->post('/cheques', ['direction' => 'received', 'party_id' => $customer->id, 'bank_name' => 'Meezan Bank', 'cheque_no' => '100201',
            'cheque_date' => now()->toDateString(), 'amount' => 30000, 'allocations' => [['invoice_id' => $this->creditSale($customer, 1000)->id, 'amount' => 5000]]])
            ->assertSessionHasErrors('allocations.0.amount');

        $this->post("/cheques/{$cheque->id}/cancel", ['date' => now()->toDateString(), 'remarks' => 'Customer paid cash'])->assertSessionHasNoErrors();
        $this->assertSame('cancelled', $cheque->fresh()->status);
        $this->assertEquals(1000, $customer->balance(), 'cancelling posts nothing');
        $this->delete("/cheques/{$cheque->id}")->assertRedirect();
        $this->assertSame(0, Cheque::count());
    }

    public function test_pages_permissions_and_feature_switch(): void
    {
        $customer = $this->party('customer');
        $cheque = $this->receive($customer);
        $this->get('/cheques?direction=received&status=open')->assertOk()->assertSee('100200')->assertSee('in 5 days');
        $this->get("/cheques/{$cheque->id}")->assertOk()->assertSee('Meezan Bank');
        $this->get('/cheques/create?direction=issued')->assertOk();
        $this->get("/cheques/{$cheque->id}/edit")->assertOk();
        $this->get('/cheques?direction=received&export=xlsx')->assertOk();

        // Cashier: view and create, not clear.
        $cashier = \App\Models\User::create(['name' => 'C', 'email' => 'c@t.pk', 'password' => 'secret123', 'branch_id' => $this->owner->branch_id]);
        $cashier->assignRole('Cashier');
        $this->actingAs($cashier);
        $this->get('/cheques')->assertOk();
        $this->post("/cheques/{$cheque->id}/clear", ['date' => now()->toDateString(), 'bank_account_id' => $this->bank->id])->assertForbidden();
        $this->delete("/cheques/{$cheque->id}")->assertForbidden();

        // Switched off: gone.
        $this->actingAs($this->owner);
        $this->owner->business->update(['settings' => ['pdc' => false]]);
        \App\Support\Tenant::set($this->owner->business->fresh());
        $this->get('/cheques')->assertNotFound();
    }

    public function test_dashboard_widgets_match_the_register_and_flag_a_short_bank(): void
    {
        $customer = $this->party('customer');
        $supplier = $this->party('supplier');
        $make = fn ($dir, $party, $no, $days, $amount) => $this->post('/cheques', ['direction' => $dir, 'party_id' => $party->id, 'bank_name' => 'UBL', 'cheque_no' => $no,
            'bank_account_id' => $this->bank->id, 'cheque_date' => now()->addDays($days)->toDateString(), 'amount' => $amount]);
        $make('received', $customer, 'R1', -2, 1000);   // overdue: still due this week
        $make('received', $customer, 'R2', 3, 2000);
        $make('received', $customer, 'R3', 20, 9000);   // not this week
        $make('issued', $supplier, 'I1', 4, 7000);      // bank has nothing: short
        $make('issued', $supplier, 'I2', 25, 500);

        $page = $this->get('/')->assertOk();
        $page->assertSee('Cheques due this week')->assertSee('Balance needed for issued cheques');
        $w = $page->viewData('cheques');
        $this->assertEquals(3000, $w['received']->sum('amount'));
        $this->assertEquals(7000, $w['issued']->sum('amount'));
        $need = $w['needs']->sole();
        $this->assertEquals([0.0, 7000.0, 7500.0, true, true], [$need->balance, $need->due7, $need->due30, $need->short7, $need->short30]);
        $page->assertSee('text-danger fw-bold', false);

        // The register with the widget's filter shows the same cheques and totals.
        $reg = $this->get('/reports/pdc-register?status=open&to='.$w['week_end'])->assertOk();
        $this->assertEquals(3000, $reg->viewData('byDirection')['received']);
        $this->assertEquals(7000, $reg->viewData('byDirection')['issued']);
        $this->assertCount(3, $reg->viewData('rows'));
        $this->get('/reports/pdc-register?export=xlsx')->assertOk();

        // Money in the bank: no longer short.
        app(\App\Services\VoucherService::class)->save('contra', ['date' => now()->toDateString(), 'from_account_id' => Account::system('cash')->id, 'to_account_id' => $this->bank->id, 'amount' => 8000]);
        $need = $this->get('/')->viewData('cheques')['needs']->sole();
        $this->assertFalse($need->short7 || $need->short30);
    }

    public function test_statement_memo_voucher_shortcut_and_api(): void
    {
        $customer = $this->party('customer');
        $sale = $this->creditSale($customer, 4000);

        // Receipt voucher, "Pay by: Cheque (post-dated)": a cheque, not a posting.
        $this->post('/vouchers/receipt', ['pay_by' => 'cheque', 'date' => now()->toDateString(), 'party_id' => $customer->id, 'amount' => 4000,
            'cash_account_id' => $this->bank->id, 'cheque_no' => '7788', 'cheque_date' => now()->addDays(10)->toDateString(), 'bank_name' => 'MCB Bank',
            'allocations' => [['invoice_id' => $sale->id, 'amount' => 4000]]])->assertRedirect()->assertSessionHasNoErrors();
        $cheque = Cheque::sole();
        $this->assertSame(['received', 'pending', $this->bank->id], [$cheque->direction, $cheque->status, $cheque->bank_account_id]);
        $this->assertEquals(4000, $customer->balance(), 'not posted yet');
        $this->assertSame(0, \App\Models\JournalEntry::where('type', 'receipt')->count());

        // Statement: the cheque shows under the balance as a memo.
        $this->get('/reports/party-statement?party_id='.$customer->id)->assertOk()->assertSee('Cheques in hand (not yet cleared)')->assertSee('7788');

        // API
        $token = $this->owner->createToken('phone')->plainTextToken;
        $this->withToken($token)->getJson('/api/v1/cheques?status=open')->assertOk()->assertJsonPath('data.0.cheque_no', '7788')->assertJsonPath('data.0.due_in_days', 10);
        $this->withToken($token)->postJson('/api/v1/cheques', ['direction' => 'received', 'party_id' => $customer->id, 'bank_name' => 'HBL', 'cheque_no' => '9',
            'cheque_date' => now()->toDateString(), 'amount' => 100])->assertCreated()->assertJsonPath('status', 'pending');
        $this->withToken($token)->getJson('/api/v1/cheques?direction=issued')->assertOk()->assertJsonPath('meta.total', 0);
    }
}
