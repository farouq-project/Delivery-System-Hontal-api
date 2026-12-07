<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Small tables only: tenant_wa_settings (one row per merchant using WhatsApp) and wa_intakes
     * (the bot's chat orders). Nullable columns or columns with a default.
     */
    public function up(): void
    {
        Schema::table('tenant_wa_settings', function (Blueprint $table) {
            // Bot texts the merchant can edit (null = the default text)
            $table->text('intake_greeting')->nullable()->after('intake_bank_details');
            $table->text('intake_bot_reply')->nullable()->after('intake_greeting');
            $table->text('intake_cannot_answer')->nullable()->after('intake_bot_reply');
            // Natural reply delay after the customer's message, in seconds
            $table->unsignedSmallInteger('intake_reply_delay_min')->default(90)->after('intake_cannot_answer');
            $table->unsignedSmallInteger('intake_reply_delay_max')->default(150)->after('intake_reply_delay_min');
            // Silence: reminder and expiry, in minutes
            $table->unsignedSmallInteger('intake_remind_minutes')->default(60)->after('intake_reply_delay_max');
            $table->unsignedSmallInteger('intake_expire_minutes')->default(360)->after('intake_remind_minutes');
        });

        Schema::table('wa_intakes', function (Blueprint $table) {
            // Block, house number, landmark: the customer's words, kept apart from the map address
            $table->text('address_detail')->nullable()->after('address');
            // The pending (delayed) bot reply: when it is due, and whether it answers an admin action
            $table->timestamp('reply_due_at')->nullable()->after('waiting_since');
            $table->boolean('reply_nudge')->default(false)->after('reply_due_at');
        });
    }

    public function down(): void
    {
        Schema::table('wa_intakes', function (Blueprint $table) {
            $table->dropColumn(['address_detail', 'reply_due_at', 'reply_nudge']);
        });
        Schema::table('tenant_wa_settings', function (Blueprint $table) {
            $table->dropColumn(['intake_greeting', 'intake_bot_reply', 'intake_cannot_answer', 'intake_reply_delay_min',
                                'intake_reply_delay_max', 'intake_remind_minutes', 'intake_expire_minutes']);
        });
    }
};
