@extends('layouts.app')
@section('title', __('PDC Register'))
@section('content')
<form class="row g-2 align-items-end mb-3 filters no-print">
    <div class="col-auto"><label class="form-label small mb-1">{{ __('Direction') }}</label>
        <select name="direction" class="form-select form-select-sm"><option value="">{{ __('Both') }}</option>
            @foreach (\App\Models\Cheque::DIRECTIONS as $k => $l)<option value="{{ $k }}" @selected(request('direction') === $k)>{{ __($l) }}</option>@endforeach</select></div>
    <div class="col-auto"><label class="form-label small mb-1">{{ __('Status') }}</label>
        <select name="status" class="form-select form-select-sm"><option value="">{{ __('All') }}</option><option value="open" @selected(request('status') === 'open')>{{ __('To clear') }}</option>
            @foreach (\App\Models\Cheque::STATUSES as $k => $l)<option value="{{ $k }}" @selected(request('status') === $k)>{{ __($l) }}</option>@endforeach</select></div>
    <div class="col-md-3"><label class="form-label small mb-1">{{ __('Party') }}</label><x-party-select :party="$party" class="form-select form-select-sm" placeholder="All" /></div>
    <div class="col-auto"><label class="form-label small mb-1">{{ __('Bank') }}</label>
        <select name="bank" class="form-select form-select-sm"><option value="">{{ __('All') }}</option>@foreach ($banks as $b)<option @selected(request('bank') === $b)>{{ $b }}</option>@endforeach</select></div>
    <x-date-range />
    <div class="col-auto"><button class="btn btn-sm btn-primary">{{ __('Show') }}</button> <button type="button" onclick="window.print()" class="btn btn-sm btn-default" title="{{ __('Print') }}"><i class="fas fa-print"></i></button>
        <a href="{{ request()->fullUrlWithQuery(['export' => 'xlsx']) }}" class="btn btn-sm btn-default" title="{{ __('Excel') }}"><i class="fas fa-file-excel text-success"></i></a></div>
</form>
@include('reports._header', ['title' => __('PDC Register'), 'period' => (request('from') || request('to')) ? trim((request('from') ? \Carbon\Carbon::parse(request('from'))->format('d M Y') : '').' – '.(request('to') ? \Carbon\Carbon::parse(request('to'))->format('d M Y') : '')) : null])
<div class="row g-2 mb-3">
    <div class="col-6 col-md-3"><div class="card stat-card"><div class="card-body py-2"><div class="stat-label">{{ __('Received') }}</div><div class="stat-value fs-5" data-sum="received">{{ money($byDirection['received'] ?? 0) }}</div></div></div></div>
    <div class="col-6 col-md-3"><div class="card stat-card"><div class="card-body py-2"><div class="stat-label">{{ __('Issued') }}</div><div class="stat-value fs-5" data-sum="issued">{{ money($byDirection['issued'] ?? 0) }}</div></div></div></div>
    <div class="col-md-6 d-flex flex-wrap gap-2 align-items-center small">
        @foreach ($byStatus as $s => $t)<span class="badge bg-{{ \App\Models\Cheque::BADGES[$s] }}">{{ __(\App\Models\Cheque::STATUSES[$s]) }}: {{ $t->n }} · {{ money($t->amount) }}</span>@endforeach
    </div>
</div>
<x-card :body="false">
    <div class="table-responsive">
        <table class="table table-sm mb-0">
            <thead class="table-light"><tr><th>{{ __('Cheque date') }}</th><th>{{ __('Direction') }}</th><th>{{ __('Party') }}</th><th>{{ __('Bank') }}</th><th>{{ __('Cheque no.') }}</th>
                <th class="num">{{ __('Amount') }}</th><th>{{ __('Status') }}</th><th>{{ __('Due') }}</th></tr></thead>
            <tbody>
            @forelse ($rows->groupBy(fn ($c) => $c->cheque_date->toDateString()) as $date => $day)
                @foreach ($day as $c)
                    <tr>
                        <td class="text-nowrap">@if ($loop->first){{ \Carbon\Carbon::parse($date)->format('d-m-Y') }}@endif</td>
                        <td>{{ __(\App\Models\Cheque::DIRECTIONS[$c->direction]) }}</td>
                        <td><a href="{{ route('cheques.show', $c) }}">{{ $c->party->name }}</a></td>
                        <td>{{ $c->bank_name }}</td><td>{{ $c->cheque_no }}</td>
                        <td class="num">{{ money($c->amount) }}</td>
                        <td>@include('accounting.cheques._badge', ['cheque' => $c])</td>
                        <td>@include('accounting.cheques._due', ['cheque' => $c])</td>
                    </tr>
                @endforeach
                @if ($day->count() > 1)<tr class="table-light small"><td colspan="5" class="text-end">{{ __('Day total') }}</td><td class="num fw-semibold">{{ money($day->sum('amount')) }}</td><td colspan="2"></td></tr>@endif
            @empty
                <tr><td colspan="8" class="text-center text-muted py-4">{{ __('No cheques match.') }}</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
</x-card>
@endsection
