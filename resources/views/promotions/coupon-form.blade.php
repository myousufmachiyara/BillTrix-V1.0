@extends('layouts.app')
@section('title', $kind === 'gift' ? __('Sell gift voucher') : __('New discount voucher'))
@section('content')
<div class="row"><div class="col-lg-7">
<x-card>
    <form method="POST" action="{{ route('coupons.store') }}" class="row">
        @csrf <input type="hidden" name="kind" value="{{ $kind }}">
        <x-input name="code" label="Code" :value="$code" col="col-md-6" class="text-uppercase font-monospace" help="Printed on the voucher. Keep it or type your own." />
        @if ($kind === 'gift')
            <x-input name="value" label="Value (Rs)" type="number" step="any" min="1" col="col-md-6" required />
            <div class="col-md-6 mb-3"><label class="form-label">{{ __('Customer (optional)') }}</label><x-party-select type="customer" :party="null" /></div>
            <x-select name="account_id" label="Money received in" :options="$accounts->pluck('name', 'id')" :value="$accounts->firstWhere('subtype', 'cash')?->id" col="col-md-6" required />
            <x-input name="expires_on" label="Valid until (optional)" type="date" col="col-md-6" />
        @else
            <div class="col-md-6 mb-3">
                <label class="form-label" for="value">{{ __('Discount') }} <span class="text-danger">*</span></label>
                <div class="input-group"><input type="number" step="any" min="0" name="value" id="value" value="{{ old('value') }}" @class(['form-control', 'is-invalid' => $errors->has('value')]) required>
                    <select name="value_type" class="form-select" style="max-width:110px"><option value="amount" @selected(old('value_type') !== 'percent')>Rs</option><option value="percent" @selected(old('value_type') === 'percent')>%</option></select></div>
                @error('value')<div class="invalid-feedback d-block">{{ $message }}</div>@enderror
            </div>
            <x-input name="min_amount" label="Smallest bill (Rs)" type="number" step="any" min="0" col="col-md-6" />
            <x-input name="max_uses" label="Can be used (times)" type="number" min="1" col="col-md-6" help="Blank = unlimited. 1 = a one-time code." />
            <div class="col-md-6 mb-3"><label class="form-label">{{ __('Only for customer (optional)') }}</label><x-party-select type="customer" :party="null" /></div>
            <x-input name="starts_on" label="From" type="date" col="col-md-6" />
            <x-input name="expires_on" label="Valid until" type="date" col="col-md-6" />
        @endif
        <x-input name="notes" label="Notes" col="col-12" />
        <div class="col-12 text-end"><a href="{{ route('coupons.index', ['kind' => $kind]) }}" class="btn btn-default">{{ __('Cancel') }}</a> <button class="btn btn-primary"><i class="fas fa-save"></i> {{ $kind === 'gift' ? __('Sell') : __('Save') }}</button></div>
    </form>
</x-card>
</div></div>
@endsection
