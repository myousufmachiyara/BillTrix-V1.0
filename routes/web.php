<?php

use App\Http\Controllers\Accounting\AccountController;
use App\Http\Controllers\Accounting\PartyController;
use App\Http\Controllers\Accounting\PartyPriceController;
use App\Http\Controllers\Accounting\VoucherController;
use App\Http\Controllers\Auth\AuthController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DemoController;
use App\Http\Controllers\DemoLeadController;
use App\Http\Controllers\Inventory\ProductController;
use App\Http\Controllers\Inventory\StockAdjustmentController;
use App\Http\Controllers\Inventory\StockTransferController;
use App\Http\Controllers\Reports\ReportController;
use App\Http\Controllers\Settings\BranchController;
use App\Http\Controllers\Settings\BusinessController;
use App\Http\Controllers\Settings\MasterDataController;
use App\Http\Controllers\Settings\RoleController;
use App\Http\Controllers\Settings\UserController;
use App\Http\Controllers\Trade\CashSessionController;
use App\Http\Controllers\Trade\DeliveryController;
use App\Http\Controllers\Trade\InvoiceController;
use App\Http\Controllers\Trade\OrderController;
use App\Http\Controllers\Trade\PosController;
use Illuminate\Support\Facades\Route;

// ── Guest ──────────────────────────────────────────────────────────────
Route::middleware('guest')->group(function () {
    Route::get('login', [AuthController::class, 'showLogin'])->name('login');
    Route::post('login', [AuthController::class, 'login'])->middleware('throttle:10,1');
    // Staff / owner sign-in on its own address (on the public demo, /login is the visitor form).
    Route::get('admin', [AuthController::class, 'showStaffLogin'])->name('admin.login');
    Route::get('register', [AuthController::class, 'showRegister'])->name('register');
    Route::post('register', [AuthController::class, 'register'])->middleware('throttle:5,1');
    // Public demo (BILLTRIX_DEMO_MODE): /demo?utm_source=… remembers the source, the form signs the visitor in.
    Route::get('demo', [DemoController::class, 'enter'])->name('demo.enter');
    Route::post('demo/start', [DemoController::class, 'start'])->name('demo.start')->middleware('throttle:10,1');
});

