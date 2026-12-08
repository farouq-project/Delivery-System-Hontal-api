<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * wa_conversations is small (one row per customer chat) but written on every incoming message.
     * One nullable column: when the admin last pressed "Mark handled"; the chat-order bot never
     * reads messages from before it. On MySQL/MariaDB it is added with ALGORITHM=INSTANT (no table
     * copy) and a short lock_wait_timeout, so the ALTER fails within seconds instead of queueing
     * behind a long transaction; if INSTANT is not possible, nothing changes.
     */
    public function up(): void
    {
        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement('SET SESSION lock_wait_timeout = 5');
            DB::statement('ALTER TABLE wa_conversations ADD COLUMN handled_at TIMESTAMP NULL DEFAULT NULL AFTER unanswered_alerted_at, ALGORITHM=INSTANT');
            return;
        }
        Schema::table('wa_conversations', function (Blueprint $table) {
            $table->timestamp('handled_at')->nullable();
        });
    }

    public function down(): void
    {
        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement('SET SESSION lock_wait_timeout = 5');
            DB::statement('ALTER TABLE wa_conversations DROP COLUMN handled_at, ALGORITHM=INSTANT');
            return;
        }
        Schema::table('wa_conversations', function (Blueprint $table) {
            $table->dropColumn('handled_at');
        });
    }
};
