<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Who gave an order to a driver or took it back, when, and the driver before. A new table only: no existing table
     * is altered. Used for the "perlu dicek" flag on pickups and cancelled orders that once had a driver.
     */
    public function up(): void
    {
        Schema::create('order_driver_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('merchant_id');
            $table->foreignId('order_id')->index();
            $table->string('action', 10);                     // assigned | released
            $table->foreignId('driver_id')->nullable();       // the driver after the change (null when released)
            $table->foreignId('previous_driver_id')->nullable();
            $table->string('source', 20)->nullable();         // where it happened: order, route, kirim, system
            $table->foreignId('user_id')->nullable();
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('order_driver_events');
    }
};