// ── Signed in ──────────────────────────────────────────────────────────
Route::middleware(['auth', 'tenant'])->group(function () {
    Route::post('logout', [AuthController::class, 'logout'])->name('logout');
    Route::put('my-password', [AuthController::class, 'changePassword'])->name('password.change');
    Route::put('my-language', [AuthController::class, 'setLocale'])->name('locale.change');

    Route::get('/', [DashboardController::class, 'index'])->name('dashboard');

    // Notifications (the bell) and phone push
    Route::get('notifications', [\App\Http\Controllers\NotificationController::class, 'index'])->name('notifications.index');
    Route::get('notifications/{id}/open', [\App\Http\Controllers\NotificationController::class, 'open'])->name('notifications.open');
    Route::post('notifications/read-all', [\App\Http\Controllers\NotificationController::class, 'readAll'])->name('notifications.read-all');
    Route::post('push-subscriptions', [\App\Http\Controllers\NotificationController::class, 'subscribe'])->name('push.subscribe')->middleware('throttle:20,1');
    Route::delete('push-subscriptions', [\App\Http\Controllers\NotificationController::class, 'unsubscribe'])->name('push.unsubscribe');

    Route::middleware('can:manage-leads')->group(function () {
        Route::get('demo-leads', [DemoLeadController::class, 'index'])->name('demo-leads.index');
        Route::get('demo-leads/export', [DemoLeadController::class, 'export'])->name('demo-leads.export');
        Route::put('demo-leads/{lead}', [DemoLeadController::class, 'update'])->name('demo-leads.update');
    });

    // Settings
    Route::prefix('settings')->name('settings.')->group(function () {
        Route::get('business', [BusinessController::class, 'edit'])->name('business');
        Route::put('business', [BusinessController::class, 'update']);
        Route::resource('branches', BranchController::class)->except(['show', 'create', 'edit']);
        Route::post('branches/{branch}/warehouses', [BranchController::class, 'storeWarehouse'])->name('warehouses.store');
        Route::put('warehouses/{warehouse}', [BranchController::class, 'updateWarehouse'])->name('warehouses.update');
        Route::resource('users', UserController::class)->except(['show']);
        Route::delete('users/{user}/tokens/{token}', [UserController::class, 'revokeToken'])->name('users.tokens.destroy');
        Route::resource('roles', RoleController::class)->except(['show']);
        Route::get('audit', [\App\Http\Controllers\Settings\AuditController::class, 'index'])->name('audit');
        Route::get('backup', [\App\Http\Controllers\Settings\BackupController::class, 'index'])->name('backup');
        Route::get('backup/download', [\App\Http\Controllers\Settings\BackupController::class, 'download'])->name('backup.download');
        Route::post('backup/restore', [\App\Http\Controllers\Settings\BackupController::class, 'upload'])->name('backup.upload')->middleware('throttle:10,1');
        Route::get('backup/restore/{token}', [\App\Http\Controllers\Settings\BackupController::class, 'confirm'])->name('backup.restore');
        Route::post('backup/restore/{token}', [\App\Http\Controllers\Settings\BackupController::class, 'restore'])->middleware('throttle:5,1');
        Route::get('backup/points/{name}', [\App\Http\Controllers\Settings\BackupController::class, 'point'])->name('backup.point');
    });

    // Spreadsheet import (Import Center)
    Route::get('imports', [\App\Http\Controllers\Settings\ImportController::class, 'index'])->name('imports.index');
    Route::prefix('imports/{importType}')->whereIn('importType', array_keys(\App\Imports\ImportRegistry::all()))->name('imports.')
        ->controller(\App\Http\Controllers\Settings\ImportController::class)->group(function () {
            Route::get('/', 'show')->name('show');
            Route::get('template', 'template')->name('template');
            Route::post('/', 'check')->name('check')->middleware('throttle:20,1');
            Route::post('run', 'run')->name('run');
            Route::delete('/', 'discard')->name('discard');
        });

    // Simple lookup lists: units, categories, price levels, tax rates.
    Route::get('masters/{master}', [MasterDataController::class, 'index'])->name('masters.index');
    Route::post('masters/{master}', [MasterDataController::class, 'store'])->name('masters.store');
    Route::put('masters/{master}/{id}', [MasterDataController::class, 'update'])->name('masters.update');
    Route::delete('masters/{master}/{id}', [MasterDataController::class, 'destroy'])->name('masters.destroy');

    // Accounting
    Route::resource('accounts', AccountController::class)->except(['show']);
    Route::get('parties/lookup', [PartyController::class, 'lookup'])->name('parties.lookup');
    Route::get('parties/{party}/open-invoices', [PartyController::class, 'openInvoices'])->name('parties.open-invoices');
    Route::resource('parties', PartyController::class);
    Route::post('parties/{party}/prices', [PartyPriceController::class, 'store'])->name('parties.prices.store')->middleware('feature:customer_prices');
    Route::delete('parties/{party}/prices/{price}', [PartyPriceController::class, 'destroy'])->name('parties.prices.destroy')->middleware('feature:customer_prices');

    Route::prefix('vouchers/{voucherType}')->whereIn('voucherType', ['receipt', 'payment', 'journal', 'contra'])
        ->name('vouchers.')->controller(VoucherController::class)->group(function () {
            Route::get('/', 'index')->name('index');
            Route::get('create', 'create')->name('create');
            Route::post('/', 'store')->name('store');
            Route::get('{entry}', 'show')->name('show');
            Route::get('{entry}/edit', 'edit')->name('edit');
            Route::put('{entry}', 'update')->name('update');
            Route::delete('{entry}', 'destroy')->name('destroy');
        });

    // Sale invoices made offline (queued on the device, sent when back online)
    Route::get('offline/sales/catalog', [\App\Http\Controllers\Trade\OfflineSaleController::class, 'catalog'])->name('offline-sales.catalog');
    Route::post('offline/sales', [\App\Http\Controllers\Trade\OfflineSaleController::class, 'store'])->name('offline-sales.store')->middleware('throttle:120,1');

    // Shopify (several stores per business)
    Route::middleware('feature:shopify')->prefix('settings/shopify')->name('shopify.')->controller(\App\Http\Controllers\Settings\ShopifyController::class)->group(function () {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'store')->name('store')->middleware('throttle:10,1');
        Route::get('{shopify}', 'show')->name('show');
        Route::put('{shopify}', 'update')->name('update');
        Route::delete('{shopify}', 'destroy')->name('destroy');
        Route::post('{shopify}/orders/{order}/retry', 'retry')->name('retry');
        Route::post('{shopify}/{action}', 'action')->name('action')->whereIn('action', ['import-products', 'push-products', 'push-stock', 'push-prices', 'import-orders']);
    });

    // Offers, discount vouchers and gift vouchers
    Route::middleware('feature:promotions')->group(function () {
        Route::resource('promotions', \App\Http\Controllers\Trade\PromotionController::class)->except(['show']);
        Route::resource('voucher-codes', \App\Http\Controllers\Trade\CouponController::class)->except(['edit'])
            ->parameters(['voucher-codes' => 'coupon'])->names('coupons');
    });

    // Production: recipes and production runs
    Route::middleware('feature:production')->group(function () {
        Route::resource('recipes', \App\Http\Controllers\Inventory\RecipeController::class)->except(['show']);
        Route::resource('production', \App\Http\Controllers\Inventory\ProductionController::class)->only(['index', 'create', 'store', 'show', 'destroy']);
    });

    // Extra purchase expenses (landed cost)
    Route::resource('purchase-expenses', \App\Http\Controllers\Trade\LandedCostController::class)->only(['index', 'create', 'store', 'show', 'destroy'])
        ->parameters(['purchase-expenses' => 'landedCost'])->names('landed-costs');

    // Day-end closing
    Route::get('books/close', [\App\Http\Controllers\Accounting\BooksController::class, 'index'])->name('books.index');
    Route::post('books/close', [\App\Http\Controllers\Accounting\BooksController::class, 'close'])->name('books.close');
    Route::post('books/reopen', [\App\Http\Controllers\Accounting\BooksController::class, 'reopen'])->name('books.reopen');

    // Post-dated cheques
    Route::middleware('feature:pdc')->group(function () {
        Route::post('cheques/{cheque}/{action}', [\App\Http\Controllers\Accounting\ChequeController::class, 'action'])
            ->whereIn('action', ['deposit', 'clear', 'bounce', 'cancel', 'return'])->name('cheques.action');
        Route::resource('cheques', \App\Http\Controllers\Accounting\ChequeController::class);
    });

    // Inventory
    Route::get('products/lookup', [ProductController::class, 'lookup'])->name('products.lookup');
    Route::get('labels', [\App\Http\Controllers\Inventory\LabelController::class, 'index'])->name('labels.index');
    Route::post('labels/print', [\App\Http\Controllers\Inventory\LabelController::class, 'print'])->name('labels.print');
    Route::middleware('feature:variants')->group(function () {
        Route::resource('attributes', \App\Http\Controllers\Inventory\AttributeController::class)->only(['index', 'store', 'update', 'destroy'])
            ->parameters(['attributes' => 'attribute']);
    });
    Route::resource('products', ProductController::class);
    Route::resource('stock-adjustments', StockAdjustmentController::class)->only(['index', 'create', 'store', 'show', 'destroy']);
    Route::resource('stock-transfers', StockTransferController::class)->only(['index', 'create', 'store', 'show', 'destroy'])
        ->middleware('feature:multi_warehouse');

    // Sales, purchases and returns share one controller.
    Route::prefix('{doc}')->whereIn('doc', array_keys(InvoiceController::DOCS))
        ->name('invoices.')->controller(InvoiceController::class)->group(function () {
            Route::get('/', 'index')->name('index');
            Route::get('create', 'create')->name('create');
            Route::post('/', 'store')->name('store');
            Route::get('{invoice}', 'show')->name('show')->whereNumber('invoice');
            Route::get('{invoice}/edit', 'edit')->name('edit')->whereNumber('invoice');
            Route::put('{invoice}', 'update')->name('update')->whereNumber('invoice');
            Route::delete('{invoice}', 'destroy')->name('destroy')->whereNumber('invoice');
            Route::get('{invoice}/print', 'print')->name('print')->whereNumber('invoice');
        });

    // Quotations, sales orders, purchase orders
    Route::prefix('{orderDoc}')->whereIn('orderDoc', array_keys(OrderController::DOCS))
        ->name('orders.')->controller(OrderController::class)->group(function () {
            Route::get('/', 'index')->name('index');
            Route::get('create', 'create')->name('create');
            Route::post('/', 'store')->name('store');
            Route::get('{order}', 'show')->name('show')->whereNumber('order');
            Route::get('{order}/edit', 'edit')->name('edit')->whereNumber('order');
            Route::put('{order}', 'update')->name('update')->whereNumber('order');
            Route::delete('{order}', 'destroy')->name('destroy')->whereNumber('order');
            Route::put('{order}/cancel', 'cancel')->name('cancel')->whereNumber('order');
            Route::get('{order}/print', 'print')->name('print')->whereNumber('order');
        });

    // Delivery challans
    Route::middleware('feature:delivery_challans')->group(function () {
        Route::get('deliveries/{delivery}/print', [DeliveryController::class, 'print'])->name('deliveries.print');
        Route::resource('deliveries', DeliveryController::class);
    });

    // FBR reporting
    Route::get('fbr', [\App\Http\Controllers\Trade\FbrController::class, 'index'])->name('fbr.index');
    Route::post('fbr/retry-all', [\App\Http\Controllers\Trade\FbrController::class, 'retryAll'])->name('fbr.retry-all');
    Route::post('fbr/{invoice}/retry', [\App\Http\Controllers\Trade\FbrController::class, 'retry'])->name('fbr.retry');

    // Point of sale and register shifts
    Route::middleware('feature:pos')->group(function () {
        Route::get('pos', [PosController::class, 'index'])->name('pos');
        Route::post('pos', [PosController::class, 'store'])->name('pos.store');
        Route::get('pos/recent', [PosController::class, 'recent'])->name('pos.recent');
        Route::get('pos/catalog', [PosController::class, 'catalog'])->name('pos.catalog');
        Route::get('pos/coupon', [PosController::class, 'coupon'])->name('pos.coupon')->middleware('throttle:60,1');
        Route::get('cash-sessions', [CashSessionController::class, 'index'])->name('cash-sessions.index');
        Route::post('cash-sessions', [CashSessionController::class, 'store'])->name('cash-sessions.store');
        Route::get('cash-sessions/{cashSession}', [CashSessionController::class, 'show'])->name('cash-sessions.show');
        Route::get('cash-sessions/{cashSession}/close', [CashSessionController::class, 'closeForm'])->name('cash-sessions.close');
        Route::put('cash-sessions/{cashSession}/close', [CashSessionController::class, 'close']);
        Route::get('cash-sessions/{cashSession}/print', [CashSessionController::class, 'print'])->name('cash-sessions.print');
    });

    // Reports
    Route::prefix('reports')->name('reports.')->controller(ReportController::class)->group(function () {
        Route::get('/', 'index')->name('index');
        Route::get('trial-balance', 'trialBalance')->name('trial-balance');
        Route::get('profit-loss', 'profitLoss')->name('profit-loss');
        Route::get('balance-sheet', 'balanceSheet')->name('balance-sheet');
        Route::get('ledger', 'ledger')->name('ledger');
        Route::get('party-statement', 'partyStatement')->name('party-statement');
        Route::get('aging', 'aging')->name('aging');
        Route::get('day-book', 'dayBook')->name('day-book');
        Route::get('cash-book', 'cashBook')->name('cash-book');
        Route::get('stock', 'stock')->name('stock');
        Route::get('stock-movement', 'stockMovement')->name('stock-movement');
        Route::get('low-stock', 'lowStock')->name('low-stock');
        Route::get('register', 'register')->name('register');
        Route::get('product-sales', 'productSales')->name('product-sales');
        Route::get('withholding', 'withholding')->name('withholding');
        Route::get('expiry', 'expiry')->name('expiry');
        Route::get('pdc-register', 'pdcRegister')->name('pdc-register')->middleware('feature:pdc');
    });
});
