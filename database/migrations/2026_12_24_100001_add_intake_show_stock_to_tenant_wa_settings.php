<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Chat orders: whether the bot tells customers how many units are in stock ("stok 12 tray").
 * Off by default: product answers say "ready" or "habis" only.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('tenant_wa_settings', 'intake_show_stock')) {
            return;
        }
        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement('SET SESSION lock_wait_timeout = 5');
            DB::statement('ALTER TABLE tenant_wa_settings ADD COLUMN intake_show_stock TINYINT(1) NOT NULL DEFAULT 0, ALGORITHM=INSTANT');
            return;
        }
        Schema::table('tenant_wa_settings', fn (Blueprint $t) => $t->boolean('intake_show_stock')->default(false));
    }

    public function down(): void
    {
        if (Schema::hasColumn('tenant_wa_settings', 'intake_show_stock')) {
            Schema::table('tenant_wa_settings', fn (Blueprint $t) => $t->dropColumn('intake_show_stock'));
        }
    }
};
