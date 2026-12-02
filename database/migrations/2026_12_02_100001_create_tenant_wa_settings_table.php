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
            $table->boolean('notify_assigned')->default(false);    // driver assigned + tracking link
            $table->boolean('notify_arriving')->default(false);    // driver within eta_minutes
            $table->boolean('notify_delivered')->default(false);   // proof of delivery
            $table->boolean('notify_failed')->default(false);      // delivery problem
            $table->unsignedSmallInteger('eta_minutes')->default(5);
            $table->unsignedSmallInteger('avg_speed_kmh')->default(20);
            $table->json('failure_messages')->nullable();          // per-reason customer text overrides
            $table->string('admin_wa_number', 32)->nullable();     // told about every failed delivery
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tenant_wa_settings');
    }
};
