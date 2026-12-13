<?php

namespace App\Http\Controllers\Accounting;

use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\Branch;
use App\Models\Cheque;
use App\Models\Party;
use App\Services\ChequeService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Accounts → Cheques: post-dated cheques received and issued. */
class ChequeController extends Controller
{
    public function __construct(private ChequeService $cheques) {}

    public function index(Request $request): View|StreamedResponse
    {
        $this->allow('cheques.view');
        $direction = in_array($request->query('direction'), ['received', 'issued'], true) ? $request->query('direction') : 'received';
        $query = self::filtered($request)->where('direction', $direction);

        if ($x = $this->exportIfAsked($request, 'cheques-'.$direction, self::HEADINGS, fn () => self::rows((clone $query)->get()))) {
            return $x;
        }

        return view('accounting.cheques.index', [
            'direction' => $direction,
            'cheques' => (clone $query)->with(['party:id,name', 'bankAccount:id,name'])->orderBy('cheque_date')->orderBy('id')->paginate(50)->withQueryString(),
            'totals' => (clone $query)->selectRaw('status, COUNT(*) as n, SUM(amount) as amount')->groupBy('status')->get()->keyBy('status'),
            'counts' => Cheque::open()->selectRaw('direction, COUNT(*) as n')->groupBy('direction')->pluck('n', 'direction'),
            'party' => Party::find($request->integer('party_id')),
            'banks' => Cheque::distinct()->orderBy('bank_name')->pluck('bank_name'),
        ]);
    }

    public function create(Request $request): View
    {
        $this->allow('cheques.create');
        $cheque = new Cheque([
            'direction' => $request->query('direction') === 'issued' ? 'issued' : 'received',
            'cheque_date' => now()->addDays(7),
            'party_id' => $request->integer('party_id') ?: null,
            'amount' => $request->query('amount'),
        ]);

        return view('accounting.cheques.form', $this->formData($cheque));
    }

    public function store(Request $request): RedirectResponse
    {
        $this->allow('cheques.create');
        $cheque = $this->cheques->save($this->validated($request));

        return $request->boolean('save_new')
            ? $this->done(__('Cheque :n saved.', ['n' => $cheque->cheque_no]), 'cheques.create', ['direction' => $cheque->direction])
            : $this->done(__('Cheque :n saved.', ['n' => $cheque->cheque_no]), 'cheques.show', $cheque);
    }

    public function show(Cheque $cheque): View
    {
        $this->allow('cheques.view');
        $cheque->load(['party', 'bankAccount', 'branch', 'voucher', 'reversal', 'creator', 'events.user']);
        $invoices = \App\Models\Invoice::whereIn('id', collect($cheque->allocations)->pluck('invoice_id'))->pluck('number', 'id');

        return view('accounting.cheques.show', [
            'cheque' => $cheque,
            'invoices' => $invoices,
            'banks' => Account::cashOrBank()->where('subtype', 'bank')->orderBy('code')->pluck('name', 'id'),
        ]);
    }

    public function edit(Cheque $cheque): View|RedirectResponse
    {
        $this->allow('cheques.edit');
        if (! $cheque->isOpen()) {
            return back()->with('error', __('Only pending or deposited cheques can be edited.'));
        }

        return view('accounting.cheques.form', $this->formData($cheque->load('party')));
    }

    public function update(Request $request, Cheque $cheque): RedirectResponse
    {
        $this->allow('cheques.edit');
        $cheque = $this->cheques->save($this->validated($request, $cheque), $cheque);

        return $this->done(__('Cheque :n updated.', ['n' => $cheque->cheque_no]), 'cheques.show', $cheque);
    }

    /** Deposit, clear, bounce, cancel or return. */
    public function action(Request $request, Cheque $cheque, string $action): RedirectResponse
    {
        $this->allow(in_array($action, ['clear', 'bounce'], true) ? 'cheques.clear' : 'cheques.edit');
        $data = $request->validate([
            'date' => ['required', 'date'],
            'remarks' => ['nullable', 'string', 'max:500'],
            'bank_account_id' => ['nullable', $this->owned('accounts')],
            'bounce_charge' => ['nullable', 'numeric', 'min:0'],
        ]);

        match ($action) {
            'deposit' => $this->cheques->deposit($cheque, $data['date'], $data['remarks'] ?? null, $data['bank_account_id'] ?? null),
            'clear' => $this->cheques->clear($cheque, $data['date'], $data['remarks'] ?? null, $data['bank_account_id'] ?? null),
            'bounce' => $this->cheques->bounce($cheque, $data['date'], $data['remarks'] ?? null, (float) ($data['bounce_charge'] ?? 0)),
            'cancel', 'return' => $this->cheques->close($cheque, $action, $data['date'], $data['remarks'] ?? null),
        };

        return back()->with('success', __('Cheque :n is now :s.', ['n' => $cheque->cheque_no, 's' => strtolower(__(Cheque::STATUSES[$cheque->status]))]));
    }

