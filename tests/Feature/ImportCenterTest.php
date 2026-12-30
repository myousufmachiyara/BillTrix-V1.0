<?php

namespace Tests\Feature;

use App\Imports\ImportRegistry;
use App\Models\Account;
use App\Models\Category;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\Party;
use App\Models\PartyPrice;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\StockMovement;
use App\Models\Unit;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\StockService;
use App\Support\Importing;
use App\Support\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Tests\TestCase;

class ImportCenterTest extends TestCase
{
    use RefreshDatabase;

    private function file(string $type, array $rows, ?array $headings = null): UploadedFile
    {
        $book = new \PhpOffice\PhpSpreadsheet\Spreadsheet;
        $book->getActiveSheet()->fromArray([$headings ?? ImportRegistry::get($type)->headings(), ...$rows]);
        $path = sys_get_temp_dir().'/bt-'.Str::random(8).'.xlsx';
        (new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($book))->save($path);

        return new UploadedFile($path, $type.'.xlsx', null, null, true);
    }

    /** Uploads and checks; returns the check result. */
    private function check(string $type, array $rows, ?string $date = null): ?array
    {
        $this->post("/imports/{$type}", ['file' => $this->file($type, $rows), 'date' => $date ?? now()->toDateString()])->assertRedirect("/imports/{$type}");

        return session("import.{$type}.result");
    }

    /** Uploads, checks and imports; fails the test with the row errors if the file isn't clean. */
    private function import(string $type, array $rows, ?string $date = null): array
    {
        $r = $this->check($type, $rows, $date);
        $this->assertTrue($r['ok'], 'Import errors: '.json_encode($r['errors']));
        $this->post("/imports/{$type}/run", ['token' => session("import.{$type}.token")])->assertSessionHas('success');

        return $r;
    }

    /** Builds a row from [heading => value] so tests don't depend on column order. */
    private function row(string $type, array $values): array
    {
        $keys = ImportRegistry::get($type)->keys();

        return array_map(fn ($k) => $values[$k] ?? '', $keys);
    }

    public function test_every_template_downloads_with_instructions_and_headings_that_read_back(): void
    {
        $this->setUpBusiness('wholesale', ['variants' => true, 'batches' => true, 'multi_warehouse' => true, 'multi_unit' => true, 'customer_prices' => true, 'price_levels' => true, 'production' => true]);
        $this->get('/imports')->assertOk()->assertSee('Opening stock')->assertSee('Purchase bills');
        foreach (ImportRegistry::all() as $key => $importer) {
            foreach ($importer->headings() as $i => $h) {
                $this->assertSame($importer->keys()[$i], Importing::key($h), "$key: $h");
            }
            $res = $this->get("/imports/{$key}/template")->assertOk()->assertDownload();
            $path = sys_get_temp_dir().'/tpl-'.$key.'.xlsx';
            file_put_contents($path, $res->streamedContent());
            $book = \PhpOffice\PhpSpreadsheet\IOFactory::load($path);
            $this->assertSame('Data', $book->getSheet(0)->getTitle());
            $this->assertNotNull($book->getSheetByName('Instructions'), $key);
            $this->assertSame([], app(\App\Services\SpreadsheetService::class)->read($path), "$key: the Data sheet starts empty");
            $this->get("/imports/{$key}")->assertOk()->assertSee($importer->headings()[0]);
            foreach ($importer->examples() as $ex) {
                $this->assertCount(count($importer->columns()), $ex, "$key example width");
            }
        }
    }

