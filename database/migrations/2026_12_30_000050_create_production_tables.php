<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Recipes / bills of materials: what one batch of a finished item uses.
        Schema::create('recipes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->string('name', 120);
            $table->foreignId('product_id')->constrained()->restrictOnDelete();                       // finished item
            $table->foreignId('variant_id')->nullable()->constrained('product_variants')->restrictOnDelete();
            $table->decimal('output_quantity', 16, 4)->default(1);   // base units one batch makes
            $table->decimal('labour_cost', 16, 2)->default(0);       // labour / overhead per batch
            $table->string('notes', 500)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
        Schema::create('recipe_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('recipe_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->foreignId('variant_id')->nullable()->constrained('product_variants')->restrictOnDelete();
            $table->decimal('quantity', 16, 4);                       // base units per batch
        });

        // Production runs: raw materials out, finished goods in at their real cost.
        Schema::create('productions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->foreignId('warehouse_id')->constrained()->restrictOnDelete();        // raw materials from here
            $table->foreignId('output_warehouse_id')->constrained('warehouses')->restrictOnDelete();
            $table->foreignId('recipe_id')->nullable()->constrained()->nullOnDelete();
            $table->string('number', 30);
            $table->date('date');
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->foreignId('variant_id')->nullable()->constrained('product_variants')->restrictOnDelete();
            $table->decimal('quantity', 16, 4);                       // finished base units made
            $table->string('batch_no', 50)->nullable();
            $table->date('expiry_date')->nullable();
            $table->decimal('material_cost', 16, 2)->default(0);
            $table->decimal('labour_cost', 16, 2)->default(0);
            $table->foreignId('labour_account_id')->nullable()->constrained('accounts')->nullOnDelete();
            $table->decimal('total_cost', 16, 2)->default(0);
            $table->decimal('unit_cost', 16, 4)->default(0);
            $table->string('notes', 500)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['business_id', 'number']);
        });
        Schema::create('production_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('production_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->foreignId('variant_id')->nullable()->constrained('product_variants')->restrictOnDelete();
            $table->decimal('quantity', 16, 4);
            $table->decimal('unit_cost', 16, 4)->default(0);
            $table->string('batch_no', 50)->nullable();
        });
    }

    public function down(): void
    {
        foreach (['production_items', 'productions', 'recipe_items', 'recipes'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