    public function destroy(Cheque $cheque): RedirectResponse
    {
        $this->allow('cheques.delete');
        $this->cheques->delete($cheque);

        return $this->done(__('Cheque deleted.'), 'cheques.index', ['direction' => $cheque->direction]);
    }

    // ── shared with the PDC register and the API ───────────────────────────

    public const HEADINGS = ['Cheque date', 'Direction', 'Party', 'Bank', 'Cheque no.', 'Amount', 'Status', 'Status date', 'Due in (days)', 'Our bank account', 'Remarks'];

    /** Filters used by the list, the register and the API: status (or "open"), party, bank, date range. */
    public static function filtered(Request $request): Builder
    {
        $status = $request->query('status');

        return Cheque::query()
            ->when(in_array($request->query('direction'), ['received', 'issued'], true), fn ($q) => $q->where('direction', $request->query('direction')))
            ->when($status === 'open', fn ($q) => $q->open())
            ->when($status && $status !== 'open', fn ($q) => $q->where('status', $status))
            ->when($request->integer('party_id'), fn ($q, $p) => $q->where('party_id', $p))
            ->when($request->query('bank'), fn ($q, $b) => $q->where('bank_name', $b))
            ->when($request->query('from'), fn ($q, $d) => $q->whereDate('cheque_date', '>=', $d))
            ->when($request->query('to'), fn ($q, $d) => $q->whereDate('cheque_date', '<=', $d))
            ->when($request->query('q'), fn ($q, $t) => $q->where('cheque_no', 'like', "%{$t}%"));
    }

    public static function rows($cheques): array
    {
        $cheques->loadMissing(['party:id,name', 'bankAccount:id,name']);

        return $cheques->map(fn (Cheque $c) => [
            $c->cheque_date->format('Y-m-d'), __(Cheque::DIRECTIONS[$c->direction]), $c->party->name, $c->bank_name, $c->cheque_no, (float) $c->amount,
            __(Cheque::STATUSES[$c->status]), $c->status_date?->format('Y-m-d'), $c->isOpen() ? $c->dueInDays() : null, $c->bankAccount?->name, $c->remarks,
        ])->all();
    }

    private function formData(Cheque $cheque): array
    {
        return [
            'cheque' => $cheque,
            'banks' => Account::cashOrBank()->where('subtype', 'bank')->orderBy('code')->pluck('name', 'id'),
            'branches' => Branch::where('is_active', true)->orderBy('name')->pluck('name', 'id'),
            'bankNames' => Cheque::distinct()->orderBy('bank_name')->limit(200)->pluck('bank_name'),
        ];
    }

    private function validated(Request $request, ?Cheque $cheque = null): array
    {
        $data = $request->validate([
            'direction' => ['required', Rule::in(array_keys(Cheque::DIRECTIONS))],
            'party_id' => ['required', $this->owned('parties')],
            'branch_id' => ['nullable', $this->owned('branches')],
            'bank_name' => ['required', 'string', 'max:100'],
            'bank_account_id' => ['nullable', $this->owned('accounts')],
            'cheque_no' => ['required', 'string', 'max:40'],
            'cheque_date' => ['required', 'date'],
            'amount' => ['required', 'numeric', 'gt:0'],
            'remarks' => ['nullable', 'string', 'max:1000'],
            'image' => ['nullable', 'image', 'max:4096'],
            'allocations' => ['array'],
            'allocations.*.invoice_id' => ['required', $this->owned('invoices')],
            'allocations.*.amount' => ['nullable', 'numeric', 'min:0'],
        ]);

        if ($request->hasFile('image')) {
            $data['image_path'] = $request->file('image')->store('cheques/'.\App\Support\Tenant::idOrFail(), 'public');
        }

        return collect($data)->except('image')->all();
    }
}
