<?php

namespace App\Services;

use App\Models\Account;
use App\Models\Invoice;
use App\Models\JournalLine;
use App\Models\Party;
use App\Models\Product;
use App\Models\StockBalance;
use App\Models\StockMovement;
use App\Support\Tenant;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Read-only queries behind the financial and inventory reports. Everything is aggregated in SQL. */
class ReportService
{
    /** Debit-minus-credit per account, optionally limited to a date range. */
    public function accountTotals(?string $from, ?string $to): Collection
    {
        return JournalLine::query()
            ->when($from, fn ($q) => $q->whereDate('date', '>=', $from))
            ->when($to, fn ($q) => $q->whereDate('date', '<=', $to))
            ->selectRaw('account_id, SUM(debit) as dr, SUM(credit) as cr')
            ->groupBy('account_id')
            ->get()
            ->keyBy('account_id');
    }

    public function trialBalance(string $asOf): array
    {
        $totals = $this->accountTotals(null, $asOf);
        $rows = Account::postable()->orderBy('code')->get()
            ->map(function (Account $a) use ($totals) {
                $t = $totals->get($a->id);
                $net = round((float) ($t->dr ?? 0) - (float) ($t->cr ?? 0), 2);

                return (object) ['account' => $a, 'debit' => max($net, 0), 'credit' => max(-$net, 0)];
            })
            ->filter(fn ($r) => $r->debit > 0 || $r->credit > 0)
            ->values();

        return ['rows' => $rows, 'debit' => round($rows->sum('debit'), 2), 'credit' => round($rows->sum('credit'), 2)];
    }

    /** Income and expense grouped under their parent heading. */
    public function profitLoss(string $from, string $to): array
    {
        $totals = $this->accountTotals($from, $to);
        $accounts = Account::with('parent')->whereIn('type', ['income', 'expense'])->where('is_group', false)->orderBy('code')->get();

        $section = function (string $type) use ($accounts, $totals) {
            return $accounts->where('type', $type)
                ->map(function (Account $a) use ($totals, $type) {
                    $t = $totals->get($a->id);
                    $net = (float) ($t->dr ?? 0) - (float) ($t->cr ?? 0);

                    return (object) ['account' => $a, 'amount' => round($type === 'income' ? -$net : $net, 2), 'group' => $a->parent?->name];
                })
                ->filter(fn ($r) => abs($r->amount) >= 0.005)
                ->values();
        };

        $income = $section('income');
        $expense = $section('expense');
        $cogs = $expense->filter(fn ($r) => in_array($r->account->system_key, ['cogs', 'stock_adjustment', 'freight_inward'], true));
        $opex = $expense->reject(fn ($r) => $cogs->contains($r));

        $revenue = round($income->sum('amount'), 2);
        $gross = round($revenue - $cogs->sum('amount'), 2);

        return [
            'income' => $income, 'cogs' => $cogs, 'expenses' => $opex,
            'revenue' => $revenue,
            'cogs_total' => round($cogs->sum('amount'), 2),
            'gross' => $gross,
            'expense_total' => round($opex->sum('amount'), 2),
            'net' => round($gross - $opex->sum('amount'), 2),
        ];
    }

    /**
     * The period to compare a P&L with: the previous period of the same length (whole months move by
     * whole months), the same period last year, or a custom range. Returns [from, to] or null.
     */
    public static function comparisonRange(string $from, string $to, ?string $mode, ?string $customFrom = null, ?string $customTo = null): ?array
    {
        $f = \Illuminate\Support\Carbon::parse($from)->startOfDay();
        $t = \Illuminate\Support\Carbon::parse($to)->startOfDay();

        return match ($mode) {
            'previous' => $f->isSameDay($f->copy()->startOfMonth()) && $t->isSameDay($t->copy()->endOfMonth()->startOfDay())
                ? [$f->copy()->subMonthsNoOverflow(max((int) round($f->diffInMonths($t->copy()->addDay())), 1))->toDateString(), $f->copy()->subDay()->toDateString()]
                : [$f->copy()->subDays((int) $f->diffInDays($t) + 1)->toDateString(), $f->copy()->subDay()->toDateString()],
            'last_year' => [$f->copy()->subYearNoOverflow()->toDateString(), $t->copy()->subYearNoOverflow()->toDateString()],
            'custom' => $customFrom && $customTo ? [min($customFrom, $customTo), max($customFrom, $customTo)] : null,
            default => null,
        };
    }

