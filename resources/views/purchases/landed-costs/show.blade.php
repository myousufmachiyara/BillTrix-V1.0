@extends('layouts.app')
@section('title', __('Extra purchase expenses').' '.$doc->number)
@section('header-actions')
    @can('purchases.delete')
        <form method="POST" action="{{ route('landed-costs.destroy', $doc) }}" onsubmit="return confirm(@js(__('Delete these expenses? Item costs go back to what they were.')))">@csrf @method('DELETE')
            <button class="btn btn-sm btn-default text-danger"><i class="fas fa-trash"></i> {{ __('Delete') }}</button></form>
    @endcan
@endsection
@section('content')
<div class="row">
    <div class="col-lg-4">
        <x-card>
            <dl class="row mb-0">
                <dt class="col-5">{{ __('Date') }}</dt><dd class="col-7">{{ $doc->date->format('d-m-Y') }}</dd>
                <dt class="col-5">{{ __('Bills') }}</dt><dd class="col-7">@foreach ($doc->invoices as $inv)<a href="{{ route('invoices.show', ['purchases', $inv]) }}">{{ $inv->number }}</a>@if (! $loop->last), @endif @endforeach</dd>
                <dt class="col-5">{{ __('Spread') }}</dt><dd class="col-7">{{ __(\App\Models\LandedCost::METHODS[$doc->method]) }}</dd>
                <dt class="col-5">{{ __('Total') }}</dt><dd class="col-7 fw-semibold">{{ money($doc->total) }}</dd>
                <dt class="col-5">{{ __('Added to stock') }}</dt><dd class="col-7">{{ money($doc->to_stock) }}</dd>
                <dt class="col-5">{{ __('To cost of sales') }}</dt><dd class="col-7">{{ money($doc->to_cogs) }}</dd>
                <dt class="col-5">{{ __('Entered by') }}</dt><dd class="col-7">{{ $doc->creator?->name }}</dd>
                @if ($doc->notes)<dt class="col-5">{{ __('Notes') }}</dt><dd class="col-7">{{ $doc->notes }}</dd>@endif
            </dl>
        </x-card>
        <x-card title="Expenses" :body="false">
            <table class="table table-sm mb-0">
                @foreach ($doc->charges as $c)
                    <tr><td>{{ $c->description }}<div class="small text-muted">{{ $c->party ? __('Owed to :p', ['p' => $c->party->name]) : __('Paid from :a', ['a' => $c->account?->name]) }}</div></td><td class="num">{{ money($c->amount) }}</td></tr>
                @endforeach
            </table>
        </x-card>
    </div>
    <div class="col-lg-8">
        <x-card title="How it was spread" :body="false">
            <div class="table-responsive">
                <table class="table table-sm align-middle mb-0">
                    <thead class="table-light"><tr><th>{{ __('Item') }}</th><th class="num">{{ __('Qty') }}</th><th class="num">{{ __('Share') }}</th><th class="num">{{ __('Per unit') }}</th><th class="num d-none d-sm-table-cell">{{ __('Added to stock') }}</th><th class="num d-none d-sm-table-cell">{{ __('To cost of sales') }}</th></tr></thead>
                    @foreach ($doc->items as $i)
                        <tr>
                            <td>{{ $i->product?->name }}@if ($i->variant) — {{ $i->variant->name }}@endif<div class="small text-muted">{{ $i->product?->sku }}</div></td>
                            <td class="num">{{ rtrim(rtrim(number_format($i->quantity, 4), '0'), '.') }}</td>
                            <td class="num">{{ money($i->share) }}</td>
                            <td class="num">{{ $i->quantity > 0 ? money($i->share / $i->quantity) : '—' }}</td>
                            <td class="num d-none d-sm-table-cell">{{ money($i->to_stock) }}</td>
                            <td class="num d-none d-sm-table-cell">{{ $i->to_cogs > 0 ? money($i->to_cogs) : '—' }}</td>
                        </tr>
                    @endforeach
                </table>
            </div>
        </x-card>
    </div>
</div>
@endsection
