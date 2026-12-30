@extends('layouts.app')
@section('title', __('Profit & Loss'))
@section('content')
@php
    $fmt = fn ($a, $b) => \Carbon\Carbon::parse($a)->format('d M Y').' – '.\Carbon\Carbon::parse($b)->format('d M Y');
    // Colour by effect on profit: more income or profit is good; more cost is not.
    $diffCell = function ($r, bool $costLine = false) {
        if (abs($r->diff) < 0.005) {
            return '<td class="num text-muted">—</td><td class="num text-muted">—</td>';
        }
        $good = $costLine ? $r->diff < 0 : $r->diff > 0;
        $cls = $good ? 'text-success' : 'text-danger';
        $arrow = $r->diff > 0 ? '▲' : '▼';

        return '<td class="num '.$cls.'">'.$arrow.' '.e(money(abs($r->diff), 2)).'</td><td class="num '.$cls.'">'.($r->pct === null ? '—' : e(($r->pct > 0 ? '+' : '').$r->pct.'%')).'</td>';
    };
@endphp
<form class="row g-2 align-items-end mb-3 filters no-print">
    <x-date-range :from="$from" :to="$to" />
    @if (\App\Support\Tenant::business()->planAllows('pl_compare'))
    <div class="col-auto"><label class="form-label small mb-1" for="compare">{{ __('Compare with') }}</label>
        <select name="compare" id="compare" class="form-select form-select-sm">
            <option value="">{{ __('Nothing') }}</option>
            <option value="previous" @selected($mode === 'previous')>{{ __('Previous period') }}</option>
            <option value="last_year" @selected($mode === 'last_year')>{{ __('Same period last year') }}</option>
            <option value="custom" @selected($mode === 'custom')>{{ __('Custom range') }}</option>
        </select></div>
    <div class="col-auto" data-custom @class(['d-none' => $mode !== 'custom'])><label class="form-label small mb-1">{{ __('Compare from') }}</label><input type="date" name="cfrom" value="{{ request('cfrom') }}" class="form-control form-control-sm"></div>
    <div class="col-auto" data-custom @class(['d-none' => $mode !== 'custom'])><label class="form-label small mb-1">{{ __('Compare to') }}</label><input type="date" name="cto" value="{{ request('cto') }}" class="form-control form-control-sm"></div>
    @endif
    <div class="col-auto"><button class="btn btn-sm btn-primary">{{ __('Show') }}</button> <button type="button" onclick="window.print()" class="btn btn-sm btn-default" title="{{ __('Print') }}"><i class="fas fa-print"></i></button>
        <a href="{{ request()->fullUrlWithQuery(['export' => 'xlsx']) }}" class="btn btn-sm btn-default" title="{{ __('Excel') }}"><i class="fas fa-file-excel text-success"></i></a></div>
</form>
@include('reports._header', ['title' => __('Profit & Loss Statement'), 'period' => $fmt($from, $to).($compare ? ' · '.__('compared with').' '.$fmt(...$range) : '')])

@if (! $compare)
<div class="row"><div class="col-lg-8">
<x-card :body="false">
    <table class="table table-sm mb-0">
        <tr class="table-light"><th colspan="2">{{ __('Revenue') }}</th></tr>
        @foreach ($income as $r)<tr><td class="ps-4">{{ $r->account->name }}</td><td class="num">{{ money($r->amount, 2, true) }}</td></tr>@endforeach
        <tr class="fw-semibold"><td>{{ __('Net revenue') }}</td><td class="num">{{ money($revenue, 2, true) }}</td></tr>
        <tr class="table-light"><th colspan="2">{{ __('Cost of sales') }}</th></tr>
        @foreach ($cogs as $r)<tr><td class="ps-4">{{ $r->account->name }}</td><td class="num">{{ money($r->amount, 2, true) }}</td></tr>@endforeach
        <tr class="fw-semibold border-top"><td>{{ __('Gross profit') }} @if ($revenue)<span class="text-muted small">({{ round($gross / $revenue * 100, 1) }}%)</span>@endif</td><td class="num">{{ money($gross, 2, true) }}</td></tr>
        <tr class="table-light"><th colspan="2">{{ __('Operating expenses') }}</th></tr>
        @forelse ($expenses as $r)<tr><td class="ps-4">{{ $r->account->name }}</td><td class="num">{{ money($r->amount, 2, true) }}</td></tr>@empty<tr><td class="ps-4 text-muted" colspan="2">{{ __('None') }}</td></tr>@endforelse
        <tr class="fw-semibold"><td>{{ __('Total expenses') }}</td><td class="num">{{ money($expense_total, 2, true) }}</td></tr>
        <tr class="fs-5 fw-bold border-top border-2 {{ $net < 0 ? 'text-danger' : 'text-success' }}"><td>{{ $net < 0 ? __('Net loss') : __('Net profit') }}</td><td class="num">{{ money($net, 2, true) }}</td></tr>
    </table>