    /** Two P&Ls side by side, account by account, with the difference in rupees and percent. */
    public function profitLossCompare(string $from, string $to, string $cFrom, string $cTo): array
    {
        $a = $this->profitLoss($from, $to);
        $b = $this->profitLoss($cFrom, $cTo);
        $diff = fn (float $x, float $y) => ['current' => $x, 'compare' => $y, 'diff' => round($x - $y, 2), 'pct' => abs($y) >= 0.005 ? round(($x - $y) / abs($y) * 100, 1) : null];

        $merge = function (string $section) use ($a, $b, $diff) {
            $rows = collect();
            foreach ([$a[$section], $b[$section]] as $i => $list) {
                foreach ($list as $r) {
                    $row = $rows->get($r->account->id) ?? (object) ['account' => $r->account, 'current' => 0.0, 'compare' => 0.0];
                    $row->{$i === 0 ? 'current' : 'compare'} = (float) $r->amount;
                    $rows->put($r->account->id, $row);
                }
            }

            return $rows->sortBy(fn ($r) => $r->account->code)->map(fn ($r) => (object) (['account' => $r->account] + $diff($r->current, $r->compare)))->values();
        };

        return [
            'income' => $merge('income'), 'cogs' => $merge('cogs'), 'expenses' => $merge('expenses'),
            'totals' => collect(['revenue', 'cogs_total', 'gross', 'expense_total', 'net'])->mapWithKeys(fn ($k) => [$k => (object) $diff((float) $a[$k], (float) $b[$k])]),
        ];
    }

    public function balanceSheet(string $asOf): array
    {
        $totals = $this->accountTotals(null, $asOf);
        $accounts = Account::with('parent')->whereIn('type', ['asset', 'liability', 'equity'])->where('is_group', false)->orderBy('code')->get();

        $section = fn (string $type) => $accounts->where('type', $type)
            ->map(function (Account $a) use ($totals, $type) {
                $t = $totals->get($a->id);
                $net = (float) ($t->dr ?? 0) - (float) ($t->cr ?? 0);

                return (object) ['account' => $a, 'amount' => round($type === 'asset' ? $net : -$net, 2), 'group' => $a->parent?->name];
            })
            ->filter(fn ($r) => abs($r->amount) >= 0.005)->values();

        // Profit not yet closed to retained earnings.
        $pl = Account::whereIn('type', ['income', 'expense'])->pluck('id');
        $profit = round(-$totals->toBase()->only($pl->all())->sum(fn ($t) => (float) $t->dr - (float) $t->cr), 2);

        $assets = $section('asset');
        $liabilities = $section('liability');
        $equity = $section('equity');

        return [
            'assets' => $assets, 'liabilities' => $liabilities, 'equity' => $equity, 'profit' => $profit,
            'asset_total' => round($assets->sum('amount'), 2),
            'liability_total' => round($liabilities->sum('amount'), 2),
            'equity_total' => round($equity->sum('amount') + $profit, 2),
        ];
    }

