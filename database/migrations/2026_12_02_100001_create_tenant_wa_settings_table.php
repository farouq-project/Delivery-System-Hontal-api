<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Per-merchant WhatsApp switches. Everything is off until the merchant turns it on.
        Schema::create('tenant_wa_settings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('merchant_id')->unique()->constrained('merchants')->cascadeOnDelete();
            $table->boolean('enabled')->default(false);            // master switch
            $table->boolean('notify_assigned')->default(false);    // driver assigned, with the estimated arrival
            $table->boolean('notify_arriving')->default(false);    // driver within eta_minutes
            $table->boolean('notify_delivered')->default(false);   // proof of delivery
            $table->boolean('notify_failed')->default(false);      // delivery problem
            $table->unsignedSmallInteger('eta_minutes')->default(5);
            $table->unsignedSmallInteger('avg_speed_kmh')->default(20);
            $table->unsignedSmallInteger('stop_minutes')->default(3);           // handover time at each earlier stop
            $table->unsignedSmallInteger('eta_fallback_minutes')->default(60);  // when there is no reliable estimate
            $table->json('failure_messages')->nullable();          // per-reason customer text overrides
            $table->string('admin_wa_number', 32)->nullable();     // told about every failed delivery
            $table->boolean('auto_reply_enabled')->default(false); // answer "where is my order?" with the tracking link
            $table->json('auto_reply_keywords')->nullable();       // null = the default keywords
            $table->text('auto_reply_text')->nullable();           // null = the default reply; contains {link}
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tenant_wa_settings');
    }
};
