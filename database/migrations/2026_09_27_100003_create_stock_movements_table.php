<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Append-only stock ledger. Rows are never updated or deleted — corrections are new rows.
        Schema::create('stock_movements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('merchant_id')->constrained('merchants')->cascadeOnDelete();
            // restrict: a product with ledger history can only be archived, never hard-deleted.
            $table->foreignId('product_id')->constrained('products')->restrictOnDelete();
            $table->foreignId('product_unit_id')->nullable()->constrained('product_units')->nullOnDelete();
            $table->string('type', 20); // in | out | adjustment | sale
            // Quantity in the unit the user worked in (always positive, for display: "2 tray").
            $table->decimal('qty', 15, 3);
            $table->string('unit_label', 30);
            $table->decimal('conversion_to_base', 15, 3)->default(1);
            // Signed quantity in base units: + adds stock, - removes stock. SUM() = stock level.
            $table->decimal('qty_base', 15, 3);
            // Cost per movement unit as entered (e.g. Rp45.000 per tray) and per base unit.
            // Stored per row so later purchases at a different cost never rewrite history.
            $table->decimal('unit_cost', 15, 2)->nullable();
            $table->decimal('base_unit_cost', 18, 4)->nullable();
            $table->decimal('stock_before', 15, 3);
            $table->decimal('stock_after', 15, 3);
            $table->string('reference_type', 50)->nullable();
            $table->unsignedBigInteger('reference_id')->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['merchant_id', 'product_id', 'created_at']);
            $table->index(['merchant_id', 'type', 'created_at']);
            $table->index(['reference_type', 'reference_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_movements');
    }
};