    /** Account or party ledger with opening balance and running balance. */
    public function ledger(?Account $account, ?Party $party, string $from, string $to): array
    {
        $scope = fn ($q) => $q
            ->when($account, fn ($q) => $q->where('account_id', $account->id))
            ->when($party, fn ($q) => $q->where('party_id', $party->id));

        $opening = (float) $scope(JournalLine::query())->whereDate('date', '<', $from)->selectRaw('COALESCE(SUM(debit) - SUM(credit), 0) as b')->value('b');

        $lines = $scope(JournalLine::query())
            ->with(['entry:id,number,type,source_type,source_id,narration,reference', 'account:id,code,name'])
            ->whereDate('date', '>=', $from)->whereDate('date', '<=', $to)
            ->orderBy('date')->orderBy('journal_entry_id')->orderBy('id')
            ->get();

        $running = $opening;
        foreach ($lines as $l) {
            $running = round($running + (float) $l->debit - (float) $l->credit, 2);
            $l->running = $running;
        }

        return [
            'opening' => round($opening, 2),
            'lines' => $lines,
            'debit' => round($lines->sum('debit'), 2),
            'credit' => round($lines->sum('credit'), 2),
            'closing' => round($running, 2),
        ];
    }

    /** Outstanding invoices bucketed by age. $side: receivable | payable */
    public function aging(string $side, string $asOf): Collection
    {
        $types = $side === 'receivable' ? ['sale', 'purchase_return'] : ['purchase', 'sale_return'];
        $invoices = Invoice::with('party:id,name,phone')
            ->whereIn('type', $types)->whereDate('date', '<=', $asOf)->outstanding()
            ->get(['id', 'party_id', 'type', 'number', 'date', 'due_date', 'total', 'paid_amount']);

        $balances = JournalLine::whereNotNull('party_id')->whereDate('date', '<=', $asOf)
            ->selectRaw('party_id, SUM(debit) - SUM(credit) as bal')->groupBy('party_id')->pluck('bal', 'party_id');

        return $invoices->groupBy('party_id')->map(function ($rows) use ($asOf, $balances) {
            $b = ['current' => 0, 'd30' => 0, 'd60' => 0, 'd90' => 0, 'over' => 0];
            foreach ($rows as $inv) {
                $days = $inv->date->diffInDays(\Illuminate\Support\Carbon::parse($asOf));
                $key = match (true) {
                    $days <= 15 => 'current', $days <= 30 => 'd30', $days <= 60 => 'd60', $days <= 90 => 'd90', default => 'over'
                };
                $b[$key] += $inv->balance;
            }

            return (object) ($b + [
                'party' => $rows->first()->party,
                'total' => round(array_sum($b), 2),
                'ledger' => round((float) ($balances[$rows->first()->party_id] ?? 0), 2),
                'count' => $rows->count(),
            ]);
        })->sortByDesc('total')->values();
    }

    /**
     * Stock on hand and its value: one row per product, or one row per variation
     * for products with variations (each valued at its own average cost).
     */
    public function stock(?int $warehouseId, ?int $categoryId, bool $onlyInStock): Collection
    {
        $qty = StockBalance::query()
            ->when($warehouseId, fn ($q) => $q->where('warehouse_id', $warehouseId))
            ->selectRaw('product_id, variant_id, SUM(quantity) as qty')->groupBy('product_id', 'variant_id')->get()
            ->mapWithKeys(fn ($r) => [$r->product_id.'-'.$r->variant_id => (float) $r->qty]);

        return Product::with(['unit:id,short_name', 'category:id,name', 'variants'])
            ->where('track_stock', true)
            ->when($categoryId, fn ($q) => $q->where('category_id', $categoryId))
            ->orderBy('name')
            ->get(['id', 'name', 'sku', 'unit_id', 'category_id', 'avg_cost', 'sale_price', 'reorder_level', 'has_variants'])
            ->flatMap(function (Product $p) use ($qty) {
                if (! $p->has_variants) {
                    $p->variant_id = null;
                    $p->qty = round((float) ($qty[$p->id.'-0'] ?? 0), 4);

                    return [$p];
                }

                return $p->variants->map(function ($v) use ($p, $qty) {
                    $v->setRelation('product', $p);
                    $row = new Product;
                    $row->forceFill(['id' => $p->id, 'name' => $p->name.' — '.$v->name, 'sku' => $v->sku, 'unit_id' => $p->unit_id, 'category_id' => $p->category_id,
                        'avg_cost' => $v->avg_cost, 'sale_price' => $v->salePrice(), 'reorder_level' => $v->reorderLevel()]);
                    $row->setRelation('unit', $p->unit)->setRelation('category', $p->category);
                    $row->variant_id = $v->id;
                    $row->qty = round((float) ($qty[$p->id.'-'.$v->id] ?? 0), 4);

                    return ($v->is_active || $row->qty != 0) ? $row : null;
                })->filter()->all();
            })
            ->when($onlyInStock, fn ($rows) => $rows->filter(fn ($r) => $r->qty != 0))
            ->map(function ($p) {
                $p->value = round($p->qty * (float) $p->avg_cost, 2);
                $p->retail_value = round($p->qty * (float) $p->sale_price, 2);

                return $p;
            })->values();
    }

