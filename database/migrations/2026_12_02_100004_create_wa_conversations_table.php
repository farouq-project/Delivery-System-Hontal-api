<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One thread per customer WhatsApp number per merchant number.
        // last_inbound_at marks the 24-hour window in which free-form text may be sent.
        Schema::create('wa_conversations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('merchant_id')->constrained('merchants')->cascadeOnDelete();
            $table->foreignId('wa_account_id')->constrained('wa_accounts')->cascadeOnDelete();
            $table->string('wa_id', 32);                          // customer number, digits with country code
            $table->foreignId('customer_id')->nullable()->constrained('customers')->nullOnDelete();
            $table->string('profile_name')->nullable();
            $table->timestamp('last_inbound_at')->nullable();
            $table->timestamp('last_outbound_at')->nullable();
            $table->timestamp('last_message_at')->nullable();
            $table->unsignedInteger('unread_count')->default(0);
            $table->boolean('needs_attention')->default(false);   // a question the auto-reply could not answer
            $table->string('attention_reason')->nullable();
            $table->timestamp('attention_at')->nullable();
            $table->timestamps();

            $table->unique(['wa_account_id', 'wa_id']);
            $table->index(['merchant_id', 'last_message_at']);
            $table->index(['merchant_id', 'needs_attention']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('wa_conversations');
    }
};
