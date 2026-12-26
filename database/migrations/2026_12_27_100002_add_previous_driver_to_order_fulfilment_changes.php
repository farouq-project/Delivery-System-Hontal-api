<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** The driver an order had before it was marked "ambil di toko" (small table; a column is only added) */
    public function up(): void
    {
        Schema::table('order_fulfilment_changes', function (Blueprint $table) {
            $table->foreignId('previous_driver_id')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('order_fulfilment_changes', fn (Blueprint $table) => $table->dropColumn('previous_driver_id'));
    }
};
