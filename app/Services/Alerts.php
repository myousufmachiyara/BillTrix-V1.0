<?php

namespace App\Services;

use App\Models\Account;
use App\Models\Cheque;
use App\Models\Invoice;
use App\Models\JournalLine;
use App\Models\Party;
use App\Models\PushSubscription;
use App\Models\User;
use App\Notifications\Alert;
use App\Support\Tenant;
use Illuminate\Support\Collection;

/**
 * Who hears about what. Daily checks run from `billtrix:notify` (09:00); cleared/bounced cheques and
 * credit-limit overrides are sent straight away. The same alert for the same record goes out once a day at most.
 */
class Alerts
{
    /** Per-business switches (Settings → Notifications), all on unless turned off. */
    public const TYPES = [
        'cheque_received_due' => 'Received cheque due',
        'cheque_issued_due' => 'Issued cheque due',
        'bank_short' => 'Bank balance short for issued cheques',
        'cheque_status' => 'Cheque cleared or bounced',
        'low_stock' => 'Low stock',
        'batch_expiring' => 'Batches expiring in 30 days',
        'credit_limit' => 'Credit limit exceeded (override used)',
    ];

    public function __construct(private WebPush $push) {}

    /** All daily checks for the current business. Returns how many alerts were sent. */
    public function daily(): int
    {
        $business = Tenant::business();
        $sent = 0;
        if ($business->feature('pdc')) {
            $sent += $this->chequesDue('received');
            $sent += $this->chequesDue('issued');
            $sent += $this->bankShort();
        }
        $sent += $this->lowStock();
        if ($business->feature('batches')) {
            $sent += $this->batchesExpiring();
        }

        return $sent;
    }

    /** Received: 1 day before and on the date. Issued: 3 days before and on the date (both adjustable). */
    public function chequesDue(string $direction): int
    {
        $kind = "cheque_{$direction}_due";
        if (! $this->on($kind)) {
            return 0;
        }
        $before = (int) Tenant::business()->setting("notify_{$direction}_days", $direction === 'received' ? 1 : 3);
        $dates = array_unique([now()->toDateString(), now()->addDays(max($before, 0))->toDateString()]);
        $cheques = Cheque::open()->with(['party:id,name', 'bankAccount:id,name'])->where('direction', $direction)
            ->where(fn ($q) => collect($dates)->each(fn ($d) => $q->orWhereDate('cheque_date', $d)))->get();
        if ($cheques->isEmpty()) {
            return 0;
        }

        $users = $direction === 'received'
            ? $this->usersWithPermission('cheques.view')->merge($this->usersWithRoles(['Owner', 'Accountant']))
            : $this->usersWithRoles(['Owner', 'Accountant']);
        $balances = $this->bankBalances($cheques->pluck('bank_account_id')->filter()->unique());

        $sent = 0;
        foreach ($cheques as $c) {
            $today = $c->cheque_date->isToday();
            $body = $direction === 'received'
                ? [':amount from :party · :bank #:no', ['amount' => money($c->amount), 'party' => $c->party->name, 'bank' => $c->bank_name, 'no' => $c->cheque_no]]
                : [':amount to :party · :bank #:no. Needed in :account (balance :balance).', ['amount' => money($c->amount), 'party' => $c->party->name,
                    'bank' => $c->bank_name, 'no' => $c->cheque_no, 'account' => $c->bankAccount?->name ?? '~your bank account',
                    'balance' => $c->bank_account_id ? money($balances[$c->bank_account_id] ?? 0) : '—']];
            $sent += $this->send($users, new Alert($kind,
                [$direction === 'received' ? ($today ? 'Received cheque due today' : 'Received cheque due on :date') : ($today ? 'Issued cheque due today' : 'Issued cheque due on :date'),
                    ['date' => $c->cheque_date->format('d M')]],
                $body, route('cheques.show', $c, false), "{$kind}:{$c->id}"));
        }

        return $sent;
    }

