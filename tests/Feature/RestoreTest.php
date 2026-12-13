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
