<?php

namespace App\Http\Controllers\Accounting;

use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\CashSession;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Support\Audit;
use App\Support\Books;
use App\Support\Tenant;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** Day-end closing: review each open day, then close the books through a date so nothing on or before it can change. */
class BooksController extends Controller
{
    /** At most this many open days are listed (older open days are closed together). */
    private const MAX_DAYS = 31;

    public function index(): View
    {
        $this->allow('books.close');
        $closed = Books::closedThrough();
        $today = CarbonImmutable::today();

        $first = JournalEntry::min('date');
        $start = $closed?->addDay() ?? ($first ? CarbonImmutable::parse($first) : $today);
        $older = 0;
        if ($start->diffInDays($today) >= self::MAX_DAYS) {
            $older = (int) $start->diffInDays($today) - self::MAX_DAYS + 1;
            $start = $today->subDays(self::MAX_DAYS - 1);
        }

        return view('accounting.books.close', [
            'closed' => $closed,
            'days' => $start->gt($today) ? [] : $this->days($start, $today),
            'older' => $older,
            'openSessions' => CashSession::whereNull('closed_at')->with('user:id,name')->get(),
            'backdate' => Books::backdateDays(),
        ]);
    }

    public function close(Request $request): RedirectResponse
    {
        $this->allow('books.close');
        $closed = Books::closedThrough();
        $data = $request->validate([
            'through' => ['required', 'date', 'before_or_equal:today', ...($closed ? ['after:'.$closed->toDateString()] : [])],
        ], ['through.after' => __('The books are already closed up to :date.', ['date' => $closed?->format('d-m-Y')])]);
        $through = CarbonImmutable::parse($data['through']);

        $open = CashSession::whereNull('closed_at')->whereDate('opened_at', '<=', $through)->count();
        if ($open) {
            return back()->withErrors(['through' => trans_choice('{1} A register opened on or before this day is still open. Close it first.|[2,*] :count registers opened on or before this day are still open. Close them first.', $open, ['count' => $open])]);
        }

        $this->save($through);
        Audit::event('books_closed', null, ['through' => $through->toDateString(), 'previous' => $closed?->toDateString()]);

        return back()->with('success', __('Books closed up to :date. Entries on or before this day can no longer be added, changed or deleted.', ['date' => $through->format('d-m-Y')]));
    }

    public function reopen(Request $request): RedirectResponse
    {
        $this->allow('books.reopen');
        $closed = Books::closedThrough();
        abort_unless($closed, 404);
        $data = $request->validate([
            'from' => ['required', 'date', 'before_or_equal:'.$closed->toDateString()],
            'reason' => ['required', 'string', 'min:5', 'max:255'],
        ]);
        $from = CarbonImmutable::parse($data['from']);
        $this->save($from->subDay()->lt(CarbonImmutable::parse(JournalEntry::min('date') ?? $from)) ? null : $from->subDay());
        Audit::event('books_reopened', null, ['from' => $from->toDateString(), 'was_closed_through' => $closed->toDateString(), 'reason' => $data['reason']]);

        return back()->with('success', __('Books reopened from :date.', ['date' => $from->format('d-m-Y')]));
    }

    private function save(?CarbonImmutable $through): void
    {
        $business = Tenant::business();
        $business->update(['settings' => array_merge($business->settings ?? [], ['closed_through' => $through?->toDateString()])]);
        Tenant::set($business->fresh());
    }

    /** One summary row per day. */
    private function days(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $sum = fn (string $type) => Invoice::where('type', $type)->whereDate('date', '>=', $from->toDateString())->whereDate('date', '<=', $to->toDateString())
            ->selectRaw('date, sum(total) as total, count(*) as n')->groupBy('date')->get()->keyBy(fn ($r) => substr((string) $r->getRawOriginal('date'), 0, 10));
        $sales = $sum('sale');
        $returns = $sum('sale_return');
        $purchases = $sum('purchase');
        $vouchers = JournalEntry::whereIn('type', ['receipt', 'payment'])->whereDate('date', '>=', $from->toDateString())->whereDate('date', '<=', $to->toDateString())
            ->selectRaw('date, type, sum(amount) as total')->groupBy('date', 'type')->get()
            ->groupBy(fn ($r) => substr((string) $r->getRawOriginal('date'), 0, 10));
        $entries = JournalEntry::whereBetween('date', [$from->toDateString(), $to->toDateString()])->selectRaw('date, count(*) as n')->groupBy('date')->get()
            ->keyBy(fn ($r) => substr((string) $r->getRawOriginal('date'), 0, 10));

        $cashIds = Account::where('subtype', 'cash')->pluck('id');
        $cash = (float) JournalLine::whereIn('account_id', $cashIds)->whereDate('date', '<', $from->toDateString())->selectRaw('coalesce(sum(debit) - sum(credit), 0) as b')->value('b');
        $cashMoves = JournalLine::whereIn('account_id', $cashIds)->whereDate('date', '>=', $from->toDateString())->whereDate('date', '<=', $to->toDateString())
            ->selectRaw('date, sum(debit) - sum(credit) as net')->groupBy('date')->get()->keyBy(fn ($r) => substr((string) $r->getRawOriginal('date'), 0, 10));

        $rows = [];
        for ($d = $from; $d->lte($to); $d = $d->addDay()) {
            $k = $d->toDateString();
            $cash += (float) ($cashMoves[$k]->net ?? 0);
            $v = $vouchers[$k] ?? collect();
            $rows[] = (object) [
                'date' => $d,
                'sales' => (float) ($sales[$k]->total ?? 0), 'bills' => (int) ($sales[$k]->n ?? 0),
                'returns' => (float) ($returns[$k]->total ?? 0),
                'purchases' => (float) ($purchases[$k]->total ?? 0),
                'receipts' => (float) $v->where('type', 'receipt')->sum('total'),
                'payments' => (float) $v->where('type', 'payment')->sum('total'),
                'cash' => round($cash, 2),
                'entries' => (int) ($entries[$k]->n ?? 0),
            ];
        }

        return array_reverse($rows);
    }
}
