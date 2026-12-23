<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Click-to-WhatsApp ads: the first message a customer sends from a Facebook or Instagram ad carries
 * the ad (id, headline, link). Kept per message so BI Marketing counts chats, new customers, orders
 * and revenue per ad without the merchant typing them in.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('wa_ad_referrals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('merchant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('wa_account_id')->nullable()->constrained('wa_accounts')->nullOnDelete();
            $table->foreignId('wa_conversation_id')->nullable()->constrained('wa_conversations')->nullOnDelete();
            $table->foreignId('wa_message_id')->nullable()->unique()->constrained('wa_messages')->nullOnDelete();
            $table->string('wa_id', 40);                       // the customer's number (or user key)
            $table->string('source_type', 20)->nullable();     // ad | post
            $table->string('source_id', 100)->nullable();      // the ad's id
            $table->string('source_url', 500)->nullable();
            $table->string('headline')->nullable();
            $table->text('body')->nullable();
            $table->string('media_type', 20)->nullable();
            $table->string('ctwa_clid')->nullable();
            $table->timestamp('received_at');
            $table->timestamps();
            $table->index(['merchant_id', 'received_at']);
            $table->index(['merchant_id', 'source_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('wa_ad_referrals');
    }
};
