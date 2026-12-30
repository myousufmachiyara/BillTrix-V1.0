@extends('layouts.app')
@section('title', __('Extra purchase expenses'))
@section('header-actions')
    @can('purchases.create')<a href="{{ route('landed-costs.create') }}" class="btn btn-primary btn-sm"><i class="fas fa-plus"></i> {{ __('Add expenses') }}</a>@endcan
@endsection
@section('content')
<x-card :body="false">
    <div class="card-body pb-0"><form class="row g-2 align-items-end filters"><x-date-range /><div class="col-auto"><button class="btn btn-sm btn-primary">{{ __('Filter') }}</button></div></form></div>
    <div class="table-responsive mt-3">
        <table class="table table-hover align-middle mb-0">
            <thead class="table-light"><tr><th>{{ __('Number') }}</th><th>{{ __('Date') }}</th><th>{{ __('Bills') }}</th><th class="num">{{ __('Amount') }}</th><th class="num d-none d-md-table-cell">{{ __('Added to stock') }}</th></tr></thead>
            <tbody>
            @forelse ($docs as $d)
                <tr>
                    <td><a href="{{ route('landed-costs.show', $d) }}" class="fw-semibold">{{ $d->number }}</a></td>
                    <td class="text-nowrap">{{ $d->date->format('d-m-Y') }}</td>
                    <td>@foreach ($d->invoices as $inv)<span class="text-nowrap">{{ $inv->number }}@if ($inv->party) <span class="text-muted small">({{ $inv->party->name }})</span>@endif</span>@if (! $loop->last), @endif @endforeach</td>
                    <td class="num fw-semibold">{{ money($d->total) }}</td>
                    <td class="num d-none d-md-table-cell">{{ money($d->to_stock) }}</td>
                </tr>
            @empty
                <tr><td colspan="5" class="text-center text-muted py-5">{{ __('No extra expenses yet.') }}</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    @if ($docs->hasPages())<div class="card-body">{{ $docs->links() }}</div>@endif
</x-card>
@endsection
