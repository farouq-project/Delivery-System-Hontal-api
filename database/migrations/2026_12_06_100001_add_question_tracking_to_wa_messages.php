<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Each customer question the auto-reply could not answer stays listed with its own text and
        // time until it is answered: by a later auto-reply, the admin ("mark handled"), or a reply
        // sent from the WhatsApp Business app (coexistence).
        Schema::table('wa_messages', function (Blueprint $table) {
            $table->string('attention_reason', 40)->nullable()->after('dedupe_key'); // no_active_order | several_active_orders | tracking_off
            $table->timestamp('resolved_at')->nullable()->after('attention_reason');
            $table->string('resolved_by', 20)->nullable()->after('resolved_at');     // auto_reply | admin | app_reply
            $table->unsignedBigInteger('alert_message_id')->nullable()->after('resolved_by'); // the admin alert sent for it
            // Not led by wa_conversation_id: MySQL/MariaDB would let that index replace the foreign key's
            // own index and then refuse to drop it on rollback
            $table->index(['attention_reason', 'resolved_at'], 'wa_messages_open_questions');
        });

        // Chats flagged before this change: the question that raised the flag arrived in the same second
        foreach (DB::table('wa_conversations')->where('needs_attention', true)->whereNotNull('attention_at')->get() as $chat) {
            DB::table('wa_messages')
                ->where('wa_conversation_id', $chat->id)
                ->where('direction', 'inbound')
                ->whereBetween('created_at', [
                    date('Y-m-d H:i:s', strtotime($chat->attention_at) - 2),
                    date('Y-m-d H:i:s', strtotime($chat->attention_at) + 2),
                ])
                ->update(['attention_reason' => $chat->attention_reason ?? 'no_active_order']);
        }
    }

    public function down(): void
    {
        Schema::table('wa_messages', function (Blueprint $table) {
            $table->dropIndex('wa_messages_open_questions');
            $table->dropColumn(['attention_reason', 'resolved_at', 'resolved_by', 'alert_message_id']);
        });
    }
};