    public function test_chart_of_accounts_with_heads_and_sub_heads_in_any_order(): void
    {
        $this->setUpBusiness();
        $r = $this->import('accounts', [
            ['5301', 'Office Rent', 'expense', '53', 'no', '', ''],
            ['53', 'Admin Expenses', 'expense', '5', 'yes', '', ''],
            ['110202', 'Meezan Current', 'asset', '1102', 'no', 'bank', ''],
            ['4101', 'Sales — Shop', 'income', '', '', '', ''],
        ]);
        $this->assertSame([3, 1], [$r['created'], $r['updated']]);
        $rent = Account::where('code', '5301')->first();
        $this->assertSame('53', $rent->parent->code);
        $this->assertSame('5', $rent->parent->parent->code);
        $this->assertSame('bank', Account::where('code', '110202')->value('subtype'));
        $this->assertSame('Sales — Shop', Account::system('sales')->fresh()->name);

        $bad = $this->check('accounts', [
            ['6001', 'X', 'cost', '', '', '', ''],          // bad type
            ['6002', 'Y', 'expense', '99', '', '', ''],     // missing parent
            ['6003', 'Z', 'income', '53', '', '', ''],      // type differs from parent
            ['6004', 'W', 'expense', '5301', '', '', ''],   // parent is a ledger account
            ['1101', 'Cash', 'liability', '', '', '', ''],  // built-in type can't change
            ['6005', 'Q', 'expense', '', 'maybe', '', ''],
            ['6005', 'Q', 'expense', '', '', '', ''],
        ]);
        $this->assertFalse($bad['ok']);
        $this->assertEqualsCanonicalizing([2, 3, 4, 5, 6, 7, 8], array_keys($bad['errors']));
        $this->assertNull(Account::where('code', '6004')->first(), 'nothing from a bad file is saved');
    }

    public function test_units_categories_and_warehouses(): void
    {
        $this->setUpBusiness('wholesale', ['multi_warehouse' => true]);
        $this->import('units', [['Yard', 'yd', 'yes'], ['Piece', 'pcs', 'no']]);
        $this->assertTrue(Unit::where('short_name', 'yd')->value('allow_decimal'));

        $r = $this->import('categories', [['Garments', 'Lawn'], ['garments', 'Khaddar'], ['Grocery', '']]);
        $this->assertSame(4, $r['created']);
        $this->assertSame(2, Category::where('name', 'Garments')->first()->children()->count());

        $this->import('warehouses', [['Main Branch', 'Godown 2', 'yes']]);
        $this->assertSame('Godown 2', Warehouse::where('is_default', true)->value('name'));
        $this->assertFalse($this->check('warehouses', [['Nowhere', 'X', '']])['ok']);
    }

    public function test_products_with_categories_opening_stock_and_updates(): void
    {
        $this->setUpBusiness();
        $date = now()->subDays(3)->toDateString();
        $r = $this->import('products', [
            $this->row('products', ['name' => 'Lawn Suit', 'sku' => 'LS-1', 'barcode' => '0001234', 'category' => 'Garments', 'subcategory' => 'Lawn', 'unit' => 'pcs', 'purchase_price' => 2000, 'sale_price' => 3200, 'opening_qty' => 12]),
            $this->row('products', ['name' => 'Stitching', 'sku' => 'SRV-1', 'unit' => 'pcs', 'sale_price' => 800, 'track_stock' => 'no', 'opening_qty' => 5]),
        ], $date);
        $this->assertSame(2, $r['created']);
        $suit = Product::where('sku', 'LS-1')->first();
        $this->assertSame('0001234', $suit->barcode, 'leading zeros kept');
        $this->assertSame('Lawn', $suit->category->name);
        $this->assertSame('Garments', $suit->category->parent->name);
        $this->assertEquals(12, app(StockService::class)->onHand($suit->id));
        $this->assertSame($date, StockMovement::where('product_id', $suit->id)->first()->date->toDateString());
        $this->assertFalse(Product::where('sku', 'SRV-1')->value('track_stock'));
        $this->assertSame(0, StockMovement::where('product_id', Product::where('sku', 'SRV-1')->value('id'))->count());

        // Update by SKU: prices change, stock is not added again.
        $r = $this->import('products', [$this->row('products', ['name' => 'Lawn Suit 3pc', 'sku' => 'LS-1', 'unit' => 'pcs', 'sale_price' => 3500, 'opening_qty' => 99])]);
        $this->assertSame([0, 1], [$r['created'], $r['updated']]);
        $this->assertEquals(3500, $suit->fresh()->sale_price);
        $this->assertEquals(12, app(StockService::class)->onHand($suit->id));

        $bad = $this->check('products', [
            $this->row('products', ['name' => 'A', 'sku' => 'X1', 'unit' => 'crates']),
            $this->row('products', ['name' => 'B', 'sku' => 'X2', 'unit' => 'pcs', 'barcode' => '0001234']),   // barcode taken
            $this->row('products', ['name' => 'C', 'sku' => 'X3', 'unit' => 'pcs', 'sale_price' => 'abc']),
            $this->row('products', ['name' => 'D', 'sku' => 'X3', 'unit' => 'pcs']),                              // SKU twice
            $this->row('products', ['name' => '', 'sku' => 'X5', 'unit' => 'pcs']),
            $this->row('products', ['name' => 'Fine', 'sku' => 'X6', 'unit' => 'pcs']),
        ]);
        $this->assertEqualsCanonicalizing([2, 3, 4, 5, 6], array_keys($bad['errors']));
        $this->assertNull(Product::where('sku', 'X6')->first(), 'the clean row is not saved either');
    }

