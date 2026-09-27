<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // POS sales ledger. Walk-in sales live only here; a delivery sale also creates a
        // normal delivery_orders row (linked below) so the existing dispatch flow runs unchanged.
        Schema::create('pos_transactions', function (Blueprint $table) {
            $table->id();
            $table->string('ulid', 26)->unique();
            $table->foreignId('merchant_id')->constrained('merchants')->cascadeOnDelete();
            $table->string('transaction_number', 50);
            $table->string('type', 20);                    // walk_in | delivery
            $table->string('status', 20)->default('completed');
            $table->foreignId('delivery_order_id')->nullable()->constrained('delivery_orders')->nullOnDelete();

            $table->foreignId('customer_id')->nullable()->constrained('customers')->nullOnDelete();
            $table->string('customer_name')->nullable();
            $table->string('customer_phone', 20)->nullable();

            $table->decimal('subtotal', 15, 2)->default(0);
            $table->decimal('discount', 15, 2)->default(0);
            $table->decimal('delivery_fee', 15, 2)->default(0);
            $table->decimal('total', 15, 2)->default(0);

            $table->string('payment_method', 50)->nullable();
            // Null on a delivery sale means payment is collected on delivery.
            $table->decimal('amount_paid', 15, 2)->nullable();
            $table->decimal('change_amount', 15, 2)->nullable();

            $table->string('cashier_name', 100)->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->unique(['merchant_id', 'transaction_number']);
            $table->index(['merchant_id', 'created_at']);
            $table->index(['merchant_id', 'type']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pos_transactions');
    }
};
