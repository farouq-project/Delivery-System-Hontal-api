<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * WhatsApp Embedded Signup: accounts clients shared with Hontal's Meta app, until a Hontal admin
 * attaches one to a merchant (wa_onboardings). With a WhatsApp Business app number (coexistence)
 * the client's contacts and recent chats can be synchronised once: wa_contacts and
 * wa_history_messages, kept apart from wa_messages so the bot never reads them as new messages.
 * Nothing here changes an existing table, so the previous release still works after a rollback.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('wa_onboardings', function (Blueprint $table) {
            $table->id();
            $table->string('waba_id', 40)->unique();
            $table->string('owner_business_id', 40)->nullable();
            $table->string('waba_name')->nullable();
            $table->string('source', 20);                               // embedded_signup | webhook | api
            $table->string('status', 20)->default('detected');          // detected | attached | removed | ignored
            $table->string('last_event', 40)->nullable();               // PARTNER_ADDED, PARTNER_REMOVED, FINISH_WHATSAPP_BUSINESS_APP_ONBOARDING …
            $table->string('removed_reason', 60)->nullable();
            $table->string('phone_number_id', 40)->nullable();
            $table->string('display_phone_number', 40)->nullable();
            $table->string('verified_name')->nullable();
            $table->json('phone_numbers')->nullable();                  // every number of the WABA, as last fetched
            $table->boolean('is_on_biz_app')->nullable();
            $table->string('platform_type', 30)->nullable();
            $table->string('number_status', 30)->nullable();
            $table->text('business_token')->nullable();                 // encrypted; the client's business integration token
            $table->string('token_source', 20)->nullable();             // code | system_user
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('requested_for_merchant_id')->nullable()->constrained('merchants')->nullOnDelete();
            $table->foreignId('merchant_id')->nullable()->constrained('merchants')->nullOnDelete();
            $table->foreignId('wa_account_id')->nullable()->constrained('wa_accounts')->nullOnDelete();
            $table->foreignId('attached_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('onboarded_at')->nullable();
            $table->timestamp('attached_at')->nullable();
            $table->timestamp('contacts_sync_at')->nullable();
            $table->string('contacts_sync_request_id', 80)->nullable();
            $table->timestamp('history_sync_at')->nullable();
            $table->string('history_sync_request_id', 80)->nullable();
            $table->unsignedTinyInteger('history_progress')->nullable();
            $table->boolean('history_declined')->default(false);
            $table->json('template_results')->nullable();               // the last "Copy Hontal templates" run
            $table->text('last_error')->nullable();
            $table->json('payload')->nullable();                        // the last webhook or signup event, without tokens
            $table->timestamps();

            $table->index(['status', 'created_at']);
        });

        Schema::create('wa_contacts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('merchant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('wa_account_id')->constrained()->cascadeOnDelete();
            $table->string('wa_id', 40);
            $table->string('full_name')->nullable();
            $table->string('first_name')->nullable();
            $table->timestamp('removed_at')->nullable();
            $table->timestamps();

            $table->unique(['wa_account_id', 'wa_id']);
        });

        Schema::create('wa_history_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('merchant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('wa_account_id')->constrained()->cascadeOnDelete();
            $table->string('wa_id', 40);                                // the customer's number (the chat)
            $table->string('wamid', 191)->unique();
            $table->string('direction', 10);                            // inbound | outbound
            $table->string('type', 30);
            $table->text('body')->nullable();
            $table->string('status', 20)->nullable();                   // as WhatsApp reported it: read, delivered, played …
            $table->timestamp('sent_at')->nullable();
            $table->unsignedTinyInteger('phase')->nullable();           // 0: day 0–1, 1: day 1–90, 2: day 90–180
            $table->timestamps();

            $table->index(['wa_account_id', 'wa_id', 'sent_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('wa_history_messages');
        Schema::dropIfExists('wa_contacts');
        Schema::dropIfExists('wa_onboardings');
    }
};
