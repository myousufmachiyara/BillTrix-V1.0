<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Accounting\ChequeController as WebCheques;
use App\Http\Controllers\Controller;
use App\Models\Cheque;
use App\Services\ChequeService;
use App\Support\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Post-dated cheques for the mobile app: list (same filters as the web list) and record a new one. */
class ChequeController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $this->allow('cheques.view');
        abort_unless(Tenant::business()->feature('pdc'), 404);

        $page = WebCheques::filtered($request)->with(['party:id,name', 'bankAccount:id,name'])
            ->orderBy('cheque_date')->orderBy('id')->paginate(min(max($request->integer('per_page', 50), 1), 200));

        return response()->json([
            'data' => collect($page->items())->map(fn (Cheque $c) => self::resource($c)),
            'meta' => ['total' => $page->total(), 'page' => $page->currentPage(), 'last_page' => $page->lastPage()],
        ]);
    }

    public function store(Request $request, ChequeService $cheques): JsonResponse
    {
        $this->allow('cheques.create');
        abort_unless(Tenant::business()->feature('pdc'), 404);

        $data = $request->validate([
            'direction' => ['required', Rule::in(array_keys(Cheque::DIRECTIONS))],
            'party_id' => ['required', $this->owned('parties')],
            'bank_name' => ['required', 'string', 'max:100'],
            'bank_account_id' => ['nullable', $this->owned('accounts')->where('subtype', 'bank')],
            'cheque_no' => ['required', 'string', 'max:40'],
            'cheque_date' => ['required', 'date'],
            'amount' => ['required', 'numeric', 'gt:0'],
            'remarks' => ['nullable', 'string', 'max:1000'],
            'allocations' => ['array'],
            'allocations.*.invoice_id' => ['required', $this->owned('invoices')],
            'allocations.*.amount' => ['required', 'numeric', 'min:0'],
        ]);

        $cheque = $cheques->save($data + ['branch_id' => $request->user()->branch_id]);

        return response()->json(self::resource($cheque->load(['party:id,name', 'bankAccount:id,name'])), 201);
    }

    private static function resource(Cheque $c): array
    {
        return [
            'id' => $c->id, 'direction' => $c->direction, 'party' => ['id' => $c->party_id, 'name' => $c->party?->name],
            'bank_name' => $c->bank_name, 'bank_account' => $c->bankAccount ? ['id' => $c->bank_account_id, 'name' => $c->bankAccount->name] : null,
            'cheque_no' => $c->cheque_no, 'cheque_date' => $c->cheque_date->toDateString(), 'amount' => (float) $c->amount,
            'status' => $c->status, 'status_date' => $c->status_date?->toDateString(), 'due_in_days' => $c->isOpen() ? $c->dueInDays() : null,
            'voucher_id' => $c->voucher_id, 'allocations' => $c->allocations ?? [], 'remarks' => $c->remarks,
        ];
    }
}
