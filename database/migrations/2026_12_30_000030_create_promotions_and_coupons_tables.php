<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Offers applied automatically on sales.
        Schema::create('promotions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->string('name', 120);
            $table->string('type', 12);                       // percent | buy_get | bill
            $table->decimal('value', 8, 2)->default(0);       // % off (percent, bill)
            $table->string('applies_to', 12)->default('all'); // all | category | products  (percent, buy_get)
            $table->foreignId('category_id')->nullable()->constrained()->nullOnDelete();
            $table->decimal('buy_qty', 12, 4)->nullable();
            $table->decimal('get_qty', 12, 4)->nullable();
            $table->decimal('min_amount', 16, 2)->nullable(); // bill offers
            $table->date('starts_on')->nullable();
            $table->date('ends_on')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->index(['business_id', 'is_active']);
        });
        Schema::create('product_promotion', function (Blueprint $table) {
            $table->foreignId('promotion_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->primary(['promotion_id', 'product_id']);
        });
        Schema::create('promotion_uses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('promotion_id')->constrained()->cascadeOnDelete();
            $table->foreignId('invoice_id')->constrained()->cascadeOnDelete();
            $table->decimal('amount', 16, 2);
        });

        // Discount coupons and prepaid gift vouchers.
        Schema::create('coupons', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->string('code', 40);
            $table->string('kind', 10);                        // discount | gift
            $table->string('value_type', 10)->default('amount'); // amount | percent (discount coupons)
            $table->decimal('value', 16, 2);                   // gift: face value; discount: Rs or %
            $table->decimal('min_amount', 16, 2)->nullable();
            $table->unsignedInteger('max_uses')->nullable();   // discount coupons
            $table->date('starts_on')->nullable();
            $table->date('expires_on')->nullable();
            $table->foreignId('party_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('issue_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete(); // gift: the sale of the voucher
            $table->boolean('is_active')->default(true);
            $table->string('notes', 255)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['business_id', 'code']);
        });
        Schema::create('coupon_uses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('coupon_id')->constrained()->cascadeOnDelete();
            $table->foreignId('invoice_id')->constrained()->cascadeOnDelete();
            $table->decimal('amount', 16, 2);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['coupon_uses', 'coupons', 'promotion_uses', 'product_promotion', 'promotions'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