    public function test_variations_create_a_product_update_prices_and_open_stock(): void
    {
        $this->setUpBusiness('retail', ['variants' => true]);
        $row = fn ($size, $colour, $qty, $price = 1850) => $this->row('variants', ['product_sku' => 'KRT-1', 'product_name' => 'Kurta', 'category' => 'Garments', 'option_1' => 'Size', 'value_1' => $size,
            'option_2' => 'Colour', 'value_2' => $colour, 'purchase_price' => 1200, 'sale_price' => $price, 'opening_qty' => $qty]);
        $r = $this->import('variants', [$row('S', 'Red', 6), $row('M', 'Red', 10), $row('M', 'Blue', 0)]);
        $this->assertSame(3, $r['created']);
        $p = Product::where('sku', 'KRT-1')->first();
        $this->assertTrue($p->has_variants);
        $this->assertSame(3, $p->variants()->count());
        $m = ProductVariant::where('name', 'M / Red')->first();
        $this->assertSame('KRT-1-M-RED', $m->sku);
        $this->assertEquals(10, app(StockService::class)->onHand($p->id, null, $m->id));

        // Again: same values update the price; a new colour is added; nothing else is touched.
        $r = $this->import('variants', [$row('M', 'red', 50, 1999), $row('L', 'Green', 2)]);
        $this->assertSame([1, 1], [$r['created'], $r['updated']]);
        $this->assertEquals(1999, $m->fresh()->sale_price);
        $this->assertEquals(10, app(StockService::class)->onHand($p->id, null, $m->id), 'opening stock only for new variations');
        $this->assertSame(4, $p->variants()->where('is_active', true)->count());

        // A plain product with stock can't be split.
        $plain = $this->product(['sku' => 'PLAIN']);
        app(\App\Services\StockDocumentService::class)->adjust(['warehouse_id' => $this->warehouse->id, 'date' => now()->toDateString(), 'type' => 'opening', 'items' => [['product_id' => $plain->id, 'quantity' => 3, 'unit_cost' => 1]]]);
        $bad = $this->check('variants', [$this->row('variants', ['product_sku' => 'PLAIN', 'option_1' => 'Size', 'value_1' => 'S'])]);
        $this->assertStringContainsString('without variations', $bad['errors'][2][0]);
    }

    public function test_variations_and_other_standard_imports_follow_the_plan_and_switches(): void
    {
        $this->setUpBusiness('retail');
        $this->get('/imports/variants')->assertNotFound();      // switched off
        $b = Tenant::business();
        $b->update(['plan' => 'basic', 'settings' => array_merge($b->settings ?? [], ['variants' => true])]);
        Tenant::set($b->fresh());
        $this->get('/imports/variants')->assertForbidden();     // not on Basic
        $this->get('/imports')->assertOk()->assertSee('Standard');
    }

