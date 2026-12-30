<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Invoice;
use App\Models\JournalLine;
use App\Models\LandedCost;
use App\Services\InvoiceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LandedCostTest extends TestCase
{
    use RefreshDatabase;

    private function purchase(array $lines, $supplier = null): Invoice
    {
        return app(InvoiceService::class)->save('purchase', ['date' => now()->subDays(2)->toDateString(), 'party_id' => ($supplier ?? $this->party('supplier'))->id,
            'warehouse_id' => $this->warehouse->id, 'items' => array_map(fn ($l) => ['product_id' => $l[0]->id, 'unit_id' => $l[0]->unit_id, 'quantity' => $l[1], 'price' => $l[2]], $lines)]);
    }

    private function sell($product, float $qty): Invoice
    {
        return app(InvoiceService::class)->save('sale', ['date' => now()->subDay()->toDateString(), 'party_id' => \App\Models\Party::where('is_walk_in', true)->value('id'), 'warehouse_id' => $this->warehouse->id,
            'items' => [['product_id' => $product->id, 'unit_id' => $product->unit_id, 'quantity' => $qty, 'price' => 1000]], 'paid_amount' => 1000 * $qty, 'payment_mode' => 'cash']);
    }

    /** The stock book's value must always equal the Stock account. */
    private function assertStockMatchesBooks(): void
    {
        $book = (float) \App\Models\StockMovement::selectRaw('COALESCE(SUM(quantity * unit_cost), 0) v')->value('v');
        $this->assertEqualsWithDelta($book, $this->balance('inventory'), 0.05);
    }

    private function balance(string $key): float
    {
        $id = Account::system($key)->id;

        return round((float) JournalLine::where('account_id', $id)->sum('debit') - (float) JournalLine::where('account_id', $id)->sum('credit'), 2);
    }

    public function test_expenses_spread_by_value_raise_cost_of_stock_and_owe_the_transporter(): void
    {
        $this->setUpBusiness();
        $a = $this->product(['sale_price' => 1000]);
        $b = $this->product(['sale_price' => 1000]);
        $bill = $this->purchase([[$a, 10, 300], [$b, 20, 100]]);   // values 3000 and 2000
        $transporter = $this->party('supplier', ['name' => 'Daewoo Cargo']);

        $this->get('/purchase-expenses/create?invoice[]='.$bill->id)->assertOk()->assertSee($bill->number);
        $this->post('/purchase-expenses', ['date' => now()->toDateString(), 'method' => 'value', 'invoice_ids' => [$bill->id], 'charges' => [
            ['description' => 'Transport', 'amount' => 600, 'party_id' => $transporter->id, 'account_id' => ''],
            ['description' => 'Loading', 'amount' => 400, 'account_id' => Account::system('cash')->id, 'party_id' => $transporter->id],
        ]])->assertSessionHasNoErrors()->assertRedirect();
        $doc = LandedCost::firstOrFail();

        $this->assertEquals(1000, $doc->total);
        $this->assertEquals(1000, $doc->to_stock);
        $this->assertEquals(360, $a->fresh()->avg_cost);   // 300 + 600/10
        $this->assertEquals(120, $b->fresh()->avg_cost);   // 100 + 400/20
        $this->assertEquals(-600, $transporter->balance(), 'cash line is not owed to the transporter');
        $this->assertEquals(5000 + 1000, $this->balance('inventory'));
        $this->assertStockMatchesBooks();
        $this->get('/purchase-expenses/'.$doc->id)->assertOk()->assertSee('Daewoo Cargo')->assertSee('60.00');
        $this->get('/purchases/'.$bill->id)->assertOk()->assertSee($doc->number);

        // The bill can't be edited or deleted underneath it.
        $this->delete('/purchases/'.$bill->id)->assertSessionHasErrors();
        $this->assertNotNull($bill->fresh());

        // Nothing moved since: deleting puts everything back.
        $this->delete('/purchase-expenses/'.$doc->id)->assertRedirect('/purchase-expenses');
        $this->assertEquals(300, $a->fresh()->avg_cost);
        $this->assertEquals(100, $b->fresh()->avg_cost);
        $this->assertEquals(0, $transporter->balance());
        $this->assertEquals(5000, $this->balance('inventory'));
        $this->assertStockMatchesBooks();
    }

    public function test_share_for_units_already_sold_goes_to_cost_of_sales(): void
    {
        $this->setUpBusiness();
        $a = $this->product();
        $bill = $this->purchase([[$a, 10, 100]]);
        $this->sell($a, 6);   // 4 left

        $this->post('/purchase-expenses', ['date' => now()->toDateString(), 'method' => 'quantity', 'invoice_ids' => [$bill->id],
            'charges' => [['description' => 'Customs', 'amount' => 500, 'account_id' => Account::system('bank')->id]]])->assertSessionHasNoErrors();
        $doc = LandedCost::firstOrFail();
        $this->assertEquals(200, $doc->to_stock);   // 4 of 10 units
        $this->assertEquals(300, $doc->to_cogs);
        $this->assertEquals(150, $a->fresh()->avg_cost);   // 100 + 200/4
        $this->assertEquals(400 + 200, $this->balance('inventory'));
        $this->assertStockMatchesBooks();

        // Selling after the expenses: deleting would no longer be exact, so it is refused.
        $this->sell($a, 1);
        $this->delete('/purchase-expenses/'.$doc->id)->assertSessionHasErrors('landed_cost');
        $this->assertNotNull($doc->fresh());
    }

    public function test_two_bills_same_item_and_validation(): void
    {
        $this->setUpBusiness();
        $a = $this->product();
        $b1 = $this->purchase([[$a, 10, 100]]);
        $b2 = $this->purchase([[$a, 10, 100]]);
        $this->sell($a, 5);   // 15 in stock, 20 bought

        $this->post('/purchase-expenses', ['date' => now()->toDateString(), 'method' => 'quantity', 'invoice_ids' => [$b1->id, $b2->id],
            'charges' => [['description' => 'Freight', 'amount' => 2000, 'account_id' => Account::system('cash')->id]]])->assertSessionHasNoErrors();
        $doc = LandedCost::firstOrFail();
        $this->assertEquals(1500, $doc->to_stock, 'only 15 units can carry it');
        $this->assertEquals(500, $doc->to_cogs);
        $this->assertEquals(200, $a->fresh()->avg_cost);   // (1500 stock value + 1500) / 15
        $this->assertStockMatchesBooks();

        $this->post('/purchase-expenses', ['date' => now()->toDateString(), 'method' => 'value', 'invoice_ids' => [$b1->id], 'charges' => [['description' => 'X', 'amount' => 100]]])
            ->assertSessionHasErrors('charges.0.party_id');
        $this->post('/purchase-expenses', ['date' => now()->toDateString(), 'method' => 'value', 'invoice_ids' => [], 'charges' => [['amount' => 100]]])->assertSessionHasErrors('invoice_ids');
        $sale = Invoice::where('type', 'sale')->first();
        $this->post('/purchase-expenses', ['date' => now()->toDateString(), 'method' => 'value', 'invoice_ids' => [$sale->id],
            'charges' => [['amount' => 100, 'account_id' => Account::system('cash')->id]]])->assertSessionHasErrors('invoice_ids');
        $this->assertSame(1, LandedCost::count());
    }
}
