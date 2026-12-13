@extends('layouts.app')
@section('title', __('Cheques'))
@section('header-actions')
    @can('reports.accounts')<a href="{{ route('reports.pdc-register', ['status' => 'open']) }}" class="btn btn-default btn-sm"><i class="fas fa-list"></i> {{ __('PDC register') }}</a>@endcan
    <a href="{{ request()->fullUrlWithQuery(['export' => 'xlsx']) }}" class="btn btn-default btn-sm"><i class="fas fa-file-excel"></i> {{ __('Excel') }}</a>
    @can('cheques.create')<a href="{{ route('cheques.create', ['direction' => $direction]) }}" class="btn btn-primary btn-sm"><i class="fas fa-plus"></i> {{ __('New cheque') }}</a>@endcan
@endsection
@section('content')
<ul class="nav nav-tabs mb-0">
    @foreach (['received' => 'Received', 'issued' => 'Issued'] as $key => $label)
        <li class="nav-item"><a @class(['nav-link', 'active' => $direction === $key]) href="{{ route('cheques.index', ['direction' => $key, 'status' => request('status', 'open')]) }}">
            {{ __($label) }} @if ($counts[$key] ?? 0)<span class="badge bg-warning text-dark ms-1" title="{{ __('Still to clear') }}">{{ $counts[$key] }}</span>@endif</a></li>
    @endforeach
</ul>
<x-card :body="false" class="card border-top-0">
    <div class="card-body pb-0">
        <div class="d-flex flex-wrap gap-1 mb-3">
            @foreach (['open' => 'To clear', 'pending' => 'Pending', 'deposited' => 'Deposited', 'cleared' => 'Cleared', 'bounced' => 'Bounced', 'cancelled' => 'Cancelled', 'returned' => 'Returned', '' => 'All'] as $key => $label)
                @continue($direction === 'issued' && $key === 'deposited')
                <a href="{{ request()->fullUrlWithQuery(['status' => $key ?: null, 'page' => null]) }}" @class(['btn btn-sm', 'btn-primary' => request('status', '') === $key, 'btn-light' => request('status', '') !== $key])>
                    {{ __($label) }}
                    @if ($key && $key !== 'open' && ($t = $totals->get($key)))<span class="badge bg-white text-dark ms-1">{{ $t->n }}</span>@endif
                </a>
            @endforeach
        </div>
        <form class="row g-2 align-items-end filters">
            <input type="hidden" name="direction" value="{{ $direction }}"><input type="hidden" name="status" value="{{ request('status') }}">
            <div class="col-md-3"><label class="form-label small mb-1">{{ $direction === 'received' ? __('Customer') : __('Supplier') }}</label>
                <x-party-select :party="$party" :type="$direction === 'received' ? 'customer' : 'supplier'" class="form-select form-select-sm" placeholder="All" /></div>
            <div class="col-md-2"><label class="form-label small mb-1">{{ __('Bank') }}</label>
                <select name="bank" class="form-select form-select-sm"><option value="">{{ __('All') }}</option>@foreach ($banks as $b)<option @selected(request('bank') === $b)>{{ $b }}</option>@endforeach</select></div>
            <x-date-range />
            <div class="col-md-2"><label class="form-label small mb-1">{{ __('Cheque no.') }}</label><input type="search" name="q" value="{{ request('q') }}" class="form-control form-control-sm"></div>
            <div class="col-auto"><button class="btn btn-sm btn-primary">{{ __('Filter') }}</button></div>
        </form>
    </div>
    <div class="table-responsive mt-3">
        <table class="table table-hover align-middle mb-0">
            <thead class="table-light"><tr><th>{{ __('Cheque date') }}</th><th>{{ $direction === 'received' ? __('Customer') : __('Supplier') }}</th><th>{{ __('Bank') }} / {{ __('Cheque no.') }}</th>
                <th class="num">{{ __('Amount') }}</th><th>{{ __('Status') }}</th><th class="no-print"></th></tr></thead>
            <tbody>
            @forelse ($cheques as $c)
                <tr>
                    <td class="text-nowrap"><a href="{{ route('cheques.show', $c) }}" class="fw-semibold">{{ $c->cheque_date->format('d-m-Y') }}</a><div>@include('accounting.cheques._due', ['cheque' => $c])</div></td>
                    <td>{{ $c->party->name }}</td>
                    <td>{{ $c->bank_name }}<div class="small text-muted">#{{ $c->cheque_no }}@if ($c->bankAccount) · {{ $c->bankAccount->name }}@endif</div></td>
                    <td class="num fw-semibold">{{ money($c->amount) }}</td>
                    <td>@include('accounting.cheques._badge', ['cheque' => $c])<div class="small text-muted">{{ $c->status_date?->format('d-m-Y') }}</div></td>
                    <td class="text-end text-nowrap no-print"><div class="d-inline-flex flex-wrap gap-1 justify-content-end">@include('accounting.cheques._actions', ['cheque' => $c, 'size' => 'xs py-0 px-2'])</div></td>
                </tr>
            @empty
                <tr><td colspan="6" class="text-center text-muted py-5">{{ __('No cheques here.') }}
                    @can('cheques.create')<a href="{{ route('cheques.create', ['direction' => $direction]) }}">{{ __('Record a cheque') }}</a>@endcan</td></tr>
            @endforelse
            </tbody>
            @if ($cheques->total())
                <tfoot class="table-light"><tr><th colspan="3">{{ __('Total') }} ({{ $cheques->total() }})</th><th class="num">{{ money($totals->sum('amount')) }}</th><th colspan="2"></th></tr></tfoot>
            @endif
        </table>
    </div>
    @if ($cheques->hasPages())<div class="card-body">{{ $cheques->links() }}</div>@endif
</x-card>
@include('accounting.cheques._action-modal', ['banks' => \App\Models\Account::cashOrBank()->where('subtype', 'bank')->orderBy('code')->pluck('name', 'id')])
@endsection
