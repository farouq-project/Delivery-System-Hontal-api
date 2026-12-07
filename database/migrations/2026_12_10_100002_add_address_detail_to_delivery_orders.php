<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * delivery_orders is a busy table. On MySQL/MariaDB the nullable column is added with
     * ALGORITHM=INSTANT (a metadata-only change: no table copy, no row lock) and a short
     * lock_wait_timeout, so the ALTER fails within seconds instead of queueing behind a long
     * transaction and blocking the table. If INSTANT is not possible, the statement fails and
     * nothing changes.
     */
    public function up(): void
    {
        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement('SET SESSION lock_wait_timeout = 5');
            DB::statement('ALTER TABLE delivery_orders ADD COLUMN address_detail TEXT NULL AFTER delivery_notes, ALGORITHM=INSTANT');
            return;
        }
        Schema::table('delivery_orders', function (Blueprint $table) {
            $table->text('address_detail')->nullable();
        });
    }

    public function down(): void
    {
        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement('SET SESSION lock_wait_timeout = 5');
            DB::statement('ALTER TABLE delivery_orders DROP COLUMN address_detail, ALGORITHM=INSTANT');
            return;
        }
        Schema::table('delivery_orders', function (Blueprint $table) {
            $table->dropColumn('address_detail');
        });
    }
};
