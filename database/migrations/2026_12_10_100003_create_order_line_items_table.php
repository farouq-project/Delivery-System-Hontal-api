<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * One row per product line of an order (new orders from New Order, POS and chat), with the
     * product, unit, quantity and the unit price at order time when it is known. Orders made
     * before this keep only delivery_orders.items. A new table: no existing table is altered.
     */
    public function up(): void
    {
        Schema::create('order_line_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('merchant_id')->constrained('merchants')->cascadeOnDelete();
            $table->foreignId('delivery_order_id')->constrained('delivery_orders')->cascadeOnDelete();
            $table->foreignId('customer_id')->nullable()->constrained('customers')->nullOnDelete();
            $table->foreignId('product_id')->nullable()->constrained('products')->nullOnDelete();
            $table->foreignId('product_unit_id')->nullable()->constrained('product_units')->nullOnDelete();
            $table->string('name');                         // product name at order time
            $table->string('unit', 30)->nullable();         // unit label at order time
            $table->decimal('quantity', 15, 3)->nullable();
            $table->decimal('unit_price', 15, 2)->nullable(); // null when the order has no price per product
            $table->decimal('line_total', 15, 2)->nullable();
            $table->string('source', 10);                   // manual | pos | chat
            $table->unsignedSmallInteger('position')->default(0);
            $table->timestamps();

            $table->index(['merchant_id', 'delivery_order_id']);
            $table->index(['merchant_id', 'customer_id', 'product_id']);
            $table->index(['merchant_id', 'product_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('order_line_items');
    }
};
