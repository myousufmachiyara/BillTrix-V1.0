@extends('layouts.app')
@section('title', __('Production Runs'))
@section('header-actions')
    @can('production.create')<a href="{{ route('production.create') }}" class="btn btn-primary btn-sm"><i class="fas fa-plus"></i> {{ __('New Production') }}</a>@endcan
@endsection
@section('content')
<x-card :body="false">
    <div class="card-body pb-0"><form class="row g-2 align-items-end filters"><x-date-range /><div class="col-auto"><button class="btn btn-sm btn-primary">{{ __('Filter') }}</button></div></form></div>
    <div class="table-responsive mt-3">
        <table class="table table-hover align-middle mb-0">
            <thead class="table-light"><tr><th>{{ __('Number') }}</th><th>{{ __('Date') }}</th><th>{{ __('Made') }}</th><th class="num">{{ __('Qty') }}</th>
                <th class="num d-none d-md-table-cell">{{ __('Materials') }}</th><th class="num d-none d-md-table-cell">{{ __('Labour') }}</th><th class="num">{{ __('Cost / unit') }}</th></tr></thead>
            <tbody>
            @forelse ($runs as $r)
                <tr>
                    <td><a href="{{ route('production.show', $r) }}" class="fw-semibold">{{ $r->number }}</a></td>
                    <td class="text-nowrap">{{ $r->date->format('d-m-Y') }}</td>
                    <td>{{ $r->product?->name }}@if ($r->variant) — {{ $r->variant->name }}@endif</td>
                    <td class="num">{{ qty($r->quantity) }}</td>
                    <td class="num d-none d-md-table-cell">{{ money($r->material_cost) }}</td>
                    <td class="num d-none d-md-table-cell">{{ money($r->labour_cost) }}</td>
                    <td class="num fw-semibold">{{ money($r->unit_cost) }}</td>
                </tr>
            @empty
                <tr><td colspan="7" class="text-center text-muted py-5">{{ __('No production yet.') }}</td></tr>
            @endforelse
            </tbody>
            @if ($totals->n)
                <tfoot class="table-light"><tr><th colspan="4">{{ __('Total') }} ({{ $totals->n }})</th><th class="num d-none d-md-table-cell">{{ money($totals->material) }}</th><th class="num d-none d-md-table-cell">{{ money($totals->labour) }}</th><th class="num">{{ money($totals->total) }}</th></tr></tfoot>
            @endif
        </table>
    </div>
    @if ($runs->hasPages())<div class="card-body">{{ $runs->links() }}</div>@endif
</x-card>
@endsection
