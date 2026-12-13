<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Two chat-order switches per merchant (both off by default): the order form for a first-time
     * customer, and starting the bot by itself when nobody took up a customer's message within
     * the given minutes. tenant_wa_settings is small (one row per merchant); on MySQL/MariaDB the
     * columns are added with ALGORITHM=INSTANT and a short lock_wait_timeout.
     */
    public function up(): void
    {
        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement('SET SESSION lock_wait_timeout = 5');
            DB::statement('ALTER TABLE tenant_wa_settings'
                . ' ADD COLUMN intake_order_form TINYINT(1) NOT NULL DEFAULT 0,'
                . ' ADD COLUMN intake_auto_start_minutes TINYINT UNSIGNED NULL DEFAULT NULL,'
                . ' ALGORITHM=INSTANT');
            return;
        }
        Schema::table('tenant_wa_settings', function (Blueprint $table) {
            $table->boolean('intake_order_form')->default(false);
            $table->unsignedTinyInteger('intake_auto_start_minutes')->nullable();
        });
    }

    public function down(): void
    {
        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement('SET SESSION lock_wait_timeout = 5');
            DB::statement('ALTER TABLE tenant_wa_settings DROP COLUMN intake_order_form, DROP COLUMN intake_auto_start_minutes, ALGORITHM=INSTANT');
            return;
        }
        Schema::table('tenant_wa_settings', function (Blueprint $table) {
            $table->dropColumn(['intake_order_form', 'intake_auto_start_minutes']);
        });
    }
};
