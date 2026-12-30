@extends('layouts.app')
@section('title', __('Offers & vouchers'))
@section('header-actions')
    @can('promotions.manage')<a href="{{ route('promotions.create') }}" class="btn btn-primary btn-sm"><i class="fas fa-plus"></i> {{ __('New offer') }}</a>@endcan
@endsection
@section('content')
@include('promotions._tabs', ['active' => 'offers'])
<x-card :body="false" class="card border-top-0">
    <p class="small text-muted px-3 pt-3 mb-2">{{ __('Running offers are applied automatically at the POS (also offline) and on sale invoices with "Apply running offers" ticked. Each line gets its best offer; the best bill offer is added on top.') }}</p>
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
            <thead class="table-light"><tr><th>{{ __('Offer') }}</th><th class="d-none d-md-table-cell">{{ __('Dates') }}</th><th>{{ __('Status') }}</th><th class="num d-none d-sm-table-cell">{{ __('Given') }}</th><th></th></tr></thead>
            <tbody>
            @forelse ($offers as $o)
                @php $st = $o->status(); @endphp
                <tr @class(['text-muted' => $st !== 'running'])>
                    <td><strong>{{ $o->name }}</strong><div class="small">{{ $o->summary() }}</div></td>
                    <td class="d-none d-md-table-cell small text-nowrap">{{ $o->starts_on?->format('d-m-Y') ?? '—' }} → {{ $o->ends_on?->format('d-m-Y') ?? __('no end') }}</td>
                    <td><span @class(['badge', 'bg-success' => $st === 'running', 'bg-info' => $st === 'upcoming', 'bg-secondary' => in_array($st, ['ended', 'off'])])>{{ __(ucfirst($st)) }}</span></td>
                    <td class="num d-none d-sm-table-cell">{{ $o->uses_count ? money($o->uses_sum_amount) : '—' }}@if ($o->uses_count)<div class="small text-muted">{{ trans_choice(':count bill|:count bills', $o->uses_count) }}</div>@endif</td>
                    <td class="text-end text-nowrap">@can('promotions.manage')
                        <a href="{{ route('promotions.edit', $o) }}" class="btn btn-xs btn-default"><i class="fas fa-edit"></i></a>
                        <x-delete :action="route('promotions.destroy', $o)" confirm="Delete this offer?" />
                    @endcan</td>
                </tr>
            @empty
                <tr><td colspan="5" class="text-center text-muted py-5">{{ __('No offers yet.') }} @can('promotions.manage')<a href="{{ route('promotions.create') }}">{{ __('Create one') }}</a>@endcan</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
</x-card>
@endsection
