<?php

namespace App\Console\Commands;

use App\Models\Business;
use App\Models\ShopifyStore;
use App\Services\ShopifyService;
use App\Support\Tenant;
use Illuminate\Console\Command;

/** Every 15 minutes: bill new Shopify orders and send stock, for every connected store that has it switched on. */
class ShopifySync extends Command
{
    protected $signature = 'billtrix:shopify-sync';

    protected $description = 'Import new Shopify orders and push stock to Shopify for every connected store';

    public function handle(ShopifyService $shopify): int
    {
        $stores = ShopifyStore::withoutGlobalScopes()->where('status', 'connected')->where(fn ($q) => $q->where('sync_orders', true)->orWhere('sync_stock', true))->get();
        foreach ($stores->groupBy('business_id') as $businessId => $list) {
            $business = Business::find($businessId);
            if (! $business?->is_active || ! $business->feature('shopify')) {
                continue;
            }
            Tenant::run($business, function () use ($list, $shopify) {
                foreach ($list as $store) {
                    $shopify->sync(ShopifyStore::find($store->id));
                    $this->line("Synced {$store->name}");
                }
            });
        }

        return self::SUCCESS;
    }
}