    public function test_packings_and_customer_prices(): void
    {
        $this->setUpBusiness('wholesale', ['multi_unit' => true, 'customer_prices' => true]);
        $p = $this->product(['sku' => 'OIL-1']);
        $c = $this->party('customer', ['code' => 'C-1']);
        $this->import('packings', [['OIL-1', 'ctn', 12, '8964', 1100, '']]);
        $this->assertEquals(12, $p->units()->first()->factor);
        $this->assertFalse($this->check('packings', [['OIL-1', 'pcs', 12, '', '', '']])['ok']);

        $this->import('customer-prices', [['C-1', 'OIL-1', 95], [$c->name, '8964', 94]]);
        $this->assertEquals(94, PartyPrice::where('party_id', $c->id)->value('price'));
        $this->assertSame(1, PartyPrice::count());
    }

    public function test_parties_with_udhaar_on_the_opening_date(): void
    {
        $this->setUpBusiness();
        $date = now()->subDays(10)->toDateString();
        $this->import('parties', [
            $this->row('parties', ['type' => 'customer', 'name' => 'Madina Store', 'code' => 'C-9', 'city' => 'Karachi', 'province' => 'sindh', 'filer' => 'yes', 'credit_limit' => 50000, 'opening_balance' => 1200]),
            $this->row('parties', ['type' => 'supplier', 'name' => 'Unity Foods', 'opening_balance' => -3000]),
        ], $date);
        $madina = Party::where('code', 'C-9')->first();
        $this->assertEquals(1200, $madina->balance());
        $this->assertSame('Sindh', $madina->province);
        $this->assertTrue($madina->is_filer);
        $this->assertEquals(-3000, Party::where('name', 'Unity Foods')->first()->balance());
        $this->assertSame($date, JournalEntry::where('source_id', $madina->id)->where('source_type', 'party')->first()->date->toDateString());

        $bad = $this->check('parties', [$this->row('parties', ['type' => 'client', 'name' => 'X']), $this->row('parties', ['type' => 'customer', 'name' => 'Y', 'email' => 'nope', 'province' => 'Dubai'])]);
        $this->assertEqualsCanonicalizing([2, 3], array_keys($bad['errors']));
    }

    public function test_opening_balances_balance_through_opening_equity(): void
    {
        $this->setUpBusiness();
        $r = $this->import('opening-balances', [['1101', 85000, '', 'Cash'], ['110201', 412000, '', ''], ['2201', '', 250000, 'Loan']]);
        $this->assertSame(3, $r['created']);
        $this->assertStringContainsString('247,000.00 Cr', implode(' ', $r['notes']));
        $je = JournalEntry::where('type', 'opening')->latest('id')->first();
        $this->assertEquals(497000, $je->amount);
        $this->assertEquals(247000, $je->lines()->where('account_id', Account::system('opening_equity')->id)->value('credit'));

        $bad = $this->check('opening-balances', [['1103', 100, '', ''], ['1104', 100, '', ''], ['11', 100, '', ''], ['9999', 1, '', ''], ['1101', '', '', '']]);
        $this->assertEqualsCanonicalizing([2, 3, 4, 5, 6], array_keys($bad['errors']));
        $this->assertStringContainsString('Customers & suppliers', $bad['errors'][2][0]);
    }

