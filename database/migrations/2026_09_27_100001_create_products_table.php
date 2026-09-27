<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('products', function (Blueprint $table) {
            $table->id();
            $table->foreignId('merchant_id')->constrained('merchants')->cascadeOnDelete();
            $table->string('name');
            $table->string('sku', 100)->nullable();
            $table->string('barcode', 100)->nullable();
            $table->text('description')->nullable();
            $table->string('category', 100)->nullable();
            // Label of the smallest unit stock is counted in (the unit whose conversion_to_base = 1).
            $table->string('base_unit', 30)->default('pcs');
            // Cached running balance in base units. stock_movements is the source of truth;
            // this must always equal SUM(stock_movements.qty_base) for the product.
            $table->decimal('stock_qty', 15, 3)->default(0);
            // Last-cost costing: cost per BASE unit from the most recent stock-in.
            $table->decimal('default_cost', 18, 4)->nullable();
            $table->decimal('low_stock_threshold', 15, 3)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['merchant_id', 'sku']);
            $table->unique(['merchant_id', 'barcode']);
            $table->index(['merchant_id', 'is_active']);
            $table->index(['merchant_id', 'name']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('products');
    }
};
