<?php

namespace Tests\Feature;

use App\Services\InvoiceService;
use App\Services\ReportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProfitLossCompareTest extends TestCase
{
    use RefreshDatabase;

    public function test_comparison_ranges(): void
    {
        $this->assertSame(['2026-11-01', '2026-11-30'], ReportService::comparisonRange('2026-12-01', '2026-12-31', 'previous'));
        $this->assertSame(['2026-07-01', '2026-09-30'], ReportService::comparisonRange('2026-10-01', '2026-12-31', 'previous'), 'a quarter → the quarter before');
        $this->assertSame(['2026-02-01', '2026-02-28'], ReportService::comparisonRange('2026-03-01', '2026-03-31', 'previous'));
        $this->assertSame(['2026-11-24', '2026-11-30'], ReportService::comparisonRange('2026-12-01', '2026-12-07', 'previous'), '7 days → the 7 days before');
        $this->assertSame(['2025-12-01', '2025-12-07'], ReportService::comparisonRange('2026-12-01', '2026-12-07', 'last_year'));
        $this->assertSame(['2026-01-01', '2026-01-31'], ReportService::comparisonRange('2026-12-01', '2026-12-31', 'custom', '2026-01-31', '2026-01-01'));
        $this->assertNull(ReportService::comparisonRange('2026-12-01', '2026-12-31', null));
    }

    public function test_this_month_vs_last_month_matches_the_two_single_reports(): void
    {
        $this->travelTo('2026-12-20 10:00');
        $this->setUpBusiness('wholesale');
        $p = $this->product(['track_stock' => false, 'purchase_price' => 60]);
        $customer = $this->party('customer');
        $sell = fn ($date, $price) => app(InvoiceService::class)->save('sale', ['date' => $date, 'party_id' => $customer->id, 'warehouse_id' => $this->warehouse->id,
            'items' => [['product_id' => $p->id, 'unit_id' => $p->unit_id, 'quantity' => 1, 'price' => $price]], 'paid_amount' => $price]);
        $sell('2026-11-05', 1000);
        $sell('2026-11-25', 500);
        $sell('2026-12-03', 2000);
        app(\App\Services\VoucherService::class)->save('payment', ['date' => '2026-12-10', 'cash_account_id' => \App\Models\Account::system('cash')->id,
            'counter_account_id' => \App\Models\Account::where('name', 'Rent')->value('id'), 'amount' => 300]);

        $dec = $this->get('/reports/profit-loss?from=2026-12-01&to=2026-12-31')->assertOk();
        $nov = $this->get('/reports/profit-loss?from=2026-11-01&to=2026-11-30')->assertOk();
        $both = $this->get('/reports/profit-loss?from=2026-12-01&to=2026-12-31&compare=previous')->assertOk()
            ->assertSee('01 Nov 2026 – 30 Nov 2026')->assertSee('Difference');

        $t = $both->viewData('compare')['totals'];
        foreach (['revenue', 'gross', 'expense_total', 'net'] as $k) {
            $this->assertEquals($dec->viewData($k), $t[$k]->current, "current {$k}");
            $this->assertEquals($nov->viewData($k), $t[$k]->compare, "previous {$k}");
        }
        $this->assertEquals(500, $t['revenue']->diff);
        $this->assertEquals(33.3, $t['revenue']->pct);
        $rent = $both->viewData('compare')['expenses']->firstWhere('account.name', 'Rent');
        $this->assertEquals([300.0, 0.0, null], [$rent->current, $rent->compare, $rent->pct], 'an account in only one period still shows');

        $this->get('/reports/profit-loss?from=2026-12-01&to=2026-12-31&compare=previous&export=xlsx')->assertOk();
        $this->get('/reports/profit-loss?from=2026-12-01&to=2026-12-31&compare=last_year')->assertOk();

        // Dashboard: this month (1–20 Dec) against 1–20 Nov.
        $stats = $this->get('/')->assertOk()->assertSee('vs last month')->viewData('stats');
        $this->assertEquals([2000.0, 1000.0], [$stats['sales_month'], $stats['sales_prev']]);
    }
}
