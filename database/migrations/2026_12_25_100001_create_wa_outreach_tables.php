<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Follow-up and promo messages sent by the shop's admins from their own WhatsApp (click-to-chat
 * with a ready text): the merchant's switch and texts, promos, every message opened from Hontal
 * (confirmed when the WhatsApp Business app's copy comes back), and each customer's answer to
 * "boleh kirim info promo?". Off for every merchant until the owner switches it on.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('wa_outreach_settings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('merchant_id')->unique()->constrained()->cascadeOnDelete();
            $table->boolean('enabled')->default(false);
            $table->text('follow_up_text')->nullable();   // null: Hontal's text
            $table->text('opt_in_text')->nullable();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('wa_outreach_promos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('merchant_id')->constrained()->cascadeOnDelete();
            $table->string('name', 120);
            $table->text('body');
            $table->boolean('active')->default(true);
            $table->date('starts_on')->nullable();
            $table->date('ends_on')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('wa_outreach_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('merchant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('customer_id')->nullable()->constrained()->nullOnDelete();
            $table->string('wa_id', 40);
            $table->string('kind', 20);                   // follow_up | promo | opt_in
            $table->foreignId('promo_id')->nullable()->constrained('wa_outreach_promos')->nullOnDelete();
            $table->text('body');
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();   // who pressed the button
            $table->timestamp('opened_at');
            $table->timestamp('confirmed_at')->nullable(); // the app's copy came back: really sent
            $table->foreignId('wa_message_id')->nullable()->constrained('wa_messages')->nullOnDelete();
            $table->timestamps();
            $table->index(['merchant_id', 'wa_id', 'kind', 'opened_at']);
        });

        Schema::create('wa_marketing_consents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('merchant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('customer_id')->nullable()->constrained()->nullOnDelete();
            $table->string('wa_id', 40);
            $table->string('status', 5);                  // yes | no
            $table->string('source', 20);                 // reply | keyword | admin
            $table->timestamp('decided_at');
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('note')->nullable();
            $table->timestamps();
            $table->unique(['merchant_id', 'wa_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('wa_marketing_consents');
        Schema::dropIfExists('wa_outreach_messages');
        Schema::dropIfExists('wa_outreach_promos');
        Schema::dropIfExists('wa_outreach_settings');
    }
};
