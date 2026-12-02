<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Every WhatsApp message in or out. dedupe_key ("order:{id}:{event}") is unique so an
        // order never gets the same notification twice, even when two updates race.
        Schema::create('wa_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('merchant_id')->constrained('merchants')->cascadeOnDelete();
            $table->foreignId('wa_account_id')->nullable()->constrained('wa_accounts')->nullOnDelete();
            $table->foreignId('wa_conversation_id')->nullable()->constrained('wa_conversations')->nullOnDelete();
            $table->foreignId('order_id')->nullable()->constrained('delivery_orders')->nullOnDelete();
            $table->string('direction', 10);                      // outbound | inbound
            $table->string('event', 20)->nullable();              // assigned | arriving | delivered | failed | test
            $table->string('type', 20)->default('template');      // template | text | image | …
            $table->string('template_name')->nullable();
            $table->string('wa_id', 32)->nullable();              // the customer's number
            $table->text('body')->nullable();                     // rendered text, for the log
            $table->json('payload')->nullable();                  // request sent, or inbound message
            $table->string('wamid', 128)->nullable()->unique();   // Meta message id
            $table->string('status', 20);                         // queued | sent | delivered | read | failed | skipped | received
            $table->string('error_code', 20)->nullable();
            $table->text('error_message')->nullable();
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->string('dedupe_key', 100)->nullable()->unique();
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->timestamp('read_at')->nullable();
            $table->timestamp('failed_at')->nullable();
            $table->timestamps();

            $table->index(['merchant_id', 'order_id']);
            $table->index(['merchant_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('wa_messages');
    }
};