    public function test_opening_stock_by_sku_barcode_variation_and_batch(): void
    {
        $this->setUpBusiness('retail', ['variants' => true, 'batches' => true, 'multi_warehouse' => true]);
        $godown = Warehouse::create(['branch_id' => $this->warehouse->branch_id, 'name' => 'Godown']);
        $a = $this->product(['sku' => 'A1', 'barcode' => '555']);
        $med = $this->product(['sku' => 'MED', 'track_batches' => true]);
        $this->import('variants', [$this->row('variants', ['product_sku' => 'TS', 'product_name' => 'T-Shirt', 'option_1' => 'Size', 'value_1' => 'M'])]);
        $v = ProductVariant::first();

        $this->import('opening-stock', [
            $this->row('opening-stock', ['sku' => 'A1', 'quantity' => 10, 'unit_cost' => 50]),
            $this->row('opening-stock', ['sku' => '555', 'warehouse' => 'Godown', 'quantity' => 4]),
            $this->row('opening-stock', ['sku' => $v->sku, 'quantity' => 7, 'unit_cost' => 300]),
            $this->row('opening-stock', ['sku' => 'MED', 'quantity' => 20, 'unit_cost' => 9, 'batch_no' => 'B1', 'expiry_date' => '31-12-2027']),
            $this->row('opening-stock', ['sku' => 'MED', 'quantity' => 5, 'unit_cost' => 9, 'batch_no' => 'B2', 'expiry_date' => '30/06/2027']),
        ]);
        $stock = app(StockService::class);
        $this->assertEquals(10, $stock->onHand($a->id, $this->warehouse->id));
        $this->assertEquals(4, $stock->onHand($a->id, $godown->id));
        $this->assertEquals(7, $stock->onHand($v->product_id, null, $v->id));
        $this->assertEquals(['B1' => 20.0, 'B2' => 5.0], $stock->batchStock($med->id)->pluck('quantity', 'batch_no')->map(fn ($q) => (float) $q)->all());
        $this->assertSame('2027-06-30', \App\Models\Batch::where('batch_no', 'B2')->first()->expiry_date->toDateString());

        $bad = $this->check('opening-stock', [
            $this->row('opening-stock', ['sku' => 'TS', 'quantity' => 1]),          // has variations
            $this->row('opening-stock', ['sku' => 'MED', 'quantity' => 1]),         // batch missing
            $this->row('opening-stock', ['sku' => 'NOPE', 'quantity' => 1]),
            $this->row('opening-stock', ['sku' => 'A1', 'quantity' => -1]),
            $this->row('opening-stock', ['sku' => 'A1', 'quantity' => 1, 'warehouse' => 'Mars']),
        ]);
        $this->assertEqualsCanonicalizing([2, 3, 4, 5, 6], array_keys($bad['errors']));
    }

    public function test_purchase_bills_create_new_designs_and_suppliers(): void
    {
        $this->setUpBusiness();
        $existing = $this->product(['sku' => 'OLD-1', 'purchase_price' => 100]);
        $row = fn (array $v) => $this->row('purchases', $v + ['bill_no' => 'INV-77', 'date' => now()->subDays(2)->format('d-m-Y'), 'supplier' => 'Al-Karim Textiles']);
        $r = $this->import('purchases', [
            $row(['sku' => 'DSN-1', 'product_name' => 'Design 2201', 'category' => 'Garments', 'quantity' => 40, 'rate' => 2450, 'sale_price' => 3950, 'freight' => 1000, 'paid' => 50000, 'paid_from' => 'cash']),
            $row(['product_name' => 'Design 2202', 'quantity' => 25, 'rate' => 2600]),
            $row(['sku' => 'OLD-1', 'quantity' => 10, 'rate' => 100, 'discount' => 10]),
            $this->row('purchases', ['bill_no' => 'INV-78', 'date' => now()->subDay()->toDateString(), 'supplier' => 'Al-Karim Textiles', 'sku' => 'DSN-1', 'quantity' => 5, 'rate' => 2450]),
        ]);
        $this->assertSame(2, $r['created']);
        $this->assertContains('New supplier: Al-Karim Textiles', $r['notes']);
        $supplier = Party::where('name', 'Al-Karim Textiles')->first();
        $bill = Invoice::where('reference', 'INV-77')->first();
        $this->assertSame(3, $bill->items()->count());
        $this->assertEquals(98000 + 65000 + 900 + 1000, $bill->total);
        $this->assertEquals(50000, $bill->paid_amount);
        $design = Product::where('sku', 'DSN-1')->first();
        $this->assertEquals(3950, $design->sale_price);
        $this->assertEquals(45, app(StockService::class)->onHand($design->id));
        $this->assertEquals(1, Product::where('name', 'Design 2202')->count());
        $this->assertEquals(-($bill->total - 50000 + 12250), $supplier->balance());

        // The same file again is refused, and nothing doubles.
        $again = $this->check('purchases', [$row(['sku' => 'OLD-1', 'quantity' => 1, 'rate' => 1])]);
        $this->assertStringContainsString('already in BillTrix', $again['errors'][2][0]);

        $bad = $this->check('purchases', [
            $this->row('purchases', ['bill_no' => 'B9', 'date' => '31-02-2026', 'supplier' => 'S', 'sku' => 'OLD-1', 'quantity' => 1, 'rate' => 1]),
            $this->row('purchases', ['bill_no' => 'B10', 'date' => now()->toDateString(), 'supplier' => 'S', 'sku' => 'NEW-SKU', 'quantity' => 1, 'rate' => 1]),
            $this->row('purchases', ['bill_no' => 'B11', 'date' => now()->toDateString(), 'supplier' => 'S', 'sku' => 'OLD-1', 'quantity' => 1, 'rate' => 1, 'paid_from' => '5201']),
        ]);
        $this->assertEqualsCanonicalizing([2, 3, 4], array_keys($bad['errors']));
    }

