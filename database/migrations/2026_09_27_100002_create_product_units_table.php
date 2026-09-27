<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('product_units', function (Blueprint $table) {
            $table->id();
            // merchant_id is duplicated from the product so units are tenant-scoped on their own —
            // a unit looked up by id from a request payload can never cross merchants.
            $table->foreignId('merchant_id')->constrained('merchants')->cascadeOnDelete();
            $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
            $table->string('unit_label', 30);
            // How many base units one of this unit equals (base unit itself = 1, tray = 30).
            $table->decimal('conversion_to_base', 15, 3)->default(1);
            $table->decimal('selling_price', 15, 2)->default(0);
            $table->boolean('is_default')->default(false);
            $table->boolean('is_active')->default(true);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();

            $table->unique(['product_id', 'unit_label']);
            $table->index(['merchant_id', 'product_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('product_units');
    }
};