    /** Issued cheques due in the next 7 days are more than the bank account holds. */
    public function bankShort(): int
    {
        if (! $this->on('bank_short')) {
            return 0;
        }
        $due = Cheque::open()->where('direction', 'issued')->whereNotNull('bank_account_id')
            ->whereDate('cheque_date', '<=', now()->addDays(7)->toDateString())
            ->selectRaw('bank_account_id, SUM(amount) as amount, COUNT(*) as n')->groupBy('bank_account_id')->get();
        $balances = $this->bankBalances($due->pluck('bank_account_id'));
        $names = Account::whereIn('id', $due->pluck('bank_account_id'))->pluck('name', 'id');
        $owners = $this->usersWithRoles(['Owner']);

        $sent = 0;
        foreach ($due as $d) {
            $balance = (float) ($balances[$d->bank_account_id] ?? 0);
            if ((float) $d->amount <= $balance + 0.004) {
                continue;
            }
            $sent += $this->send($owners, new Alert('bank_short', ['Bank balance short in :account', ['account' => $names[$d->bank_account_id] ?? '']],
                [':n issued cheques of :due are due in 7 days; the balance is :balance. Short by :short.', ['n' => $d->n, 'due' => money($d->amount),
                    'balance' => money($balance), 'short' => money((float) $d->amount - $balance)]],
                route('reports.pdc-register', ['direction' => 'issued', 'status' => 'open', 'to' => now()->addDays(7)->toDateString()], false), "bank_short:{$d->bank_account_id}"));
        }

        return $sent;
    }

    /** Items that went below their reorder level since the last check (stock went out in the last day). */
    public function lowStock(): int
    {
        if (! $this->on('low_stock')) {
            return 0;
        }
        $moved = \App\Models\StockMovement::where('quantity', '<', 0)->where('created_at', '>=', now()->subDay())
            ->get(['product_id', 'variant_id'])->map(fn ($m) => $m->product_id.'-'.($m->variant_id ?? 0))->unique()->flip();
        if ($moved->isEmpty()) {
            return 0;
        }
        $low = app(ReportService::class)->stock(null, null, false)
            ->filter(fn ($r) => (float) $r->reorder_level > 0 && $r->qty <= (float) $r->reorder_level && $moved->has($r->id.'-'.($r->variant_id ?? 0)))
            ->values();
        if ($low->isEmpty()) {
            return 0;
        }
        $names = $low->take(5)->map(fn ($r) => $r->name)->implode(', ').($low->count() > 5 ? ' …' : '');

        return $this->send($this->usersWithRoles(['Owner', 'Manager', 'Storekeeper']), new Alert('low_stock',
            [':n items went below their reorder level', ['n' => $low->count()]], [':items', ['items' => $names]],
            route('reports.low-stock', [], false), 'low_stock'));
    }

    public function batchesExpiring(): int
    {
        if (! $this->on('batch_expiring')) {
            return 0;
        }
        $rows = \App\Models\BatchStock::query()->join('batches', 'batches.id', '=', 'batch_stocks.batch_id')
            ->join('products', 'products.id', '=', 'batches.product_id')
            ->where('batches.business_id', Tenant::idOrFail())->where('batch_stocks.quantity', '>', 0)
            ->whereNotNull('batches.expiry_date')->whereDate('batches.expiry_date', '<=', now()->addDays(30)->toDateString())
            ->whereDate('batches.expiry_date', '>=', now()->toDateString())
            ->orderBy('batches.expiry_date')->get(['products.name', 'batches.batch_no', 'batches.expiry_date']);
        if ($rows->isEmpty()) {
            return 0;
        }
        $first = $rows->first();

        return $this->send($this->usersWithRoles(['Owner', 'Manager']), new Alert('batch_expiring',
            [':n batches expire in the next 30 days', ['n' => $rows->unique(fn ($r) => $r->batch_no.$r->name)->count()]],
            ['First: :name, batch :batch, on :date', ['name' => $first->name, 'batch' => $first->batch_no, 'date' => \Carbon\Carbon::parse($first->expiry_date)->format('d M')]],
            route('reports.expiry', ['days' => 30], false), 'batch_expiring'));
    }

