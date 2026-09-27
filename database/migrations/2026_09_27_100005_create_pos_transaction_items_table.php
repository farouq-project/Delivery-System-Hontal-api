<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Every *_snapshot / price / cost column is copied at sale time and never recalculated,
        // so renaming a product or changing its price or cost leaves past sales unchanged.
        Schema::create('pos_transaction_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('pos_transaction_id')->constrained('pos_transactions')->cascadeOnDelete();
            $table->foreignId('merchant_id')->constrained('merchants')->cascadeOnDelete();
            $table->foreignId('product_id')->nullable()->constrained('products')->nullOnDelete();
            $table->foreignId('product_unit_id')->nullable()->constrained('product_units')->nullOnDelete();

            $table->string('name_snapshot');
            $table->string('sku_snapshot', 100)->nullable();
            $table->string('unit_label_snapshot', 30);
            $table->decimal('conversion_snapshot', 15, 3)->default(1);

            $table->decimal('qty', 15, 3);                 // in the selling unit
            $table->decimal('qty_base', 15, 3);            // qty * conversion
            $table->decimal('unit_price', 15, 2);          // selling price per selling unit
            $table->decimal('unit_cost', 15, 2)->nullable(); // cost per selling unit at sale time
            $table->decimal('subtotal', 15, 2);
            $table->timestamps();

            $table->index(['merchant_id', 'product_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pos_transaction_items');
    }
};
