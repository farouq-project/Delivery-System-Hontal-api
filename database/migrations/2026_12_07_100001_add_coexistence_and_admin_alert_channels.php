<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // What "Save and check" learns about the number from Meta
        Schema::table('wa_accounts', function (Blueprint $table) {
            $table->boolean('is_on_biz_app')->nullable()->after('status');         // coexistence: also used in the WhatsApp Business app
            $table->string('platform_type', 40)->nullable()->after('is_on_biz_app'); // e.g. CLOUD_API
            $table->string('number_status', 40)->nullable()->after('platform_type'); // e.g. CONNECTED
            $table->boolean('webhook_subscribed')->nullable()->after('number_status'); // an app is subscribed to the WABA's webhooks
            $table->json('subscribed_apps')->nullable()->after('webhook_subscribed');
            $table->string('subscription_error', 500)->nullable()->after('subscribed_apps');
            $table->timestamp('checked_at')->nullable()->after('subscription_error');
        });

        // Where admin alerts go (several at once). WhatsApp keeps using admin_wa_number.
        Schema::table('tenant_wa_settings', function (Blueprint $table) {
            $table->boolean('alert_in_app')->default(true)->after('admin_wa_number');
            $table->boolean('alert_push')->default(true)->after('alert_in_app');
            $table->boolean('alert_email')->default(false)->after('alert_push');
            $table->json('alert_emails')->nullable()->after('alert_email');
        });

        // One row per admin device that turned on push notifications
        Schema::create('push_subscriptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('merchant_id')->constrained('merchants')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->text('endpoint');
            $table->char('endpoint_hash', 64)->unique();  // sha256 of the endpoint
            $table->string('p256dh', 200);
            $table->string('auth', 100);
            $table->string('user_agent', 255)->nullable();
            $table->timestamp('last_success_at')->nullable();
            $table->string('last_error', 500)->nullable();
            $table->timestamps();
        });

        // Every admin alert, one row per channel and recipient; in-app rows are the bell's inbox
        Schema::create('admin_alerts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('merchant_id')->constrained('merchants')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete(); // in_app / push recipient
            $table->string('kind', 30);      // question | failed_delivery | test
            $table->string('channel', 20);   // in_app | push | email | whatsapp
            $table->string('recipient', 255)->nullable(); // device, email address or number (for the log)
            $table->string('title');
            $table->text('body');
            $table->string('url', 500)->nullable();
            $table->unsignedBigInteger('order_id')->nullable();
            $table->unsignedBigInteger('source_message_id')->nullable(); // the customer's question (wa_messages)
            $table->unsignedBigInteger('wa_message_id')->nullable();     // the WhatsApp alert itself
            $table->unsignedBigInteger('push_subscription_id')->nullable();
            $table->string('status', 20)->default('queued'); // queued | sent | failed | skipped
            $table->string('error', 500)->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('read_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'channel', 'read_at']);
            $table->index(['merchant_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('admin_alerts');
        Schema::dropIfExists('push_subscriptions');
        Schema::table('tenant_wa_settings', function (Blueprint $table) {
            $table->dropColumn(['alert_in_app', 'alert_push', 'alert_email', 'alert_emails']);
        });
        Schema::table('wa_accounts', function (Blueprint $table) {
            $table->dropColumn(['is_on_biz_app', 'platform_type', 'number_status', 'webhook_subscribed', 'subscribed_apps', 'subscription_error', 'checked_at']);
        });
    }
};