    public function test_sale_invoices_post_stock_and_udhaar_without_fbr(): void
    {
        $this->setUpBusiness('retail', ['pos_shifts' => false]);
        $b = Tenant::business();
        $b->update(['settings' => array_merge($b->settings, ['fbr_mode' => 'pos'])]);
        Tenant::set($b->fresh());
        \Illuminate\Support\Facades\Http::fake();
        $p = $this->product(['sku' => 'OIL', 'sale_price' => 585]);
        app(\App\Services\StockDocumentService::class)->adjust(['warehouse_id' => $this->warehouse->id, 'date' => now()->subDays(9)->toDateString(), 'type' => 'opening', 'items' => [['product_id' => $p->id, 'quantity' => 100, 'unit_cost' => 500]]]);
        $c = $this->party('customer', ['code' => 'C-1']);

        $this->import('sales', [
            $this->row('sales', ['invoice_no' => '1045', 'date' => now()->subDays(5)->toDateString(), 'customer' => 'C-1', 'sku' => 'OIL', 'quantity' => 6, 'rate' => 585, 'received' => 1000]),
            $this->row('sales', ['invoice_no' => '1046', 'date' => now()->subDays(4)->toDateString(), 'sku' => 'OIL', 'quantity' => 2, 'rate' => 585, 'received' => 1170]),
        ]);
        $this->assertEquals(92, app(StockService::class)->onHand($p->id));
        $this->assertEquals(3510 - 1000, $c->balance());
        $this->assertNull(Invoice::where('reference', '1045')->value('fbr_status'));
        \Illuminate\Support\Facades\Http::assertNothingSent();

        $bad = $this->check('sales', [
            $this->row('sales', ['invoice_no' => '1050', 'date' => now()->toDateString(), 'customer' => 'Nobody', 'sku' => 'OIL', 'quantity' => 1, 'rate' => 585]),
            $this->row('sales', ['invoice_no' => '1051', 'date' => now()->toDateString(), 'sku' => 'MISSING', 'quantity' => 1, 'rate' => 1]),
            $this->row('sales', ['invoice_no' => '1052', 'date' => now()->toDateString(), 'sku' => 'OIL', 'quantity' => 500, 'rate' => 585, 'received' => 292500]),
            $this->row('sales', ['invoice_no' => '1053', 'date' => now()->addDay()->toDateString(), 'sku' => 'OIL', 'quantity' => 1, 'rate' => 585]),
        ]);
        $this->assertEqualsCanonicalizing([2, 3, 4, 5], array_keys($bad['errors']));
    }

