<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Alert the admins when a customer's message waits too long for a reply
        Schema::table('tenant_wa_settings', function (Blueprint $table) {
            $table->boolean('unanswered_alert_enabled')->default(true)->after('alert_emails');
            $table->unsignedSmallInteger('unanswered_minutes')->default(10)->after('unanswered_alert_enabled');
            $table->boolean('quiet_hours_enabled')->default(false)->after('unanswered_minutes');
            $table->time('quiet_start')->nullable()->after('quiet_hours_enabled'); // merchant's local time
            $table->time('quiet_end')->nullable()->after('quiet_start');
        });

        // The current unanswered stretch of a chat: since the first customer message that needs a reply
        Schema::table('wa_conversations', function (Blueprint $table) {
            $table->timestamp('unanswered_since')->nullable()->after('attention_at');
            $table->timestamp('unanswered_alerted_at')->nullable()->after('unanswered_since');
        });
    }

    public function down(): void
    {
        Schema::table('wa_conversations', function (Blueprint $table) {
            $table->dropColumn(['unanswered_since', 'unanswered_alerted_at']);
        });
        Schema::table('tenant_wa_settings', function (Blueprint $table) {
            $table->dropColumn(['unanswered_alert_enabled', 'unanswered_minutes', 'quiet_hours_enabled', 'quiet_start', 'quiet_end']);
        });
    }
};
