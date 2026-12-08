<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Small tables only: wa_intakes (the bot's chat orders) and tenant_wa_settings (one row per
     * merchant using WhatsApp). Columns with a default or nullable. On MySQL/MariaDB they are added
     * with ALGORITHM=INSTANT (no table copy) and a short lock_wait_timeout, so an ALTER fails within
     * seconds instead of queueing behind a long transaction; if INSTANT is not possible, nothing changes.
     *
     * wa_intakes: the bot stays with the customer after the order is created, until it is
     * delivered, failed or cancelled ("after-order mode"): paused (automatically after more than
     * three hand-overs, at the AI limit, or by "#stop"), quiet for 10 minutes after an admin reply
     * from the WhatsApp Business app, and its hand-overs and AI calls per order.
     * tenant_wa_settings: the merchant's own reply to a change request, and the AI limit per order.
     */
    public function up(): void
    {
        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement('SET SESSION lock_wait_timeout = 5');
            DB::statement('ALTER TABLE wa_intakes'
                . ' ADD COLUMN followup_paused_at TIMESTAMP NULL DEFAULT NULL AFTER reminded_at,'
                . ' ADD COLUMN followup_pause_reason VARCHAR(30) NULL DEFAULT NULL AFTER followup_paused_at,'
                . ' ADD COLUMN followup_quiet_until TIMESTAMP NULL DEFAULT NULL AFTER followup_pause_reason,'
                . ' ADD COLUMN followup_handovers SMALLINT UNSIGNED NOT NULL DEFAULT 0 AFTER followup_quiet_until,'
                . ' ADD COLUMN followup_ai_calls SMALLINT UNSIGNED NOT NULL DEFAULT 0 AFTER followup_handovers,'
                . ' ALGORITHM=INSTANT');
            DB::statement('ALTER TABLE tenant_wa_settings'
                . ' ADD COLUMN intake_change_reply TEXT NULL AFTER intake_cannot_answer,'
                . ' ADD COLUMN intake_followup_ai_cap SMALLINT UNSIGNED NOT NULL DEFAULT 10 AFTER intake_change_reply,'
                . ' ALGORITHM=INSTANT');
            return;
        }
        Schema::table('wa_intakes', function (Blueprint $table) {
            $table->timestamp('followup_paused_at')->nullable();
            $table->string('followup_pause_reason', 30)->nullable();
            $table->timestamp('followup_quiet_until')->nullable();
            $table->unsignedSmallInteger('followup_handovers')->default(0);
            $table->unsignedSmallInteger('followup_ai_calls')->default(0);
        });
        Schema::table('tenant_wa_settings', function (Blueprint $table) {
            $table->text('intake_change_reply')->nullable();
            $table->unsignedSmallInteger('intake_followup_ai_cap')->default(10);
        });
    }

    public function down(): void
    {
        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement('SET SESSION lock_wait_timeout = 5');
            DB::statement('ALTER TABLE tenant_wa_settings DROP COLUMN intake_change_reply, DROP COLUMN intake_followup_ai_cap, ALGORITHM=INSTANT');
            DB::statement('ALTER TABLE wa_intakes DROP COLUMN followup_paused_at, DROP COLUMN followup_pause_reason, DROP COLUMN followup_quiet_until,'
                . ' DROP COLUMN followup_handovers, DROP COLUMN followup_ai_calls, ALGORITHM=INSTANT');
            return;
        }
        Schema::table('tenant_wa_settings', function (Blueprint $table) {
            $table->dropColumn(['intake_change_reply', 'intake_followup_ai_cap']);
        });
        Schema::table('wa_intakes', function (Blueprint $table) {
            $table->dropColumn(['followup_paused_at', 'followup_pause_reason', 'followup_quiet_until', 'followup_handovers', 'followup_ai_calls']);
        });
    }
};
