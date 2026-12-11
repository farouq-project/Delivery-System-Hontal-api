<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * merchant_settings is small (one row per merchant). Two columns with a default, for the
     * driver fuel estimate on the klotter page: how far a vehicle goes on a litre, and the price
     * of a litre. On MySQL/MariaDB they are added with ALGORITHM=INSTANT (no table copy) and a short
     * lock_wait_timeout, so the ALTER fails within seconds instead of queueing; if INSTANT is not
     * possible, nothing changes.
     */
    public function up(): void
    {
        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement('SET SESSION lock_wait_timeout = 5');
            DB::statement('ALTER TABLE merchant_settings'
                . ' ADD COLUMN fuel_km_per_litre DECIMAL(5,1) NOT NULL DEFAULT 35.0 AFTER klotter_size,'
                . ' ADD COLUMN fuel_price_per_litre INT UNSIGNED NOT NULL DEFAULT 10000 AFTER fuel_km_per_litre,'
                . ' ALGORITHM=INSTANT');
            return;
        }
        Schema::table('merchant_settings', function (Blueprint $table) {
            $table->decimal('fuel_km_per_litre', 5, 1)->default(35.0);
            $table->unsignedInteger('fuel_price_per_litre')->default(10000);
        });
    }

    public function down(): void
    {
        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement('SET SESSION lock_wait_timeout = 5');
            DB::statement('ALTER TABLE merchant_settings DROP COLUMN fuel_km_per_litre, DROP COLUMN fuel_price_per_litre, ALGORITHM=INSTANT');
            return;
        }
        Schema::table('merchant_settings', function (Blueprint $table) {
            $table->dropColumn(['fuel_km_per_litre', 'fuel_price_per_litre']);
        });
    }
};
