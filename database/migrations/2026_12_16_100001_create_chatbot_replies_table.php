<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The chat-order bot's texts a merchant owner customises: the bot's standard replies (one row per
 * text key) and custom questions (example phrases and the reply). What the bot uses is the live
 * version; an owner's change waits in the pending_* columns until Hontal approves it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('chatbot_replies', function (Blueprint $table) {
            $table->id();
            $table->foreignId('merchant_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 10);                     // standard | question
            $table->string('text_key', 40)->nullable();     // standard: which reply (ChatbotTexts::KEYS)

            // Live: what the bot uses (null until a first version is approved)
            $table->boolean('is_live')->default(false);
            $table->string('title', 80)->nullable();        // question: the owner's name for it
            $table->json('phrases')->nullable();            // question: how customers ask it
            $table->text('reply')->nullable();

            // Waiting for Hontal: save (new or changed), reset (back to the default text) or delete
            $table->string('pending_action', 10)->nullable();
            $table->string('pending_title', 80)->nullable();
            $table->json('pending_phrases')->nullable();
            $table->text('pending_reply')->nullable();
            $table->foreignId('submitted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('submitted_at')->nullable();

            // Hontal's last decision
            $table->string('last_decision', 10)->nullable(); // approved | rejected
            $table->string('review_note', 500)->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();

            $table->timestamps();

            $table->unique(['merchant_id', 'kind', 'text_key']);
            $table->index(['pending_action', 'submitted_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('chatbot_replies');
    }
};
