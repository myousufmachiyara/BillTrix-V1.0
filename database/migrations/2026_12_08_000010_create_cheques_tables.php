<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Post-dated cheques, received from customers and issued to suppliers.
        Schema::create('cheques', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            $table->string('direction', 10);                 // received | issued
            $table->foreignId('party_id')->constrained()->restrictOnDelete();
            $table->string('bank_name', 100);                // drawer's bank (received) or our bank (issued)
            $table->foreignId('bank_account_id')->nullable()->constrained('accounts')->nullOnDelete();
            $table->string('cheque_no', 40);
            $table->date('cheque_date');                     // when it can be presented
            $table->decimal('amount', 16, 2);
            $table->string('status', 12)->default('pending'); // pending | deposited | cleared | bounced | cancelled | returned
            $table->date('status_date');
            $table->foreignId('voucher_id')->nullable()->constrained('journal_entries')->nullOnDelete();   // posted when cleared
            $table->foreignId('reversal_id')->nullable()->constrained('journal_entries')->nullOnDelete();  // posted when a cleared cheque bounces
            $table->decimal('bounce_charge', 16, 2)->default(0);
            $table->json('allocations')->nullable();         // [{invoice_id, amount}] settled when it clears
            $table->text('remarks')->nullable();
            $table->string('image_path')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['business_id', 'party_id', 'bank_name', 'cheque_no'], 'cheques_party_bank_no_unique');
            $table->index(['business_id', 'status', 'cheque_date']);
        });

        // Every status change, with who did it and when.
        Schema::create('cheque_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->foreignId('cheque_id')->constrained()->cascadeOnDelete();
            $table->string('status', 12);
            $table->date('date');
            $table->text('remarks')->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cheque_events');
        Schema::dropIfExists('cheques');
    }
};