</x-card>
</div></div>
@else
@php $t = $compare['totals']; @endphp
<x-card :body="false">
    <div class="table-responsive">
    <table class="table table-sm mb-0">
        <thead class="table-light"><tr><th>{{ __('Account') }}</th><th class="num">{{ $fmt($from, $to) }}</th><th class="num">{{ $fmt(...$range) }}</th><th class="num">{{ __('Difference') }}</th><th class="num">%</th></tr></thead>
        <tr class="table-light"><th colspan="5">{{ __('Revenue') }}</th></tr>
        @foreach ($compare['income'] as $r)<tr><td class="ps-4">{{ $r->account->name }}</td><td class="num">{{ money($r->current, 2, true) }}</td><td class="num">{{ money($r->compare, 2, true) }}</td>{!! $diffCell($r) !!}</tr>@endforeach
        <tr class="fw-semibold"><td>{{ __('Net revenue') }}</td><td class="num">{{ money($t['revenue']->current, 2, true) }}</td><td class="num">{{ money($t['revenue']->compare, 2, true) }}</td>{!! $diffCell($t['revenue']) !!}</tr>
        <tr class="table-light"><th colspan="5">{{ __('Cost of sales') }}</th></tr>
        @foreach ($compare['cogs'] as $r)<tr><td class="ps-4">{{ $r->account->name }}</td><td class="num">{{ money($r->current, 2, true) }}</td><td class="num">{{ money($r->compare, 2, true) }}</td>{!! $diffCell($r, true) !!}</tr>@endforeach
        <tr class="fw-semibold border-top"><td>{{ __('Gross profit') }}</td><td class="num">{{ money($t['gross']->current, 2, true) }}</td><td class="num">{{ money($t['gross']->compare, 2, true) }}</td>{!! $diffCell($t['gross']) !!}</tr>
        <tr class="table-light"><th colspan="5">{{ __('Operating expenses') }}</th></tr>
        @forelse ($compare['expenses'] as $r)<tr><td class="ps-4">{{ $r->account->name }}</td><td class="num">{{ money($r->current, 2, true) }}</td><td class="num">{{ money($r->compare, 2, true) }}</td>{!! $diffCell($r, true) !!}</tr>@empty<tr><td class="ps-4 text-muted" colspan="5">{{ __('None') }}</td></tr>@endforelse
        <tr class="fw-semibold"><td>{{ __('Total expenses') }}</td><td class="num">{{ money($t['expense_total']->current, 2, true) }}</td><td class="num">{{ money($t['expense_total']->compare, 2, true) }}</td>{!! $diffCell($t['expense_total'], true) !!}</tr>
        <tr class="fs-6 fw-bold border-top border-2"><td>{{ $t['net']->current < 0 ? __('Net loss') : __('Net profit') }}</td><td class="num">{{ money($t['net']->current, 2, true) }}</td><td class="num">{{ money($t['net']->compare, 2, true) }}</td>{!! $diffCell($t['net']) !!}</tr>
    </table>
    </div>
</x-card>
<p class="small text-muted">{{ __('Green = better for profit (more income, less cost); red = worse.') }}</p>
@endif
@endsection
@push('scripts')
<script>
    document.getElementById('compare')?.addEventListener('change', function () {
        document.querySelectorAll('[data-custom]').forEach((el) => el.classList.toggle('d-none', this.value !== 'custom'));
    });
</script>
@endpush
