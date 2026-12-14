<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The owner switches some of the bot's standard texts on or off (with Hontal's approval):
 * chatbot_replies.enabled, null = the text's default. The order form used to have its own
 * switch (tenant_wa_settings.intake_order_form): a merchant who had it on keeps it on. The old
 * column stays, unused, so the previous release still works after a rollback.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('chatbot_replies', function (Blueprint $table) {
            $table->boolean('enabled')->nullable()->after('reply');
        });

        $now = now();
        foreach (DB::table('tenant_wa_settings')->where('intake_order_form', true)->pluck('merchant_id') as $merchantId) {
            $row = DB::table('chatbot_replies')->where('merchant_id', $merchantId)->where('kind', 'standard')->where('text_key', 'order_form')->first();
            if ($row) {
                DB::table('chatbot_replies')->where('id', $row->id)->update(['enabled' => true, 'updated_at' => $now]);
            } else {
                DB::table('chatbot_replies')->insert(['merchant_id' => $merchantId, 'kind' => 'standard', 'text_key' => 'order_form', 'is_live' => false,
                                                      'enabled' => true, 'created_at' => $now, 'updated_at' => $now]);
            }
        }
    }

    public function down(): void
    {
        // Rows that only held a switch go; the old order-form setting was never changed
        DB::table('chatbot_replies')->where('kind', 'standard')->where('is_live', false)->whereNull('pending_action')
            ->whereNull('last_decision')->whereNotNull('enabled')->delete();
        Schema::table('chatbot_replies', function (Blueprint $table) {
            $table->dropColumn('enabled');
        });
    }
};