    /** Straight away when a cheque clears or bounces: the owner and whoever entered it. */
    public function chequeStatusChanged(Cheque $cheque): int
    {
        if (! $this->on('cheque_status') || ! in_array($cheque->status, ['cleared', 'bounced'], true)) {
            return 0;
        }
        $cheque->loadMissing('party:id,name');
        $users = $this->usersWithRoles(['Owner'])->merge(User::whereKey($cheque->created_by)->where('is_active', true)->get());

        return $this->send($users, new Alert('cheque_status',
            [$cheque->status === 'cleared' ? 'Cheque cleared: :party' : 'Cheque bounced: :party', ['party' => $cheque->party->name]],
            [':amount · :bank #:no', ['amount' => money($cheque->amount), 'bank' => $cheque->bank_name, 'no' => $cheque->cheque_no]],
            route('cheques.show', $cheque, false), "cheque_status:{$cheque->id}:{$cheque->status}", $cheque->status === 'cleared' ? 'success' : 'danger'));
    }

    /** A user with permission sold over a customer's credit limit. */
    public function creditLimitOverride(Invoice $invoice, Party $party, float $limit, float $balanceAfter): int
    {
        if (! $this->on('credit_limit')) {
            return 0;
        }
        $owners = $this->usersWithRoles(['Owner'])->reject(fn ($u) => $u->id === auth()->id());

        return $this->send($owners, new Alert('credit_limit', ['Credit limit exceeded: :party', ['party' => $party->name]],
            [':user billed :number; balance now :balance against a limit of :limit.', ['user' => auth()->user()?->name ?? '', 'number' => $invoice->number,
                'balance' => money($balanceAfter), 'limit' => money($limit)]],
            route('invoices.show', ['sales', $invoice], false), "credit_limit:{$invoice->id}"));
    }

    /** Store for the bell and push to each person's phones; skips anyone who already had this alert today. */
    public function send(Collection $users, Alert $alert): int
    {
        $sent = 0;
        $pushOn = (bool) Tenant::business()->setting('notify_push', true);
        foreach ($users->unique('id') as $user) {
            if (! $user->is_active || $user->notifications()->where('data->key', $alert->key)->where('created_at', '>=', now()->startOfDay())->exists()) {
                continue;
            }
            $user->notify($alert);
            $sent++;
            if ($pushOn) {
                $this->pushTo($user, $alert);
            }
        }

        return $sent;
    }

    private function pushTo(User $user, Alert $alert): void
    {
        if (! WebPush::configured()) {
            return;
        }
        $previous = app()->getLocale();
        app()->setLocale(in_array($user->locale, ['en', 'ur'], true) ? $user->locale : config('app.locale'));
        [$title, $body] = Alert::text($alert->toArray($user));
        app()->setLocale($previous);

        foreach (PushSubscription::where('user_id', $user->id)->get() as $sub) {
            try {
                if (! $this->push->send($sub, ['title' => $title, 'body' => $body, 'url' => url($alert->url ?? '/'), 'tag' => $alert->key])) {
                    $sub->delete(); // the phone unsubscribed or uninstalled the app
                }
            } catch (\Throwable $e) {
                report($e);
            }
        }
    }

    private function on(string $kind): bool
    {
        return (bool) Tenant::business()->setting("notify_{$kind}", true);
    }

    private function usersWithRoles(array $roles): Collection
    {
        return User::role($roles)->where('is_active', true)->get();
    }

    private function usersWithPermission(string $permission): Collection
    {
        return User::permission($permission)->where('is_active', true)->get();
    }

    private function bankBalances($accountIds): Collection
    {
        return JournalLine::whereIn('account_id', collect($accountIds)->filter())
            ->selectRaw('account_id, COALESCE(SUM(debit) - SUM(credit), 0) as b')->groupBy('account_id')->pluck('b', 'account_id')
            ->map(fn ($v) => round((float) $v, 2));
    }
}
