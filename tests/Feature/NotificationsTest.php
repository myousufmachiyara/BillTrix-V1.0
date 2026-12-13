<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Cheque;
use App\Models\PushSubscription;
use App\Models\User;
use App\Services\WebPush;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class NotificationsTest extends TestCase
{
    use RefreshDatabase;

    private User $cashier;

    private User $storekeeper;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpBusiness('wholesale');
        $this->cashier = $this->user('Cashier');
        $this->storekeeper = $this->user('Storekeeper');
    }

    private function user(string $role): User
    {
        $u = User::create(['name' => $role, 'email' => strtolower($role).uniqid().'@t.pk', 'password' => 'secret123', 'branch_id' => $this->owner->branch_id]);
        $u->assignRole($role);

        return $u;
    }

    private function cheque(string $dir, int $days, float $amount, array $over = []): Cheque
    {
        return app(\App\Services\ChequeService::class)->save($over + ['direction' => $dir, 'party_id' => $this->party($dir === 'received' ? 'customer' : 'supplier')->id,
            'bank_name' => 'HBL', 'cheque_no' => uniqid(), 'cheque_date' => now()->addDays($days)->toDateString(), 'amount' => $amount, 'bank_account_id' => Account::system('bank')->id]);
    }

    private function kinds(User $u): array
    {
        return $u->notifications()->get()->pluck('data.kind')->sort()->values()->all();
    }

    public function test_daily_run_sends_each_alert_once_to_the_right_people(): void
    {
        $this->cheque('received', 1, 25000);       // due tomorrow
        $this->cheque('received', 5, 1000);        // not yet
        $this->cheque('issued', 3, 40000);         // due in 3 days; bank is empty → short
        $p = $this->product(['reorder_level' => 5]);
        app(\App\Services\StockService::class);
        $this->post('/stock-adjustments', ['type' => 'opening', 'warehouse_id' => $this->warehouse->id, 'date' => now()->toDateString(),
            'items' => [['product_id' => $p->id, 'quantity' => 6, 'unit_cost' => 50]]]);
        app(\App\Services\InvoiceService::class)->save('sale', ['date' => now()->toDateString(), 'party_id' => $this->party('customer')->id, 'warehouse_id' => $this->warehouse->id,
            'items' => [['product_id' => $p->id, 'unit_id' => $p->unit_id, 'quantity' => 2, 'price' => 100]], 'paid_amount' => 200]);

        $this->artisan('billtrix:notify')->assertSuccessful();

        $this->assertSame(['bank_short', 'cheque_issued_due', 'cheque_received_due', 'low_stock'], $this->kinds($this->owner));
        $this->assertSame(['cheque_received_due'], $this->kinds($this->cashier), 'cashier has cheques.view');
        $this->assertSame(['low_stock'], $this->kinds($this->storekeeper));
        $low = $this->owner->notifications()->get()->firstWhere('data.kind', 'low_stock');
        $this->assertStringContainsString($p->name, \App\Notifications\Alert::text($low->data)[1]);

        // Second run the same day: nothing new.
        $this->artisan('billtrix:notify')->assertSuccessful();
        $this->assertCount(4, $this->owner->fresh()->notifications);

        // Bell, page, open → read, mark all read.
        $this->actingAs($this->owner);
        $this->get('/')->assertOk()->assertSee('data-unread', false)->assertSee('Received cheque due on');
        $page = $this->get('/notifications?kind=low_stock')->assertOk()->assertSee('went below their reorder level');
        $this->assertSame(['low_stock'], collect($page->viewData('notifications')->items())->pluck('data.kind')->all());
        $n = $this->owner->notifications()->get()->firstWhere('data.kind', 'cheque_received_due');
        $this->get("/notifications/{$n->id}/open")->assertRedirect($n->data['url']);
        $this->assertNotNull($n->fresh()->read_at);
        $this->post('/notifications/read-all')->assertRedirect();
        $this->assertSame(0, $this->owner->unreadNotifications()->count());

        // Each type can be switched off per business.
        $this->owner->business->update(['settings' => ['notify_cheque_received_due' => false]]);
        \App\Support\Tenant::set($this->owner->business->fresh());
        $this->travel(1)->days();
        $this->cheque('received', 1, 500);
        $before = $this->owner->notifications()->count();
        $this->artisan('billtrix:notify');
        $this->assertSame(0, $this->owner->notifications()->where('data->kind', 'cheque_received_due')->where('created_at', '>=', now()->startOfDay())->count());
        $this->assertGreaterThan($before, $this->owner->notifications()->count(), 'the other alerts still run');
    }

    public function test_cleared_bounced_and_credit_limit_alerts_are_instant(): void
    {
        $this->actingAs($this->cashier);
        $cheque = $this->cheque('received', 0, 9000);
        $this->actingAs($this->owner);
        app(\App\Services\ChequeService::class)->clear($cheque, now()->toDateString());
        $this->assertSame(['cheque_status'], $this->kinds($this->owner));
        $this->assertSame(['cheque_status'], $this->kinds($this->cashier), 'the person who entered it hears too');
        app(\App\Services\ChequeService::class)->bounce($cheque->fresh(), now()->toDateString());
        $this->assertCount(2, $this->owner->fresh()->notifications, 'bounced is a separate alert');

        // A manager overrides a credit limit → the owner is told.
        $manager = $this->user('Manager');
        $this->owner->business->update(['settings' => ['credit_limits' => true]]);
        \App\Support\Tenant::set($this->owner->business->fresh());
        $customer = $this->party('customer', ['credit_limit' => 1000]);
        $p = $this->product(['track_stock' => false]);
        $this->actingAs($manager);
        app(\App\Services\InvoiceService::class)->save('sale', ['date' => now()->toDateString(), 'party_id' => $customer->id, 'warehouse_id' => $this->warehouse->id,
            'items' => [['product_id' => $p->id, 'unit_id' => $p->unit_id, 'quantity' => 1, 'price' => 5000]], 'paid_amount' => 0, 'payment_mode' => 'credit']);
        $alert = $this->owner->notifications()->get()->firstWhere('data.kind', 'credit_limit');
        $this->assertNotNull($alert);
        $this->assertStringContainsString('Manager billed', \App\Notifications\Alert::text($alert->data)[1]);
        $this->assertSame(0, $manager->notifications()->where('data->kind', 'credit_limit')->count());
    }

    public function test_push_reaches_subscribed_phones_and_drops_dead_ones(): void
    {
        [$pub, $priv] = WebPush::generateKeys();
        config(['billtrix.push.public_key' => $pub, 'billtrix.push.private_key' => $priv]);
        $phone = openssl_pkey_get_details(openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]))['ec'];
        $keys = ['p256dh' => WebPush::b64("\x04".str_pad($phone['x'], 32, "\0", STR_PAD_LEFT).str_pad($phone['y'], 32, "\0", STR_PAD_LEFT)), 'auth' => WebPush::b64(random_bytes(16))];

        $this->actingAs($this->owner);
        $this->get('/notifications')->assertOk()->assertSee('data-push-toggle', false);
        $this->postJson('/push-subscriptions', ['endpoint' => 'https://fcm.googleapis.com/fcm/send/live', 'keys' => $keys])->assertOk();
        $this->postJson('/push-subscriptions', ['endpoint' => 'https://updates.push.services.mozilla.com/wpush/v2/gone', 'keys' => $keys])->assertOk();
        $this->postJson('/push-subscriptions', ['endpoint' => 'http://insecure.example/x', 'keys' => $keys])->assertUnprocessable();

        Http::fake(['fcm.googleapis.com/*' => Http::response('', 201), 'updates.push.services.mozilla.com/*' => Http::response('', 410)]);
        $this->cheque('received', 1, 2500);
        $this->artisan('billtrix:notify');

        Http::assertSent(fn ($r) => str_starts_with($r->url(), 'https://fcm.googleapis.com/') && $r->header('Content-Encoding')[0] === 'aes128gcm'
            && str_starts_with($r->header('Authorization')[0], 'vapid t=') && str_contains($r->header('Authorization')[0], 'k='.$pub) && strlen($r->body()) > 86);
        $this->assertSame(['https://fcm.googleapis.com/fcm/send/live'], PushSubscription::pluck('endpoint')->all(), 'a 410 removes the dead subscription');

        $this->deleteJson('/push-subscriptions', ['endpoint' => 'https://fcm.googleapis.com/fcm/send/live'])->assertOk();
        $this->assertSame(0, PushSubscription::count());
    }
}