    public function stockMovement(Product $product, ?int $warehouseId, string $from, string $to, ?int $variantId = null): array
    {
        $scope = fn ($q) => $q->where('product_id', $product->id)->when($warehouseId, fn ($q) => $q->where('warehouse_id', $warehouseId))
            ->when($variantId, fn ($q) => $q->where('variant_id', $variantId));
        $opening = (float) $scope(StockMovement::query())->whereDate('date', '<', $from)->sum('quantity');
        $rows = $scope(StockMovement::query())->with(['warehouse:id,name', 'source', 'variant:id,name'])
            ->whereDate('date', '>=', $from)->whereDate('date', '<=', $to)
            ->orderBy('date')->orderBy('id')->get();

        $running = $opening;
        foreach ($rows as $r) {
            $running += (float) $r->quantity;
            $r->running = round($running, 4);
        }

        return ['opening' => round($opening, 4), 'rows' => $rows, 'closing' => round($running, 4)];
    }

    public function productSales(string $from, string $to, ?int $categoryId): Collection
    {
        $sign = "CASE WHEN invoices.type = 'sale' THEN 1 ELSE -1 END";

        return DB::table('invoice_items')
            ->join('invoices', 'invoices.id', '=', 'invoice_items.invoice_id')
            ->join('products', 'products.id', '=', 'invoice_items.product_id')
            ->join('units', 'units.id', '=', 'products.unit_id')
            ->leftJoin('product_variants', 'product_variants.id', '=', 'invoice_items.variant_id')
            ->where('invoices.business_id', Tenant::idOrFail())
            ->whereIn('invoices.type', ['sale', 'sale_return'])
            ->whereDate('invoices.date', '>=', $from)->whereDate('invoices.date', '<=', $to)
            ->when($categoryId, fn ($q) => $q->where('products.category_id', $categoryId))
            ->groupBy('products.id', 'products.name', 'product_variants.id', 'product_variants.name', 'units.short_name')
            ->selectRaw("products.id, products.name, product_variants.name as variant_name, units.short_name as unit,
                SUM({$sign} * invoice_items.base_quantity) as qty,
                SUM({$sign} * (invoice_items.amount - invoice_items.tax_amount)) as revenue,
                SUM({$sign} * invoice_items.base_quantity * invoice_items.unit_cost) as cost")
            ->orderByDesc('revenue')
            ->get()
            ->map(function ($r) {
                $r->name = $r->variant_name ? $r->name.' — '.$r->variant_name : $r->name;
                $r->profit = round($r->revenue - $r->cost, 2);
                $r->margin = $r->revenue > 0 ? round($r->profit / $r->revenue * 100, 1) : 0;

                return $r;
            });
    }

    /** Variations at or below their reorder level, shaped like products for the dashboard list. */
    private function lowVariants(int $limit): Collection
    {
        return $this->stock(null, null, false)->filter(fn ($r) => $r->variant_id && (float) $r->reorder_level > 0 && $r->qty <= (float) $r->reorder_level)
            ->take($limit)->values();
    }

    /**
     * Post-dated cheques for the dashboard:
     *  - due this week: open cheques dated up to 6 days ahead (overdue ones included), received and issued;
     *  - balance needed: issued cheques due in 7 and 30 days per bank account, next to its balance.
     */
    public function chequeWidgets(): array
    {
        $weekEnd = now()->addDays(6)->toDateString();
        $due = \App\Models\Cheque::open()->with('party:id,name')->whereDate('cheque_date', '<=', $weekEnd)->orderBy('cheque_date')->get();

        $issued = \App\Models\Cheque::open()->where('direction', 'issued')->whereDate('cheque_date', '<=', now()->addDays(30)->toDateString())->get();
        $balances = JournalLine::whereIn('account_id', $issued->pluck('bank_account_id')->filter()->unique())
            ->selectRaw('account_id, COALESCE(SUM(debit) - SUM(credit), 0) as b')->groupBy('account_id')->pluck('b', 'account_id');
        $names = Account::whereIn('id', $issued->pluck('bank_account_id')->filter())->pluck('name', 'id');
        $in7 = now()->addDays(7)->toDateString();

        $needs = $issued->groupBy(fn ($c) => (int) $c->bank_account_id)->map(function ($rows, $accountId) use ($balances, $names, $in7) {
            $balance = $accountId ? round((float) ($balances[$accountId] ?? 0), 2) : null;
            $due7 = round($rows->filter(fn ($c) => $c->cheque_date->toDateString() <= $in7)->sum('amount'), 2);
            $due30 = round($rows->sum('amount'), 2);

            return (object) ['account_id' => $accountId ?: null, 'name' => $names[$accountId] ?? __('Bank not chosen'), 'balance' => $balance,
                'due7' => $due7, 'due30' => $due30, 'short7' => $balance !== null && $due7 > $balance + 0.004, 'short30' => $balance !== null && $due30 > $balance + 0.004];
        })->sortBy('name')->values();

        return [
            'week_end' => $weekEnd,
            'received' => $due->where('direction', 'received')->values(),
            'issued' => $due->where('direction', 'issued')->values(),
            'needs' => $needs,
        ];
    }

    /** Sales and gross profit per branch (all branches, whatever the page is filtered to). */
    public function branchSummary(): Collection
    {
        $today = now()->toDateString();
        $monthStart = now()->startOfMonth()->toDateString();
        $signed = fn (string $expr) => "SUM(CASE WHEN type='sale' THEN {$expr} ELSE -({$expr}) END)";

        $rows = \App\Support\BranchScope::without(fn () => Invoice::whereIn('type', ['sale', 'sale_return'])->whereDate('date', '>=', $monthStart)->whereDate('date', '<=', $today)
            ->selectRaw('branch_id, '.$signed('total').' as month, '.$signed('total - tax_total - wht_amount - service_fee - cost_total').' as profit')
            ->groupBy('branch_id')->get()->keyBy('branch_id'));
        $todays = \App\Support\BranchScope::without(fn () => Invoice::whereIn('type', ['sale', 'sale_return'])->whereDate('date', $today)
            ->selectRaw('branch_id, '.$signed('total').' as t')->groupBy('branch_id')->pluck('t', 'branch_id'));

        return \App\Models\Branch::withoutGlobalScope('branch')->where('is_active', true)->orderBy('name')->get(['id', 'name'])
            ->map(fn ($b) => (object) [
                'id' => $b->id, 'name' => $b->name,
                'today' => round((float) ($todays[$b->id] ?? 0), 2),
                'month' => round((float) ($rows[$b->id]->month ?? 0), 2),
                'profit' => round((float) ($rows[$b->id]->profit ?? 0), 2),
            ]);
    }

    /** Headline numbers for the dashboard. */
    public function dashboard(): array
    {
        $today = now()->toDateString();
        $monthStart = now()->startOfMonth()->toDateString();

        $sum = fn (string $type, string $from, string $to) => (float) Invoice::where('type', $type)->whereDate('date', '>=', $from)->whereDate('date', '<=', $to)->sum('total');
        $cashIds = Account::cashOrBank()->pluck('id');
        $bal = fn (string $key) => (float) JournalLine::where('account_id', Account::system($key)->id)->selectRaw('COALESCE(SUM(debit) - SUM(credit),0) as b')->value('b');

        $trend = Invoice::whereIn('type', ['sale', 'sale_return'])
            ->whereDate('date', '>=', now()->subDays(29)->toDateString())
            ->selectRaw("date, SUM(CASE WHEN type='sale' THEN total ELSE -total END) as total")
            ->groupBy('date')->pluck('total', 'date')
            ->mapWithKeys(fn ($v, $k) => [substr((string) $k, 0, 10) => (float) $v]);

        $days = collect(range(29, 0))->mapWithKeys(fn ($i) => [now()->subDays($i)->toDateString() => 0.0])->merge($trend);

        $profit = fn (string $from, string $to) => (float) Invoice::whereIn('type', ['sale', 'sale_return'])->whereDate('date', '>=', $from)->whereDate('date', '<=', $to)
            ->selectRaw("SUM(CASE WHEN type='sale' THEN (total - tax_total - wht_amount - service_fee - cost_total) ELSE -(total - tax_total - wht_amount - service_fee - cost_total) END) as p")->value('p');
        $monthProfit = $profit($monthStart, $today);
        // Last month over the same days (1st to today's date), so a half month isn't compared with a whole one.
        $prevStart = now()->subMonthNoOverflow()->startOfMonth();
        $prevEnd = $prevStart->copy()->addDays(now()->day - 1)->min($prevStart->copy()->endOfMonth())->toDateString();
        $prevStart = $prevStart->toDateString();

        return [
            'sales_today' => $sum('sale', $today, $today) - $sum('sale_return', $today, $today),
            'sales_month' => $sum('sale', $monthStart, $today) - $sum('sale_return', $monthStart, $today),
            'purchases_month' => $sum('purchase', $monthStart, $today) - $sum('purchase_return', $monthStart, $today),
            'gross_profit_month' => round((float) $monthProfit, 2),
            'sales_prev' => $sum('sale', $prevStart, $prevEnd) - $sum('sale_return', $prevStart, $prevEnd),
            'gross_profit_prev' => round($profit($prevStart, $prevEnd), 2),
            'cash' => (float) JournalLine::whereIn('account_id', $cashIds)->selectRaw('COALESCE(SUM(debit) - SUM(credit),0) as b')->value('b'),
            'receivable' => $bal('receivable'),
            'payable' => -$bal('payable'),
            'stock_value' => $bal('inventory'),
            'trend' => $days,
            'low_stock' => Product::with('unit:id,short_name')->where('track_stock', true)->where('is_active', true)->where('reorder_level', '>', 0)
                ->where('has_variants', false)
                ->withSum('balances as qty', 'quantity')
                ->whereRaw('COALESCE((SELECT SUM(quantity) FROM stock_balances WHERE stock_balances.product_id = products.id), 0) <= products.reorder_level')
                ->orderBy('name')->limit(8)->get(['id', 'name', 'unit_id', 'reorder_level'])
                ->concat($this->lowVariants(8)),
            'recent' => Invoice::with('party:id,name')->whereIn('type', ['sale', 'purchase'])->latest('id')->limit(8)->get(),
            'top_debtors' => Party::customers()->addSelect(['balance' => JournalLine::selectRaw('COALESCE(SUM(debit) - SUM(credit),0)')->whereColumn('party_id', 'parties.id')])
                ->orderByDesc('balance')->limit(5)->get()->filter(fn ($p) => $p->balance > 0),
        ];
    }
}
