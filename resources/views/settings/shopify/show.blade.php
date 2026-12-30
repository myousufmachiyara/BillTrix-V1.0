@extends('layouts.app')
@section('title', 'Shopify: '.$store->name)
@section('header-actions')
    <a href="{{ route('shopify.index') }}" class="btn btn-default btn-sm"><i class="fas fa-list"></i> {{ __('All stores') }}</a>
@endsection
@section('content')
@php $go = fn ($a) => route('shopify.action', [$store, $a]); @endphp
@if ($store->last_error)<div class="alert alert-danger small"><i class="fas fa-exclamation-triangle"></i> {{ $store->last_error }}</div>@endif
<div class="row">
    <div class="col-lg-7">
        <x-card title="Do it now">
            <div class="row g-2">
                @foreach ([
                    ['import-products', 'fa-download', 'Import products', 'Bring Shopify products in. Ones with the same SKU or barcode as your items are linked; the rest are created.'],
                    ['push-products', 'fa-upload', 'Push new items', trans_choice(':count item is not on Shopify yet; they go as drafts.|:count items are not on Shopify yet; they go as drafts.', $pushable)],
                    ['push-stock', 'fa-boxes', 'Send stock', 'Set Shopify stock to what BillTrix has in :w.'],
                    ['push-prices', 'fa-tags', 'Send prices', 'Set Shopify prices to your BillTrix sale prices.'],
                    ['import-orders', 'fa-shopping-bag', 'Get new orders', 'Bill Shopify orders since the last check.'],
                ] as [$a, $icon, $label, $help])
                    <div class="col-md-6">
                        <form method="POST" action="{{ $go($a) }}" class="border rounded p-2 h-100 d-flex flex-column">
                            @csrf
                            <button class="btn btn-sm btn-outline-primary w-100 mb-1" @disabled(! $store->isConnected())><i class="fas {{ $icon }}"></i> {{ __($label) }}</button>
                            <div class="small text-muted">{{ __($help, ['w' => $store->warehouse?->name]) }}</div>
                            @if ($a === 'import-products')<div class="form-check small mt-1"><input class="form-check-input" type="checkbox" name="opening_stock" value="1" id="os"><label class="form-check-label" for="os">{{ __('Use Shopify stock as opening stock for new items') }}</label></div>@endif
                        </form>
                    </div>
                @endforeach
            </div>
        </x-card>
        <x-card title="Orders" :body="false">
            <div class="table-responsive"><table class="table table-sm align-middle mb-0">
                <thead class="table-light"><tr><th>{{ __('Order') }}</th><th>{{ __('Date') }}</th><th class="num">{{ __('Total') }}</th><th>{{ __('In BillTrix') }}</th></tr></thead>
                @forelse ($orders as $o)
                    <tr>
                        <td class="fw-semibold">{{ $o->name }}</td>
                        <td class="small">{{ $o->ordered_at?->format('d-m-Y H:i') }}</td>
                        <td class="num">{{ money($o->total) }}</td>
                        <td>
                            @if ($o->invoice)<a href="{{ route('invoices.show', ['sales', $o->invoice]) }}">{{ $o->invoice->number }}</a>@endif
                            @if ($o->status === 'failed')
                                <span class="badge bg-danger">{{ __('Not billed') }}</span>
                                <form method="POST" action="{{ route('shopify.retry', [$store, $o]) }}" class="d-inline">@csrf<button class="btn btn-xs btn-outline-danger py-0">{{ __('Retry') }}</button></form>
                            @elseif ($o->status === 'skipped')<span class="badge bg-secondary">{{ __('Skipped') }}</span>@endif
                            @if ($o->message)<div class="small text-muted">{{ $o->message }}</div>@endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="4" class="text-muted p-3">{{ __('No orders yet.') }}</td></tr>
                @endforelse
            </table></div>
        </x-card>
    </div>
    <div class="col-lg-5">
        <x-card title="Settings">
            <p class="small mb-2"><span @class(['badge', 'bg-success' => $store->status === 'connected', 'bg-danger' => $store->status !== 'connected'])>{{ __(ucfirst($store->status)) }}</span>
                {{ $store->shop_domain }} · {{ trans_choice(':count linked item|:count linked items', $store->links_count) }}</p>
            <form method="POST" action="{{ route('shopify.update', $store) }}" class="row">
                @csrf @method('PUT')
                <x-input name="name" label="Name" :value="$store->name" required col="col-12" />
                <x-select name="warehouse_id" label="Stock comes from / orders billed from" :options="$warehouses" :value="$store->warehouse_id" col="col-12" />
                <x-select name="account_id" label="Paid orders go to" :options="$accounts" :value="$store->account_id" placeholder="Main bank account" col="col-12" />
                <x-input name="location_id" label="Shopify location ID" :value="$store->location_id" col="col-12" help="Found when connecting. Change only if stock should go to another Shopify location." />
                <x-input name="brands" label="Brands for this store" type="textarea" rows="2" :value="$store->brands" col="col-12" help="One per line. Only these brands are pushed here; blank = all items." />
                <x-check name="sync_orders" label="Bill new orders every 15 minutes" :checked="$store->sync_orders" col="col-12" />
                <x-check name="sync_stock" label="Send stock every 15 minutes" :checked="$store->sync_stock" col="col-12" />
                <div class="col-12 d-flex justify-content-between">
                    <x-delete :action="route('shopify.destroy', $store)" label="Disconnect" confirm="Disconnect this store? Links to its products are removed; bills already made stay." />
                    <button class="btn btn-primary btn-sm"><i class="fas fa-save"></i> {{ __('Save') }}</button>
                </div>
            </form>
        </x-card>
        <x-card title="History" :body="false">
            <ul class="list-group list-group-flush small">
                @forelse ($logs as $l)
                    <li class="list-group-item">
                        <div class="d-flex justify-content-between"><strong>{{ __(ucfirst(str_replace('_', ' ', $l->action))) }}</strong>
                            <span @class(['badge', 'bg-success' => $l->status === 'ok', 'bg-warning text-dark' => $l->status === 'partial', 'bg-danger' => $l->status === 'failed'])>{{ __(ucfirst($l->status)) }}</span></div>
                        <div class="text-muted">{{ $l->created_at->format('d-m-Y H:i') }} · {{ $l->user?->name ?? __('automatic') }}</div>
                        <div style="white-space: pre-line; max-height: 8em; overflow: auto">{{ $l->message }}</div>
                    </li>
                @empty
                    <li class="list-group-item text-muted">{{ __('Nothing yet.') }}</li>
                @endforelse
            </ul>
        </x-card>
    </div>
</div>
@endsection
