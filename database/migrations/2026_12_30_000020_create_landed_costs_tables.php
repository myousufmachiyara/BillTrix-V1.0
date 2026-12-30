<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Extra purchase expenses (customs, transport, clearing …) added to the cost of purchased items after the bill.
        Schema::create('landed_costs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            $table->string('number', 30);
            $table->date('date');
            $table->string('method', 10)->default('value'); // value | quantity
            $table->decimal('total', 16, 2)->default(0);
            $table->decimal('to_stock', 16, 2)->default(0);
            $table->decimal('to_cogs', 16, 2)->default(0);
            $table->string('notes', 500)->nullable();
            $table->unsignedBigInteger('last_movement_id')->default(0); // stock moved after this can't be undone exactly
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['business_id', 'number']);
        });
        Schema::create('landed_cost_invoices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('landed_cost_id')->constrained()->cascadeOnDelete();
            $table->foreignId('invoice_id')->constrained()->restrictOnDelete();
            $table->unique(['landed_cost_id', 'invoice_id']);
        });
        Schema::create('landed_cost_charges', function (Blueprint $table) {
            $table->id();
            $table->foreignId('landed_cost_id')->constrained()->cascadeOnDelete();
            $table->string('description', 120);
            $table->decimal('amount', 16, 2);
            $table->foreignId('party_id')->nullable()->constrained()->restrictOnDelete();    // owed to this supplier (transporter, agent …)
            $table->foreignId('account_id')->nullable()->constrained()->restrictOnDelete();  // or paid now from cash / bank
        });
        Schema::create('landed_cost_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('landed_cost_id')->constrained()->cascadeOnDelete();
            $table->foreignId('invoice_item_id')->constrained()->restrictOnDelete();
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->foreignId('variant_id')->nullable()->constrained('product_variants')->restrictOnDelete();
            $table->decimal('quantity', 16, 4);       // base units on the bill line
            $table->decimal('share', 16, 2);          // part of the expenses for this line
            $table->decimal('on_hand', 16, 4)->default(0);
            $table->decimal('to_stock', 16, 2)->default(0);
            $table->decimal('to_cogs', 16, 2)->default(0);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('landed_cost_items');
        Schema::dropIfExists('landed_cost_charges');
        Schema::dropIfExists('landed_cost_invoices');
        Schema::dropIfExists('landed_costs');
    }
};
