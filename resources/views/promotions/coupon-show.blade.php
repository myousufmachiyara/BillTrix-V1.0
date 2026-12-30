@extends('layouts.app')
@section('title', $coupon->code)
@section('header-actions')
    <a href="{{ route('coupons.index', ['kind' => $coupon->kind]) }}" class="btn btn-default btn-sm"><i class="fas fa-list"></i> {{ __(\App\Models\Coupon::KINDS[$coupon->kind]) }}</a>
    <button onclick="window.print()" class="btn btn-success btn-sm"><i class="fas fa-print"></i> {{ __('Print') }}</button>
@endsection
@section('content')
@php $st = $coupon->status(); @endphp
<div class="row">
    <div class="col-lg-5">
        <div class="card mb-4 border-2 border-primary text-center voucher-card">
            <div class="card-body py-4">
                <div class="text-uppercase small text-muted">{{ $business->name }}</div>
                <div class="h4 my-2">{{ __(\App\Models\Coupon::KINDS[$coupon->kind]) }}</div>
                <div class="display-6 fw-bold">{{ $coupon->isGift() ? money($coupon->value) : $coupon->describe() }}</div>
                <div class="fs-4 font-monospace my-2">{{ $coupon->code }}</div>
                <div class="d-flex justify-content-center my-2">{!! \App\Support\Code128::svg($coupon->code, 44) !!}</div>
                @if ($coupon->expires_on)<div class="small">{{ __('Valid until') }} {{ $coupon->expires_on->format('d-m-Y') }}</div>@endif
                @if (! $coupon->isGift() && $coupon->min_amount)<div class="small">{{ __('On bills of :m or more', ['m' => money($coupon->min_amount)]) }}</div>@endif
            </div>
        </div>
    </div>
    <div class="col-lg-7 no-print">
        <x-card>
            <dl class="row mb-0">
                <dt class="col-5">{{ __('Status') }}</dt><dd class="col-7"><span @class(['badge', 'bg-success' => $st === 'active', 'bg-secondary' => $st !== 'active'])>{{ __(ucfirst($st)) }}</span></dd>
                @if ($coupon->isGift())<dt class="col-5">{{ __('Left') }}</dt><dd class="col-7 fw-semibold">{{ money($coupon->balance()) }}</dd>@endif
                @if ($coupon->max_uses)<dt class="col-5">{{ __('Uses') }}</dt><dd class="col-7">{{ $coupon->timesUsed() }} / {{ $coupon->max_uses }}</dd>@endif
                <dt class="col-5">{{ __('Customer') }}</dt><dd class="col-7">{{ $coupon->party?->name ?? __('Anyone') }}</dd>
                @if ($coupon->notes)<dt class="col-5">{{ __('Notes') }}</dt><dd class="col-7">{{ $coupon->notes }}</dd>@endif
            </dl>
            @can('promotions.manage')
            <form method="POST" action="{{ route('coupons.update', $coupon) }}" class="row g-2 align-items-end mt-2">
                @csrf @method('PUT')
                <div class="col-auto"><div class="form-check form-switch"><input type="hidden" name="is_active" value="0"><input class="form-check-input" type="checkbox" name="is_active" value="1" id="is_active" @checked($coupon->is_active)><label class="form-check-label" for="is_active">{{ __('On') }}</label></div></div>
                <div class="col-auto"><label class="form-label small mb-1">{{ __('Valid until') }}</label><input type="date" name="expires_on" value="{{ $coupon->expires_on?->toDateString() }}" class="form-control form-control-sm"></div>
                <div class="col-auto"><button class="btn btn-sm btn-primary">{{ __('Save') }}</button></div>
                @if ($coupon->uses->isEmpty())<div class="col text-end"><x-delete :action="route('coupons.destroy', $coupon)" label="Delete" confirm="Delete this voucher? A gift voucher's sale entry is reversed." /></div>@endif
            </form>
            @endcan
        </x-card>
        <x-card title="Used on" :body="false">
            <table class="table table-sm mb-0">
                @forelse ($coupon->uses as $u)
                    <tr><td>{{ $u->invoice?->date?->format('d-m-Y') }}</td><td>@if ($u->invoice)<a href="{{ route('invoices.show', ['sales', $u->invoice]) }}">{{ $u->invoice->number }}</a>@endif</td><td class="num">{{ money($u->amount) }}</td></tr>
                @empty
                    <tr><td class="text-muted p-3">{{ __('Not used yet.') }}</td></tr>
                @endforelse
            </table>
        </x-card>
    </div>
</div>
@endsection
