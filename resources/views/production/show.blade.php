@extends('layouts.app')
@section('title', __('Production').' '.$run->number)
@section('header-actions')
    <button onclick="window.print()" class="btn btn-success btn-sm"><i class="fas fa-print"></i> {{ __('Print') }}</button>
    @can('production.delete')<x-delete :action="route('production.destroy', $run)" label="Delete" confirm="Delete this production run? Materials go back to stock and the finished goods come out." />@endcan
@endsection
@section('content')
<div class="row">
    <div class="col-lg-4">
        <x-card>
            <dl class="row mb-0">
                <dt class="col-5">{{ __('Date') }}</dt><dd class="col-7">{{ $run->date->format('d-m-Y') }}</dd>
                <dt class="col-5">{{ __('Made') }}</dt><dd class="col-7 fw-semibold">{{ qty($run->quantity) }} {{ $run->product->unit?->short_name }} × {{ $run->product->name }}@if ($run->variant) — {{ $run->variant->name }}@endif</dd>
                @if ($run->recipe)<dt class="col-5">{{ __('Recipe') }}</dt><dd class="col-7">{{ $run->recipe->name }}</dd>@endif
                @if ($run->batch_no)<dt class="col-5">{{ __('Batch') }}</dt><dd class="col-7">{{ $run->batch_no }}@if ($run->expiry_date) · {{ __('exp') }} {{ $run->expiry_date->format('d-m-Y') }}@endif</dd>@endif
                <dt class="col-5">{{ __('Materials from') }}</dt><dd class="col-7">{{ $run->warehouse?->name }}</dd>
                <dt class="col-5">{{ __('Goods to') }}</dt><dd class="col-7">{{ $run->outputWarehouse?->name }}</dd>
                <dt class="col-5">{{ __('Materials') }}</dt><dd class="col-7">{{ money($run->material_cost) }}</dd>
                <dt class="col-5">{{ __('Labour / overhead') }}</dt><dd class="col-7">{{ money($run->labour_cost) }}</dd>
                <dt class="col-5">{{ __('Total cost') }}</dt><dd class="col-7 fw-semibold">{{ money($run->total_cost) }}</dd>
                <dt class="col-5">{{ __('Cost per unit') }}</dt><dd class="col-7 fw-bold">{{ money($run->unit_cost) }}</dd>
                <dt class="col-5">{{ __('Entered by') }}</dt><dd class="col-7">{{ $run->creator?->name }}</dd>
                @if ($run->notes)<dt class="col-5">{{ __('Notes') }}</dt><dd class="col-7">{{ $run->notes }}</dd>@endif
            </dl>
        </x-card>
    </div>
    <div class="col-lg-8">
        <x-card title="Raw materials used" :body="false">
            <table class="table table-sm mb-0">
                <thead class="table-light"><tr><th>{{ __('Material') }}</th><th class="num">{{ __('Qty') }}</th><th class="num">{{ __('Cost') }}</th><th class="num">{{ __('Amount') }}</th></tr></thead>
                @foreach ($run->items as $i)
                    <tr><td>{{ $i->product?->name }}@if ($i->variant) — {{ $i->variant->name }}@endif @if ($i->batch_no)<span class="small text-muted">({{ $i->batch_no }})</span>@endif</td>
                        <td class="num">{{ qty($i->quantity) }} {{ $i->product?->unit?->short_name }}</td><td class="num">{{ money($i->unit_cost) }}</td><td class="num">{{ money($i->quantity * $i->unit_cost) }}</td></tr>
                @endforeach
                <tfoot class="table-light"><tr><th colspan="3">{{ __('Total') }}</th><th class="num">{{ money($run->material_cost) }}</th></tr></tfoot>
            </table>
        </x-card>
    </div>
</div>
@endsection
