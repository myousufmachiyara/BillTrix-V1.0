@extends('layouts.app')
@section('title', __('Offers & vouchers'))
@section('header-actions')
    @if ($kind === 'gift')
        @can('promotions.sell_gift')<a href="{{ route('coupons.create', ['kind' => 'gift']) }}" class="btn btn-primary btn-sm"><i class="fas fa-gift"></i> {{ __('Sell gift voucher') }}</a>@endcan
    @else
        @can('promotions.manage')<a href="{{ route('coupons.create') }}" class="btn btn-primary btn-sm"><i class="fas fa-plus"></i> {{ __('New discount voucher') }}</a>@endcan
    @endif
@endsection
@section('content')
@include('promotions._tabs', ['active' => $kind])
<x-card :body="false" class="card border-top-0">
    <div class="card-body pb-0">
        <p class="small text-muted">{{ $kind === 'gift'
            ? __('Gift vouchers are sold for cash; the money is held as a liability until the voucher is spent at the POS (it can be spent in parts).')
            : __('A discount voucher code gives Rs or % off a bill at the POS or on a sale invoice.') }}</p>
        <form class="row g-2 filters"><input type="hidden" name="kind" value="{{ $kind }}"><div class="col-md-4"><input type="search" name="q" value="{{ request('q') }}" class="form-control form-control-sm" placeholder="{{ __('Code') }}"></div><div class="col-auto"><button class="btn btn-sm btn-primary">{{ __('Filter') }}</button></div></form>
    </div>
    <div class="table-responsive mt-3">
        <table class="table table-hover align-middle mb-0">
            <thead class="table-light"><tr><th>{{ __('Code') }}</th><th>{{ __('Value') }}</th><th class="d-none d-md-table-cell">{{ __('Customer') }}</th><th class="d-none d-md-table-cell">{{ __('Expires') }}</th>
                <th class="num">{{ $kind === 'gift' ? __('Left') : __('Used') }}</th><th>{{ __('Status') }}</th></tr></thead>
            <tbody>
            @forelse ($coupons as $c)
                @php $st = $c->status(); @endphp
                <tr>
                    <td><a href="{{ route('coupons.show', $c) }}" class="fw-semibold font-monospace">{{ $c->code }}</a></td>
                    <td>{{ $c->describe() }}@if (! $c->isGift() && $c->min_amount)<div class="small text-muted">{{ __('min') }} {{ money($c->min_amount) }}</div>@endif</td>
                    <td class="d-none d-md-table-cell">{{ $c->party?->name ?? '—' }}</td>
                    <td class="d-none d-md-table-cell">{{ $c->expires_on?->format('d-m-Y') ?? '—' }}</td>
                    <td class="num">{{ $c->isGift() ? money(max((float) $c->value - (float) $c->uses_sum_amount, 0)) : $c->uses_count.($c->max_uses ? ' / '.$c->max_uses : '') }}</td>
                    <td><span @class(['badge', 'bg-success' => $st === 'active', 'bg-info' => $st === 'upcoming', 'bg-secondary' => ! in_array($st, ['active', 'upcoming'])])>{{ __(ucfirst($st)) }}</span></td>
                </tr>
            @empty
                <tr><td colspan="6" class="text-center text-muted py-5">{{ __('Nothing here yet.') }}</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    @if ($coupons->hasPages())<div class="card-body">{{ $coupons->links() }}</div>@endif
</x-card>
@endsection
