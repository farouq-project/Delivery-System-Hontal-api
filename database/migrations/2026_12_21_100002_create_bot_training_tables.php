<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Turning a merchant's own chats into its own bot (only with its consent, only anonymized text):
 * labelled exchanges and analysis reports, a knowledge base with versions and approvals, a style
 * guide, example conversations, offline evaluation with ratings, and shadow-mode drafts that are
 * never sent. Every row belongs to one merchant; nothing is shared between merchants.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bot_labels', function (Blueprint $table) {
            $table->id();
            $table->foreignId('merchant_id')->constrained()->cascadeOnDelete();
            $table->string('exchange_key', 80);                 // live:123 | history:45 | imported:67 (the customer's message)
            $table->string('source', 10);
            $table->text('customer_text');                      // anonymized
            $table->text('reply_text')->nullable();             // the business's next reply, anonymized
            $table->string('reply_role', 12)->nullable();       // admin_app | bot | template | hontal
            $table->unsignedInteger('reply_seconds')->nullable();
            $table->boolean('led_to_order')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->string('intent', 30)->nullable();
            $table->decimal('confidence', 4, 3)->nullable();
            $table->string('labeled_by', 10)->nullable();       // ai | admin
            $table->foreignId('labeled_by_user')->nullable()->constrained('users')->nullOnDelete();
            $table->boolean('held_out')->default(false);        // kept for evaluation, never used for drafts
            $table->timestamps();

            $table->unique(['merchant_id', 'exchange_key']);
            $table->index(['merchant_id', 'intent']);
        });

        Schema::create('bot_analysis_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('merchant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('status', 10);                       // done | failed
            $table->unsignedInteger('exchanges')->default(0);
            $table->unsignedInteger('classified')->default(0);
            $table->decimal('cost_usd', 10, 5)->default(0);
            $table->json('report')->nullable();
            $table->text('error')->nullable();
            $table->timestamps();
        });

        Schema::create('bot_kb_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('merchant_id')->constrained()->cascadeOnDelete();
            $table->string('entry_key', 36);                    // the same entry across versions
            $table->unsignedInteger('version')->default(1);
            $table->string('intent', 30)->nullable();
            $table->json('questions');                          // question variants (example phrases)
            $table->text('answer');
            $table->string('status', 10)->default('draft');     // draft | active | archived | rejected
            $table->string('source', 10)->default('manual');    // manual | ai_draft
            $table->boolean('price_warning')->default(false);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->timestamps();

            $table->index(['merchant_id', 'status']);
            $table->index(['merchant_id', 'entry_key']);
        });

        Schema::create('bot_style_guides', function (Blueprint $table) {
            $table->id();
            $table->foreignId('merchant_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('version')->default(1);
            $table->json('content');                            // tone, greetings, closings, emojis, address terms, length, handover rules
            $table->string('status', 10)->default('draft');
            $table->string('source', 10)->default('manual');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->timestamps();
        });

        Schema::create('bot_examples', function (Blueprint $table) {
            $table->id();
            $table->foreignId('merchant_id')->constrained()->cascadeOnDelete();
            $table->string('title')->nullable();
            $table->string('intent', 30)->nullable();
            $table->json('turns');                              // [{role: customer|business, text}] anonymized
            $table->string('status', 10)->default('draft');
            $table->string('source', 10)->default('manual');
            $table->string('label_key', 80)->nullable();        // the exchange it came from
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->timestamps();
        });

        Schema::create('bot_eval_sets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('merchant_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('bot_eval_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('eval_set_id')->constrained('bot_eval_sets')->cascadeOnDelete();
            $table->foreignId('merchant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('label_id')->nullable()->constrained('bot_labels')->nullOnDelete();
            $table->text('customer_text');
            $table->text('reference_reply')->nullable();
            $table->string('intent', 30)->nullable();
            $table->timestamps();
        });

        Schema::create('bot_eval_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('eval_set_id')->constrained('bot_eval_sets')->cascadeOnDelete();
            $table->foreignId('merchant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->boolean('include_drafts')->default(false);
            $table->json('kb_snapshot')->nullable();
            $table->string('status', 10);
            $table->decimal('cost_usd', 10, 5)->default(0);
            $table->timestamps();
        });

        Schema::create('bot_eval_results', function (Blueprint $table) {
            $table->id();
            $table->foreignId('eval_run_id')->constrained('bot_eval_runs')->cascadeOnDelete();
            $table->foreignId('eval_item_id')->constrained('bot_eval_items')->cascadeOnDelete();
            $table->text('bot_reply')->nullable();
            $table->boolean('handover')->default(false);
            $table->string('rating', 16)->nullable();            // good | needs_fix | should_handover
            $table->foreignId('rated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('rated_at')->nullable();
            $table->text('error')->nullable();
            $table->timestamps();
        });

        Schema::create('bot_shadow_drafts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('merchant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('wa_message_id')->unique();  // the customer's message
            $table->unsignedBigInteger('wa_conversation_id')->nullable();
            $table->text('customer_text');
            $table->text('draft')->nullable();
            $table->boolean('handover')->default(false);
            $table->unsignedBigInteger('admin_message_id')->nullable();
            $table->text('admin_text')->nullable();
            $table->decimal('similarity', 4, 3)->nullable();
            $table->string('rating', 16)->nullable();            // as_good | worse | better
            $table->decimal('cost_usd', 10, 5)->default(0);
            $table->text('error')->nullable();
            $table->timestamps();

            $table->index(['merchant_id', 'wa_conversation_id']);
        });
    }

    public function down(): void
    {
        foreach (['bot_shadow_drafts', 'bot_eval_results', 'bot_eval_runs', 'bot_eval_items', 'bot_eval_sets', 'bot_examples',
                  'bot_style_guides', 'bot_kb_entries', 'bot_analysis_runs', 'bot_labels'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
