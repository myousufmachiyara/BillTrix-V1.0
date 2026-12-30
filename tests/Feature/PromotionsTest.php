<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Category;
use App\Models\Coupon;
use App\Models\Invoice;
use App\Models\JournalLine;
use App\Models\Party;
use App\Models\Promotion;
use App\Models\PromotionUse;
use App\Models\User;
use App\Services\InvoiceService;
use App\Support\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class PromotionsTest extends TestCase
{
    use RefreshDatabase;

    private Category $garments;

    private Category $lawn;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpBusiness('retail', ['promotions' => true, 'pos_shifts' => false, 'allow_negative_stock' => true]);
        $this->garments = Category::create(['name' => 'Garments']);
        $this->lawn = Category::create(['name' => 'Lawn', 'parent_id' => $this->garments->id]);
    }

    private function walkIn(): int
    {
        return Party::where('is_walk_in', true)->value('id');
    }

    /** A POS bill; $lines = [[product, qty, disc%]] */
    private function pos(array $lines, array $extra = [], ?User $as = null)
    {
        $items = array_map(fn ($l) => ['product_id' => $l[0]->id, 'unit_id' => $l[0]->unit_id, 'quantity' => $l[1], 'price' => (float) $l[0]->sale_price, 'discount_percent' => $l[2] ?? 0], $lines);

        return $this->actingAs($as ?? $this->owner)->postJson('/pos', $extra + ['party_id' => $this->walkIn(), 'warehouse_id' => $this->warehouse->id, 'apply_offers' => true, 'items' => $items,
            'payments' => [['account_id' => Account::system('cash')->id, 'amount' => 999999]]]);
    }

    private function balance(string $key): float
    {
        $id = Account::system($key)->id;

        return round((float) JournalLine::where('account_id', $id)->sum('credit') - (float) JournalLine::where('account_id', $id)->sum('debit'), 2);
    }

    public function test_percent_offer_on_a_category_and_its_subcategories(): void
    {
        $kurta = $this->product(['category_id' => $this->lawn->id, 'sale_price' => 2000]);
        $soap = $this->product(['sale_price' => 100]);
        Promotion::create(['name' => 'Eid 20%', 'type' => 'percent', 'value' => 20, 'applies_to' => 'category', 'category_id' => $this->garments->id, 'starts_on' => today()->subDay()]);
        Promotion::create(['name' => 'Old', 'type' => 'percent', 'value' => 50, 'applies_to' => 'all', 'ends_on' => today()->subDay()]);
        Promotion::create(['name' => 'Off', 'type' => 'percent', 'value' => 60, 'applies_to' => 'all', 'is_active' => false]);

        $r = $this->pos([[$kurta, 2], [$soap, 1]])->assertOk()->json();
        $inv = Invoice::with('items')->find($r['id']);
        $this->assertEquals(20, $inv->items[0]->discount_percent);
        $this->assertEquals(0, $inv->items[1]->discount_percent);
        $this->assertEquals(3200 + 100, $inv->total);
        $this->assertEquals(800, PromotionUse::sum('amount'));

        // A bigger discount typed by the cashier wins; the offer isn't counted.
        $r = $this->pos([[$kurta, 1, 30]])->assertOk()->json();
        $this->assertEquals(1400, Invoice::find($r['id'])->total);
        $this->assertSame(1, PromotionUse::count());

        // Without apply_offers (e.g. an old offline bill) nothing is added.
        $r = $this->pos([[$kurta, 1]], ['apply_offers' => false])->assertOk()->json();
        $this->assertEquals(2000, Invoice::find($r['id'])->total);
    }

    public function test_buy_x_get_y_free_and_bill_offers(): void
    {
        $shirt = $this->product(['sale_price' => 1000]);
        $o = Promotion::create(['name' => 'Buy 2 get 1', 'type' => 'buy_get', 'buy_qty' => 2, 'get_qty' => 1, 'applies_to' => 'products']);
        $o->products()->sync([$shirt->id]);
        foreach ([2 => 2000, 3 => 2000, 5 => 4000, 6 => 4000] as $qty => $expected) {
            $r = $this->pos([[$shirt, $qty]])->assertOk()->json();
            $this->assertEquals($expected, Invoice::find($r['id'])->total, "qty $qty");
        }

        Promotion::create(['name' => '5% over 10k', 'type' => 'bill', 'value' => 5, 'min_amount' => 10000]);
        Promotion::create(['name' => '10% over 50k', 'type' => 'bill', 'value' => 10, 'min_amount' => 50000]);
        $r = $this->pos([[$shirt, 12]])->assertOk()->json();   // 8 paid = 8000: below 10k
        $this->assertEquals(8000, Invoice::find($r['id'])->total);
        $r = $this->pos([[$shirt, 15]])->assertOk()->json();   // 10 paid = 10000 → 5%
        $this->assertEquals(9500, Invoice::find($r['id'])->total);
        $this->assertEquals(500, Invoice::find($r['id'])->discount);
    }

    public function test_cashier_without_price_permission_still_gets_offers_and_the_page_carries_them(): void
    {
        $item = $this->product(['sale_price' => 500]);
        Promotion::create(['name' => '10% all', 'type' => 'percent', 'value' => 10, 'applies_to' => 'all']);
        $cashier = User::create(['name' => 'C', 'email' => Str::random(5).'@t.pk', 'password' => 'secret123', 'branch_id' => $this->owner->branch_id]);
        $cashier->assignRole('Cashier');

        $this->actingAs($cashier)->get('/pos')->assertOk()->assertSee('10% all');
        $this->actingAs($cashier)->getJson('/pos/catalog?warehouse_id='.$this->warehouse->id)->assertOk()->assertJsonPath('offers.0.name', '10% all');
        $r = $this->pos([[$item, 2]], [], $cashier)->assertOk()->json();
        $this->assertEquals(900, Invoice::find($r['id'])->total);
        $this->pos([[$item, 2, 15]], [], $cashier)->assertStatus(422);   // their own discount is still refused
    }

    public function test_editing_and_deleting_a_sale_keeps_offer_records_right(): void
    {
        $item = $this->product(['sale_price' => 1000]);
        Promotion::create(['name' => '10%', 'type' => 'percent', 'value' => 10, 'applies_to' => 'all']);
        $inv = app(InvoiceService::class)->save('sale', ['date' => now()->toDateString(), 'party_id' => $this->walkIn(), 'warehouse_id' => $this->warehouse->id, 'apply_offers' => true,
            'items' => [['product_id' => $item->id, 'unit_id' => $item->unit_id, 'quantity' => 2, 'price' => 1000]], 'paid_amount' => 1800, 'payment_mode' => 'cash']);
        $this->assertEquals(1800, $inv->total);
        app(InvoiceService::class)->save('sale', ['date' => now()->toDateString(), 'party_id' => $this->walkIn(), 'warehouse_id' => $this->warehouse->id, 'apply_offers' => true,
            'items' => [['product_id' => $item->id, 'unit_id' => $item->unit_id, 'quantity' => 3, 'price' => 1000, 'discount_percent' => 10]], 'paid_amount' => 2700, 'payment_mode' => 'cash'], $inv);
        $this->assertSame(1, PromotionUse::count());
        $this->assertEquals(300, PromotionUse::sum('amount'));
        app(InvoiceService::class)->delete($inv->fresh());
        $this->assertSame(0, PromotionUse::count());
    }

    public function test_discount_vouchers(): void
    {
        $item = $this->product(['sale_price' => 1000]);
        $this->post('/voucher-codes', ['kind' => 'discount', 'code' => 'eid500', 'value' => 500, 'value_type' => 'amount', 'min_amount' => 2000, 'max_uses' => 1])->assertSessionHasNoErrors();
        $this->post('/voucher-codes', ['kind' => 'discount', 'code' => 'TENPC', 'value' => 10, 'value_type' => 'percent'])->assertSessionHasNoErrors();
        Coupon::create(['kind' => 'discount', 'code' => 'OLD', 'value' => 100, 'expires_on' => today()->subDay()]);

        $this->getJson('/pos/coupon?code=eid500&kind=discount&total=1000')->assertStatus(422)->assertJsonPath('ok', false);
        $this->getJson('/pos/coupon?code=eid500&kind=discount&total=3000')->assertOk()->assertJsonPath('value', 500);
        $this->getJson('/pos/coupon?code=OLD&kind=discount&total=3000')->assertStatus(422);
        $this->getJson('/pos/coupon?code=NOPE&kind=discount')->assertStatus(422);

        $this->pos([[$item, 1]], ['coupon_code' => 'EID500'])->assertStatus(422)->assertJsonValidationErrors('coupon_code');
        $r = $this->pos([[$item, 3]], ['coupon_code' => 'eid500'])->assertOk()->json();
        $this->assertEquals(2500, Invoice::find($r['id'])->total);
        $this->pos([[$item, 3]], ['coupon_code' => 'EID500'])->assertStatus(422);  // one use only
        $r = $this->pos([[$item, 2]], ['coupon_code' => 'tenpc'])->assertOk()->json();
        $this->assertEquals(1800, Invoice::find($r['id'])->total);

        // On the sale invoice form too.
        $this->post('/sales', ['date' => now()->toDateString(), 'party_id' => $this->walkIn(), 'warehouse_id' => $this->warehouse->id, 'payment_mode' => 'cash', 'paid_amount' => 900,
            'coupon_code' => 'TENPC', 'items' => [['product_id' => $item->id, 'unit_id' => $item->unit_id, 'quantity' => 1, 'price' => 1000]]])->assertSessionHasNoErrors();
        $this->assertEquals(900, Invoice::latest('id')->first()->total);
        $this->get('/voucher-codes')->assertOk()->assertSee('EID500');
        $this->get('/voucher-codes/'.Coupon::where('code', 'TENPC')->value('id'))->assertOk()->assertSee(Invoice::latest('id')->first()->number);
    }

    public function test_gift_voucher_sold_spent_in_parts_and_given_back_on_delete(): void
    {
        $item = $this->product(['sale_price' => 600]);
        $this->post('/voucher-codes', ['kind' => 'gift', 'value' => 1000, 'account_id' => Account::system('cash')->id])->assertSessionHasNoErrors();
        $gift = Coupon::where('kind', 'gift')->firstOrFail();
        $this->assertMatchesRegularExpression('/^GV-[A-Z2-9]{4}-\d{4}$/', $gift->code);
        $this->assertEquals(1000, $this->balance('gift_vouchers'));

        $r = $this->pos([[$item, 1]], ['payments' => [['gift_code' => strtolower($gift->code), 'amount' => 600]]])->assertOk()->json();
        $sale = Invoice::find($r['id']);
        $this->assertEquals(600, $sale->paid_amount);
        $this->assertEquals(400, $gift->fresh()->balance());
        $this->assertEquals(400, $this->balance('gift_vouchers'));

        $this->pos([[$item, 1]], ['payments' => [['gift_code' => $gift->code, 'amount' => 600]]])->assertStatus(422);   // only 400 left
        $r2 = $this->pos([[$item, 1]], ['payments' => [['gift_code' => $gift->code, 'amount' => 400], ['account_id' => Account::system('cash')->id, 'amount' => 200]]])->assertOk()->json();
        $this->assertEquals(0, $gift->fresh()->balance());
        $this->assertSame('used', $gift->fresh()->status());

        app(InvoiceService::class)->delete(Invoice::find($r2['id']));
        $this->assertEquals(400, $gift->fresh()->balance());
        $this->delete('/voucher-codes/'.$gift->id)->assertSessionHasErrors('coupon');

        $this->post('/voucher-codes', ['kind' => 'gift', 'code' => 'GIFT-X', 'value' => 250, 'account_id' => Account::system('cash')->id]);
        $unused = Coupon::where('code', 'GIFT-X')->first();
        $this->delete('/voucher-codes/'.$unused->id)->assertRedirect();
        $this->assertEquals(400, $this->balance('gift_vouchers'), 'its sale entry is reversed');
    }

    public function test_offers_follow_the_switch_and_the_plan(): void
    {
        $item = $this->product(['sale_price' => 1000]);
        Promotion::create(['name' => '10%', 'type' => 'percent', 'value' => 10, 'applies_to' => 'all']);
        $b = Tenant::business();
        $b->update(['plan' => 'basic']);
        Tenant::set($b->fresh());
        $r = $this->pos([[$item, 1]])->assertOk()->json();
        $this->assertEquals(1000, Invoice::find($r['id'])->total);
        $this->get('/promotions')->assertForbidden();
        $this->get('/voucher-codes')->assertForbidden();
    }

    public function test_offer_screens(): void
    {
        $this->get('/promotions/create')->assertOk();
        $this->post('/promotions', ['name' => 'Lawn 15', 'type' => 'percent', 'value' => 15, 'applies_to' => 'category', 'category_id' => $this->lawn->id, 'is_active' => 1])->assertSessionHasNoErrors();
        $this->post('/promotions', ['name' => 'Bad', 'type' => 'buy_get', 'applies_to' => 'all'])->assertSessionHasErrors(['buy_qty', 'get_qty']);
        $this->post('/promotions', ['name' => 'Bad2', 'type' => 'percent', 'value' => 10, 'applies_to' => 'products'])->assertSessionHasErrors('product_ids');
        $p = Promotion::firstOrFail();
        $this->get('/promotions')->assertOk()->assertSee('Lawn 15')->assertSee('15% off Lawn');
        $this->get("/promotions/{$p->id}/edit")->assertOk();
        $this->put("/promotions/{$p->id}", ['name' => 'Lawn 15', 'type' => 'buy_get', 'buy_qty' => 2, 'get_qty' => 1, 'applies_to' => 'all', 'is_active' => 1])->assertSessionHasNoErrors();
        $this->assertNull($p->fresh()->category_id);
        $this->get('/voucher-codes/create?kind=gift')->assertOk();
        $this->get('/voucher-codes/create')->assertOk();
        $this->delete("/promotions/{$p->id}")->assertRedirect();
        $this->assertSame(0, Promotion::count());
    }
}
