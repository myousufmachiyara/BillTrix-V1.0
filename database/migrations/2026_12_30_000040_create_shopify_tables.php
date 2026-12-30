<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One row per connected Shopify store (a business can have several).
        Schema::create('shopify_stores', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->string('name', 120);
            $table->string('shop_domain', 190);                    // yourstore.myshopify.com
            $table->text('encrypted_token')->nullable();
            $table->text('encrypted_client_id')->nullable();
            $table->text('encrypted_client_secret')->nullable();
            $table->timestamp('token_expires_at')->nullable();
            $table->string('oauth_state', 64)->nullable();
            $table->string('status', 12)->default('pending');      // pending | connected | failed
            $table->foreignId('warehouse_id')->nullable()->constrained()->nullOnDelete();   // stock sent to Shopify comes from here; orders are billed from here
            $table->string('location_id', 40)->nullable();         // Shopify location for stock
            $table->foreignId('party_id')->nullable()->constrained()->nullOnDelete();       // customer account for Shopify orders
            $table->foreignId('account_id')->nullable()->constrained()->nullOnDelete();     // where paid orders' money is recorded
            $table->text('brands')->nullable();                     // only these brands are pushed (blank = all)
            $table->boolean('sync_orders')->default(true);
            $table->boolean('sync_stock')->default(true);
            $table->timestamp('orders_since')->nullable();
            $table->timestamp('last_sync_at')->nullable();
            $table->string('last_error', 500)->nullable();
            $table->timestamps();
            $table->unique(['business_id', 'shop_domain']);
        });
        Schema::create('shopify_links', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shopify_store_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->foreignId('variant_id')->nullable()->constrained('product_variants')->cascadeOnDelete();
            $table->string('shopify_product_id', 40);
            $table->string('shopify_variant_id', 40);
            $table->string('inventory_item_id', 40)->nullable();
            $table->timestamps();
            $table->unique(['shopify_store_id', 'shopify_variant_id']);
            $table->index(['shopify_store_id', 'product_id']);
        });
        Schema::create('shopify_orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shopify_store_id')->constrained()->cascadeOnDelete();
            $table->string('shopify_order_id', 40);
            $table->string('name', 40);                            // #1001
            $table->timestamp('ordered_at')->nullable();
            $table->decimal('total', 16, 2)->default(0);
            $table->foreignId('invoice_id')->nullable()->constrained()->nullOnDelete();
            $table->string('status', 12);                          // imported | failed | skipped
            $table->string('message', 500)->nullable();
            $table->json('payload')->nullable();                   // kept for retry
            $table->timestamps();
            $table->unique(['shopify_store_id', 'shopify_order_id']);
        });
        Schema::create('shopify_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shopify_store_id')->constrained()->cascadeOnDelete();
            $table->string('action', 20);                          // import_products | push_products | push_stock | push_prices | import_orders
            $table->string('status', 12);                          // ok | partial | failed
            $table->unsignedInteger('done')->default(0);
            $table->unsignedInteger('failed')->default(0);
            $table->text('message')->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['shopify_logs', 'shopify_orders', 'shopify_links', 'shopify_stores'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
