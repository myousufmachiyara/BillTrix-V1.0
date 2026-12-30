<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AuditLog;
use App\Models\CashSession;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\Party;
use App\Models\User;
use App\Services\InvoiceService;
use App\Support\Books;
use App\Support\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class BooksTest extends TestCase
{
    use RefreshDatabase;

    private function sale(string $date, float $amount = 100): Invoice
    {
        $p = $this->product(['track_stock' => false]);

        return app(InvoiceService::class)->save('sale', ['date' => $date, 'party_id' => Party::where('is_walk_in', true)->value('id'), 'warehouse_id' => $this->warehouse->id,
            'items' => [['product_id' => $p->id, 'unit_id' => $p->unit_id, 'quantity' => 1, 'price' => $amount]], 'paid_amount' => $amount, 'payment_mode' => 'cash']);
    }

    private function postSale(string $date)
    {
        $p = $this->product(['track_stock' => false]);

        return $this->post('/sales', ['date' => $date, 'party_id' => Party::where('is_walk_in', true)->value('id'), 'warehouse_id' => $this->warehouse->id, 'payment_mode' => 'cash', 'paid_amount' => 100,
            'items' => [['product_id' => $p->id, 'unit_id' => $p->unit_id, 'quantity' => 1, 'price' => 100]]]);
    }

    private function staff(string $role): User
    {
        $u = User::create(['name' => $role, 'email' => Str::random(6).'@t.pk', 'password' => 'secret123', 'branch_id' => $this->owner->branch_id]);
        $u->assignRole($role);

        return $u;
    }

    private function setBusiness(array $settings): void
    {
        $b = Tenant::business();
        $b->update(['settings' => array_merge($b->settings ?? [], $settings)]);
        Tenant::set($b->fresh());
    }

    public function test_closing_a_day_freezes_everything_on_or_before_it(): void
    {
        $this->setUpBusiness('retail', ['pos_shifts' => false]);
        $old = $this->sale(now()->subDays(3)->toDateString());

        $this->get('/books/close')->assertOk()->assertSee('Not closed yet')->assertSee('100.00');
        $this->post('/books/close', ['through' => now()->subDays(2)->toDateString()])->assertSessionHasNoErrors();
        $this->assertSame(now()->subDays(2)->toDateString(), Books::closedThrough()->toDateString());
        $this->assertTrue(AuditLog::where('event', 'books_closed')->exists());

        // New entries on a closed day: refused, on screen and in services.
        $this->postSale(now()->subDays(2)->toDateString())->assertSessionHasErrors('date');
        $this->assertSame(1, Invoice::count());
        $this->postSale(now()->subDay()->toDateString())->assertSessionHasNoErrors();

        // An existing entry in the closed period can't be edited or deleted.
        $this->delete("/sales/{$old->id}")->assertSessionHasErrors('date');
        $this->assertNotNull($old->fresh());
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        app(InvoiceService::class)->save('sale', ['date' => now()->toDateString(), 'party_id' => $old->party_id, 'warehouse_id' => $this->warehouse->id,
            'items' => [['product_id' => $old->items[0]->product_id, 'unit_id' => $old->items[0]->unit_id, 'quantity' => 1, 'price' => 1]], 'paid_amount' => 1, 'payment_mode' => 'cash'], $old);
    }

    public function test_vouchers_and_stock_on_closed_days_are_refused(): void
    {
        $this->setUpBusiness('wholesale');
        $this->setBusiness(['closed_through' => now()->subDay()->toDateString()]);
        $supplier = $this->party('supplier');

        $this->post('/vouchers/payment', ['date' => now()->subDays(2)->toDateString(), 'party_id' => $supplier->id, 'cash_account_id' => Account::system('cash')->id, 'amount' => 50])
            ->assertSessionHasErrors('date');
        $this->assertSame(0, JournalEntry::where('type', 'payment')->count());

        $p = $this->product();
        $this->post('/stock-adjustments', ['type' => 'opening', 'date' => now()->subDays(5)->toDateString(), 'warehouse_id' => $this->warehouse->id,
            'items' => [['product_id' => $p->id, 'quantity' => 5, 'unit_cost' => 10]]])->assertSessionHasErrors('date');
        $this->assertEquals(0, $p->balances()->sum('quantity'));
    }

    public function test_cannot_close_while_a_register_is_open_and_not_twice(): void
    {
        $this->setUpBusiness('retail');
        CashSession::create(['branch_id' => $this->owner->branch_id, 'user_id' => $this->owner->id, 'account_id' => Account::system('cash')->id, 'number' => 'CS-1', 'opened_at' => now()->subDay(), 'opening_float' => 0]);
        $this->post('/books/close', ['through' => now()->toDateString()])->assertSessionHasErrors('through');
        $this->assertNull(Books::closedThrough());

        $this->post('/books/close', ['through' => now()->subDays(2)->toDateString()])->assertSessionHasNoErrors();
        $this->post('/books/close', ['through' => now()->subDays(3)->toDateString()])->assertSessionHasErrors('through');
        $this->post('/books/close', ['through' => now()->addDay()->toDateString()])->assertSessionHasErrors('through');
    }

    public function test_only_the_owner_reopens_with_a_reason(): void
    {
        $this->setUpBusiness('retail', ['pos_shifts' => false]);
        $this->sale(now()->subDays(10)->toDateString());
        $this->setBusiness(['closed_through' => now()->subDays(1)->toDateString()]);

        $manager = $this->staff('Manager');
        $this->actingAs($manager)->get('/books/close')->assertOk()->assertDontSee('Reopen from');
        $this->actingAs($manager)->post('/books/reopen', ['from' => now()->subDays(3)->toDateString(), 'reason' => 'Wrong bill'])->assertForbidden();

        $this->actingAs($this->owner)->post('/books/reopen', ['from' => now()->subDays(3)->toDateString(), 'reason' => ''])->assertSessionHasErrors('reason');
        $this->actingAs($this->owner)->post('/books/reopen', ['from' => now()->subDays(3)->toDateString(), 'reason' => 'Wrong bill entered'])->assertSessionHasNoErrors();
        $this->assertSame(now()->subDays(4)->toDateString(), Books::closedThrough()->toDateString());
        $this->assertSame('Wrong bill entered', AuditLog::where('event', 'books_reopened')->latest('id')->first()->new_values['reason'] ?? null);

        $this->actingAs($this->owner)->post('/books/reopen', ['from' => now()->subYear()->toDateString(), 'reason' => 'Start over'])->assertSessionHasNoErrors();
        $this->assertNull(Books::closedThrough());
    }

    public function test_staff_back_date_window(): void
    {
        $this->setUpBusiness('retail', ['pos_shifts' => false]);
        $this->setBusiness(['backdate_days' => 2]);
        $cashier = $this->staff('Cashier');
        $old = $this->sale(now()->subDays(5)->toDateString());

        $this->actingAs($cashier)->postSale(now()->subDays(5)->toDateString())->assertSessionHasErrors('date');
        $this->actingAs($cashier)->postSale(now()->subDays(2)->toDateString())->assertSessionHasNoErrors();
        $this->actingAs($cashier)->get('/sales/create')->assertOk();

        // The manager has books.backdate.
        $this->actingAs($this->staff('Manager'))->postSale(now()->subDays(5)->toDateString())->assertSessionHasNoErrors();

        // 0 = today only.
        $this->setBusiness(['backdate_days' => 0]);
        $this->actingAs($cashier)->postSale(now()->subDay()->toDateString())->assertSessionHasErrors('date');
        $this->actingAs($cashier)->postSale(now()->toDateString())->assertSessionHasNoErrors();
        $this->assertSame(4, Invoice::count(), 'old sale + 3 allowed ones');
    }

    public function test_offline_pos_bills_keep_their_day_or_move_past_a_closed_day(): void
    {
        $this->setUpBusiness('retail', ['pos_shifts' => false]);
        $this->setBusiness(['backdate_days' => 0]);
        $cashier = $this->staff('Cashier');
        $p = $this->product(['track_stock' => false]);
        $body = fn (string $soldAt) => ['party_id' => Party::where('is_walk_in', true)->value('id'), 'warehouse_id' => $this->warehouse->id, 'client_uuid' => (string) Str::uuid(),
            'sold_at' => $soldAt, 'items' => [['product_id' => $p->id, 'unit_id' => $p->unit_id, 'quantity' => 1, 'price' => 100]],
            'payments' => [['account_id' => Account::system('cash')->id, 'amount' => 100]]];

        // Rung up offline 3 days ago: the back-date window doesn't apply to the device.
        $id = $this->actingAs($cashier)->postJson('/pos', $body(now()->subDays(3)->toDateString()))->assertOk()->json('id');
        $this->assertSame(now()->subDays(3)->toDateString(), Invoice::find($id)->date->toDateString());

        // That day is now closed: the next offline bill from it goes on the first open day, with a note.
        $this->setBusiness(['closed_through' => now()->subDays(2)->toDateString()]);
        $id = $this->actingAs($cashier)->postJson('/pos', $body(now()->subDays(3)->toDateString()))->assertOk()->json('id');
        $inv = Invoice::find($id);
        $this->assertSame(now()->subDay()->toDateString(), $inv->date->toDateString());
        $this->assertStringContainsString('offline', $inv->notes);
    }

    public function test_back_date_setting_is_saved_from_business_settings(): void
    {
        $this->setUpBusiness('retail');
        $base = ['name' => 'Test Traders', 'category' => 'retail', 'invoice_layout' => 'a4', 'thermal_width' => 80, 'invoice_footer' => ''];
        $this->put('/settings/business', $base + ['backdate_days' => 3])->assertSessionHasNoErrors();
        $this->assertSame(3, Books::backdateDays());
        $this->put('/settings/business', $base + ['backdate_days' => ''])->assertSessionHasNoErrors();
        $this->assertNull(Books::backdateDays());
        $this->get('/settings/business')->assertOk()->assertSee('Books &amp; dates', false);
    }
}