    public function test_closed_books_and_permissions_are_respected(): void
    {
        $this->setUpBusiness();
        $b = Tenant::business();
        $b->update(['settings' => array_merge($b->settings ?? [], ['closed_through' => now()->subDay()->toDateString()])]);
        Tenant::set($b->fresh());
        $r = $this->check('opening-balances', [['1101', 100, '', '']], now()->subDays(3)->toDateString());
        $this->assertFalse($r['ok']);
        $this->assertStringContainsString('closed', $r['errors'][0][0]);
        $this->assertSame(0, JournalEntry::count());

        $cashier = User::create(['name' => 'C', 'email' => 'c@t.pk', 'password' => 'secret123', 'branch_id' => $this->owner->branch_id]);
        $cashier->assignRole('Cashier');
        $this->actingAs($cashier)->get('/imports')->assertForbidden();
        $this->actingAs($cashier)->get('/imports/products/template')->assertForbidden();
        $accountant = User::create(['name' => 'A', 'email' => 'a@t.pk', 'password' => 'secret123', 'branch_id' => $this->owner->branch_id]);
        $accountant->assignRole('Accountant');
        $this->actingAs($accountant)->get('/imports')->assertOk()->assertSee('Opening balances')->assertDontSee('Purchase bills');
        $this->actingAs($accountant)->get('/imports/purchases')->assertForbidden();
    }

    public function test_a_file_that_changed_since_the_check_is_not_half_imported(): void
    {
        $this->setUpBusiness();
        $r = $this->check('products', [$this->row('products', ['name' => 'Soap', 'sku' => 'S1', 'unit' => 'pcs']), $this->row('products', ['name' => 'Rice', 'sku' => 'R1', 'unit' => 'kg'])]);
        $this->assertTrue($r['ok']);
        $this->assertSame(0, Product::count(), 'the check saves nothing');
        $token = session('import.products.token');
        Product::create(['name' => 'Other', 'sku' => 'X', 'barcode' => null, 'unit_id' => Unit::first()->id]);
        Unit::where('short_name', 'kg')->first()->delete();   // someone removed a unit in between
        $this->post('/imports/products/run', ['token' => $token])->assertSessionHas('error');
        $this->assertSame(1, Product::count());
        $this->post('/imports/products/run', ['token' => 'wrong'])->assertNotFound();
    }

    public function test_recipes(): void
    {
        $this->setUpBusiness('wholesale', ['production' => true]);
        $this->product(['sku' => 'LS-3PC']);
        $this->product(['sku' => 'FAB']);
        $this->product(['sku' => 'THR']);
        $r = $this->import('recipes', [['Suit', 'LS-3PC', 1, 400, 'FAB', 4.5], ['Suit', 'LS-3PC', 1, 400, 'THR', 2]]);
        $this->assertSame(1, $r['created']);
        $recipe = \App\Models\Recipe::with('items')->first();
        $this->assertEquals(400, $recipe->labour_cost);
        $this->assertSame(2, $recipe->items->count());
        $r = $this->import('recipes', [['suit', 'LS-3PC', 2, 0, 'FAB', 9]]);
        $this->assertSame([0, 1], [$r['created'], $r['updated']]);
        $this->assertSame(1, $recipe->fresh()->items()->count());
        $bad = $this->check('recipes', [['X', 'LS-3PC', 1, 0, 'LS-3PC', 1], ['Y', 'NOPE', 1, 0, 'FAB', 1]]);
        $this->assertEqualsCanonicalizing([2, 3], array_keys($bad['errors']));
    }

    public function test_bad_files(): void
    {
        $this->setUpBusiness();
        $this->post('/imports/products', ['file' => $this->file('products', [], ['Name', 'Unit']), 'date' => now()->toDateString()])->assertSessionHas('error');
        $r = $this->check('products', []);
        $this->assertNull($r);
        $missing = $this->post('/imports/products', ['file' => $this->file('products', [['Soap']], ['Name']), 'date' => now()->toDateString()]);
        $this->assertStringContainsString('missing', session('import.products.result')['errors'][1][0]);
        $txt = UploadedFile::fake()->createWithContent('x.pdf', '%PDF');
        $this->post('/imports/products', ['file' => $txt, 'date' => now()->toDateString()])->assertSessionHasErrors('file');
        $this->assertSame(0, Product::count());
    }
}
