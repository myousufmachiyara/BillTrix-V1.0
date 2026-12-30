<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\JournalLine;
use App\Models\Production;
use App\Models\Recipe;
use App\Models\User;
use App\Services\StockDocumentService;
use App\Services\StockService;
use App\Support\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProductionTest extends TestCase
{
    use RefreshDatabase;

    private function stockIn($product, float $qty, float $cost): void
    {
        app(StockDocumentService::class)->adjust(['warehouse_id' => $this->warehouse->id, 'date' => now()->subDays(5)->toDateString(), 'type' => 'opening',
            'items' => [['product_id' => $product->id, 'quantity' => $qty, 'unit_cost' => $cost]]]);
    }

    private function inventory(): float
    {
        $id = Account::system('inventory')->id;

        return round((float) JournalLine::where('account_id', $id)->sum('debit') - (float) JournalLine::where('account_id', $id)->sum('credit'), 2);
    }

    public function test_recipe_and_production_run_cost_the_finished_goods(): void
    {
        $this->setUpBusiness('wholesale', ['production' => true]);
        $fabric = $this->product(['name' => 'Lawn fabric (m)', 'purchase_price' => 300]);
        $thread = $this->product(['name' => 'Thread', 'purchase_price' => 10]);
        $suit = $this->product(['name' => 'Lawn Suit', 'sale_price' => 3500]);
        $this->stockIn($fabric, 100, 300);
        $this->stockIn($thread, 50, 10);

        $this->get('/recipes/create')->assertOk();
        $this->post('/recipes', ['name' => 'Suit', 'product_id' => $suit->id, 'output_quantity' => 1, 'labour_cost' => 400,
            'items' => [['product_id' => $fabric->id, 'quantity' => 4.5], ['product_id' => $thread->id, 'quantity' => 2]]])->assertSessionHasNoErrors();
        $recipe = Recipe::firstOrFail();
        $this->get('/recipes')->assertOk()->assertSee('1,770.00')->assertSee('22');   // (1350 + 20 + 400); fabric allows 22 suits
        $this->get('/production/create?recipe='.$recipe->id)->assertOk()->assertSee('Lawn fabric');

        $before = $this->inventory();
        $this->post('/production', ['date' => now()->toDateString(), 'recipe_id' => $recipe->id, 'warehouse_id' => $this->warehouse->id, 'product_id' => $suit->id,
            'quantity' => 10, 'labour_cost' => 4000, 'items' => [['product_id' => $fabric->id, 'quantity' => 45], ['product_id' => $thread->id, 'quantity' => 20]]])
            ->assertSessionHasNoErrors()->assertRedirect();
        $run = Production::firstOrFail();
        $this->assertEquals(13500 + 200, $run->material_cost);
        $this->assertEquals(1770, $run->unit_cost);
        $stock = app(StockService::class);
        $this->assertEquals(55, $stock->onHand($fabric->id));
        $this->assertEquals(30, $stock->onHand($thread->id));
        $this->assertEquals(10, $stock->onHand($suit->id));
        $this->assertEquals(1770, $suit->fresh()->avg_cost);
        $this->assertEquals($before + 4000, $this->inventory(), 'only labour adds value to stock in the books');
        $this->assertEqualsWithDelta((float) \App\Models\StockMovement::selectRaw('SUM(quantity * unit_cost) v')->value('v'), $this->inventory(), 0.05);
        $this->get('/production/'.$run->id)->assertOk()->assertSee('1,770.00');
        $this->get('/production')->assertOk()->assertSee($run->number);
        $this->get('/reports/stock-movement?product_id='.$suit->id)->assertOk();

        // Undo while the suits are still in stock.
        $this->delete('/production/'.$run->id)->assertRedirect('/production');
        $this->assertEquals(100, $stock->onHand($fabric->id));
        $this->assertEquals(0, $stock->onHand($suit->id));
        $this->assertEquals($before, $this->inventory());
    }

    public function test_shortage_selling_and_validation(): void
    {
        $this->setUpBusiness('wholesale', ['production' => true]);
        $flour = $this->product(['name' => 'Flour']);
        $bread = $this->product(['name' => 'Bread', 'sale_price' => 150]);
        $this->stockIn($flour, 5, 100);
        $base = ['date' => now()->toDateString(), 'warehouse_id' => $this->warehouse->id, 'product_id' => $bread->id];

        $this->post('/production', $base + ['quantity' => 10, 'items' => [['product_id' => $flour->id, 'quantity' => 6]]])->assertSessionHasErrors();
        $this->assertSame(0, Production::count());
        $this->post('/production', $base + ['quantity' => 10, 'items' => [['product_id' => $bread->id, 'quantity' => 1]]])->assertSessionHasErrors('items.0.product_id');
        $this->post('/production', $base + ['quantity' => 0, 'items' => [['product_id' => $flour->id, 'quantity' => 1]]])->assertSessionHasErrors('quantity');
        $this->post('/production', $base + ['quantity' => 10, 'items' => []])->assertSessionHasErrors('items');

        $wages = Account::where('code', '5201')->firstOrFail();   // Salaries & Wages: an account without a sub-type
        $this->get('/production/create')->assertOk()->assertSee('selected>5104 — Production Labour &amp; Overheads Absorbed', false);
        $this->post('/production', $base + ['quantity' => 10, 'labour_cost' => 0, 'labour_account_id' => $wages->id, 'items' => [['product_id' => $flour->id, 'quantity' => 5]]])->assertSessionHasNoErrors();
        $run = Production::firstOrFail();
        $this->assertEquals(50, $run->unit_cost);
        // Some bread is sold: the run can no longer be deleted.
        app(\App\Services\InvoiceService::class)->save('sale', ['date' => now()->toDateString(), 'party_id' => \App\Models\Party::where('is_walk_in', true)->value('id'), 'warehouse_id' => $this->warehouse->id,
            'items' => [['product_id' => $bread->id, 'unit_id' => $bread->unit_id, 'quantity' => 3, 'price' => 150]], 'paid_amount' => 450, 'payment_mode' => 'cash']);
        $this->delete('/production/'.$run->id)->assertSessionHasErrors('production');
        $this->assertNotNull($run->fresh());
    }

    public function test_permissions_and_plan(): void
    {
        $this->setUpBusiness('wholesale', ['production' => true]);
        $store = User::create(['name' => 'S', 'email' => 's@t.pk', 'password' => 'secret123', 'branch_id' => $this->owner->branch_id]);
        $store->assignRole('Storekeeper');
        $this->actingAs($store)->get('/production/create')->assertOk();
        $this->actingAs($store)->get('/recipes/create')->assertForbidden();
        $cashier = User::create(['name' => 'C', 'email' => 'c@t.pk', 'password' => 'secret123', 'branch_id' => $this->owner->branch_id]);
        $cashier->assignRole('Cashier');
        $this->actingAs($cashier)->get('/production')->assertForbidden();

        $b = Tenant::business();
        $b->update(['plan' => 'basic']);
        Tenant::set($b->fresh());
        $this->actingAs($this->owner)->get('/production')->assertForbidden();
    }
}
