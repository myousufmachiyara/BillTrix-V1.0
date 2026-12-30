@extends('layouts.app')
@section('title', __('Shopify'))
@section('content')
<div class="row">
    <div class="col-lg-7">
        <x-card title="Connected stores" :body="false">
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead class="table-light"><tr><th>{{ __('Store') }}</th><th>{{ __('Status') }}</th><th class="num">{{ __('Linked items') }}</th><th class="d-none d-md-table-cell">{{ __('Last sync') }}</th></tr></thead>
                    @forelse ($stores as $s)
                        <tr>
                            <td><a href="{{ route('shopify.show', $s) }}" class="fw-semibold">{{ $s->name }}</a><div class="small text-muted">{{ $s->shop_domain }}</div></td>
                            <td><span @class(['badge', 'bg-success' => $s->status === 'connected', 'bg-warning text-dark' => $s->status === 'pending', 'bg-danger' => $s->status === 'failed'])>{{ __(ucfirst($s->status)) }}</span>
                                @if ($s->failed_orders_count)<div class="small text-danger">{{ trans_choice(':count order needs attention|:count orders need attention', $s->failed_orders_count) }}</div>@endif</td>
                            <td class="num">{{ number_format($s->links_count) }}</td>
                            <td class="d-none d-md-table-cell small">{{ $s->last_sync_at?->diffForHumans() ?? '—' }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="4" class="text-center text-muted py-5">{{ __('No store connected yet.') }}</td></tr>
                    @endforelse
                </table>
            </div>
        </x-card>
        <x-card title="What the connection does">
            <ul class="small mb-0 ps-3">
                <li>{{ __('Products: import your Shopify products (linked to your items by SKU or barcode) or push new items to Shopify as drafts.') }}</li>
                <li>{{ __('Stock: BillTrix sends the stock of the chosen warehouse to Shopify every 15 minutes, so you never oversell.') }}</li>
                <li>{{ __('Orders: new Shopify orders become sale invoices automatically. Paid orders are settled; cash-on-delivery orders stay on the Shopify customer\'s account until the courier pays you.') }}</li>
                <li>{{ __('Prices: send your sale prices to Shopify with one click.') }}</li>
            </ul>
        </x-card>
    </div>
    <div class="col-lg-5">
        <x-card title="Connect a store">
            <form method="POST" action="{{ route('shopify.store') }}" class="row" autocomplete="off">
                @csrf
                <x-input name="name" label="Name in BillTrix" required col="col-12" placeholder="{{ __('e.g. Online Store') }}" />
                <x-input name="shop_domain" label="Store address" required col="col-12" placeholder="yourstore.myshopify.com" help="Shopify Admin → Settings → Domains shows it." />
                <div class="col-12 mb-2">
                    <div class="btn-group w-100" role="group">
                        <input type="radio" class="btn-check" name="method" id="m-token" value="token" @checked(old('method', 'token') === 'token')><label class="btn btn-outline-secondary btn-sm" for="m-token">{{ __('Access token') }}</label>
                        <input type="radio" class="btn-check" name="method" id="m-client" value="client" @checked(old('method') === 'client')><label class="btn btn-outline-secondary btn-sm" for="m-client">{{ __('Client ID + secret') }}</label>
                    </div>
                </div>
                <div data-m="token" class="col-12"><x-input name="token" label="Admin API access token" type="password" col="col-12 px-0" placeholder="shpat_…" help="Shopify Admin → Settings → Apps → Develop apps → your app → API credentials." /></div>
                <div data-m="client" class="col-12 row px-0 mx-0">
                    <x-input name="client_id" label="Client ID" col="col-12" />
                    <x-input name="client_secret" label="Client secret" type="password" col="col-12" help="From the Dev Dashboard app installed on this store. BillTrix renews the 24-hour token by itself." />
                </div>
                <x-select name="warehouse_id" label="Stock comes from" :options="$warehouses" col="col-md-6" />
                <x-select name="account_id" label="Paid orders go to" :options="$accounts" placeholder="Main bank account" col="col-md-6" />
                <p class="small text-muted col-12">{{ __('The app needs these permissions: read/write products, read/write inventory, read orders, read locations.') }}</p>
                <div class="col-12"><button class="btn btn-primary w-100"><i class="fab fa-shopify"></i> {{ __('Connect') }}</button></div>
            </form>
        </x-card>
    </div>
</div>
@endsection
@push('scripts')
<script>
$(function () {
    const sync = () => { const m = $('[name=method]:checked').val(); $('[data-m]').each(function () { $(this).toggle($(this).data('m') === m); }); };
    $('[name=method]').on('change', sync); sync();
});
</script>
@endpush
