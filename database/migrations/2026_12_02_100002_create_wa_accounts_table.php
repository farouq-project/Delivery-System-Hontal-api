<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A merchant's WhatsApp Business number on the Cloud API.
        // connection_type 'manual' = merchant pasted phone number ID + token from their own Meta app;
        // 'embedded_signup' = connected later through a single Hontal Meta app (platform app secret).
        Schema::create('wa_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('merchant_id')->constrained('merchants')->cascadeOnDelete();
            $table->string('connection_type', 20)->default('manual');
            $table->string('phone_number_id', 64)->unique();       // maps webhooks to the merchant
            $table->string('waba_id', 64)->nullable();
            $table->string('display_phone_number', 32)->nullable();
            $table->string('verified_name')->nullable();
            $table->text('access_token')->nullable();             // encrypted
            $table->timestamp('token_expires_at')->nullable();
            $table->text('app_secret')->nullable();               // encrypted; null = use the platform app secret
            $table->string('webhook_verify_token', 64)->unique();
            $table->string('status', 20)->default('pending');     // pending | active | error | disconnected
            $table->text('last_error')->nullable();
            $table->timestamp('connected_at')->nullable();
            $table->timestamp('last_webhook_at')->nullable();
            $table->timestamps();

            $table->index(['merchant_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('wa_accounts');
    }
};
