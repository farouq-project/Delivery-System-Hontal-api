<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Order via chat: per-merchant switches, all off by default
        Schema::table('tenant_wa_settings', function (Blueprint $table) {
            $table->boolean('intake_enabled')->default(false)->after('quiet_end');
            $table->boolean('intake_keywords_enabled')->default(false)->after('intake_enabled');
            $table->json('intake_keywords')->nullable()->after('intake_keywords_enabled');
            $table->decimal('intake_ai_budget_usd', 8, 2)->default(2.00)->after('intake_keywords');
            $table->boolean('intake_cod_enabled')->default(true)->after('intake_ai_budget_usd');
            $table->boolean('intake_transfer_enabled')->default(false)->after('intake_cod_enabled');
            $table->text('intake_bank_details')->nullable()->after('intake_transfer_enabled');
            // Online payment through the merchant's own gateway account (sandbox only for now)
            $table->boolean('payment_gateway_enabled')->default(false)->after('intake_bank_details');
            $table->string('payment_gateway', 20)->nullable()->after('payment_gateway_enabled');
            $table->text('payment_gateway_server_key')->nullable()->after('payment_gateway'); // encrypted
            $table->string('payment_gateway_client_key')->nullable()->after('payment_gateway_server_key');
            $table->boolean('payment_gateway_sandbox')->default(true)->after('payment_gateway_client_key');
        });

        // One order being collected in a customer's chat
        Schema::create('wa_intakes', function (Blueprint $table) {
            $table->id();
            $table->string('ulid', 26)->unique();
            $table->foreignId('merchant_id')->constrained('merchants')->cascadeOnDelete();
            $table->foreignId('wa_account_id')->constrained('wa_accounts')->cascadeOnDelete();
            $table->foreignId('wa_conversation_id')->constrained('wa_conversations')->cascadeOnDelete();
            $table->foreignId('customer_id')->nullable()->constrained('customers')->nullOnDelete();
            $table->foreignId('order_id')->nullable()->constrained('delivery_orders')->nullOnDelete();
            $table->string('wa_id', 20);

            // collecting | awaiting_admin | awaiting_confirmation | awaiting_payment | payment_review
            // | completed | handed_over | cancelled | expired
            $table->string('status', 30)->default('collecting');
            $table->string('started_by', 20);                 // button | admin_command | keyword
            $table->foreignId('started_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('handover_reason', 40)->nullable();
            $table->string('admin_reason', 40)->nullable();  // what the bot waits for: price | area

            $table->string('customer_name')->nullable();
            $table->string('salutation', 10)->default('kak');
            $table->json('items')->nullable();
            $table->text('notes')->nullable();

            // Location: a candidate until the customer confirms it; never saved to the customer before
            $table->text('address')->nullable();
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            $table->string('location_source', 30)->nullable(); // sharelock | maps_link | geocoded | saved
            $table->timestamp('location_confirmed_at')->nullable();
            $table->decimal('distance_km', 8, 2)->nullable();
            $table->boolean('out_of_area')->default(false);
            $table->timestamp('area_approved_at')->nullable();

            $table->date('delivery_date')->nullable();
            $table->boolean('delivery_date_requested')->default(false);
            $table->string('payment_method', 20)->nullable(); // cod | transfer | gateway
            $table->decimal('total', 15, 2)->nullable();
            $table->string('payment_proof_path')->nullable();
            $table->unsignedBigInteger('payment_proof_message_id')->nullable();
            $table->string('payment_reference', 100)->nullable();
            $table->text('payment_url')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->foreignId('paid_by')->nullable()->constrained('users')->nullOnDelete();

            $table->string('pending_question', 30)->nullable();
            $table->json('retries')->nullable();
            $table->unsignedBigInteger('last_processed_message_id')->nullable();
            $table->timestamp('last_customer_message_at')->nullable();
            $table->timestamp('waiting_since')->nullable(); // when the bot last asked the customer something
            $table->timestamp('reminded_at')->nullable();

            $table->unsignedInteger('ai_calls')->default(0);
            $table->unsignedInteger('ai_input_tokens')->default(0);
            $table->unsignedInteger('ai_cached_tokens')->default(0);
            $table->unsignedInteger('ai_output_tokens')->default(0);
            $table->decimal('ai_cost_usd', 10, 6)->default(0);

            $table->timestamp('completed_at')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();

            $table->index(['merchant_id', 'status']);
            $table->index(['wa_conversation_id', 'status']);
        });

        // Every AI call, with its tokens and cost (the monthly cap is checked against these)
        Schema::create('ai_usage_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('merchant_id')->constrained('merchants')->cascadeOnDelete();
            $table->foreignId('wa_intake_id')->nullable()->constrained('wa_intakes')->nullOnDelete();
            $table->string('provider', 20);
            $table->string('model', 50);
            $table->string('purpose', 30);
            $table->unsignedInteger('input_tokens')->default(0);
            $table->unsignedInteger('cached_tokens')->default(0);
            $table->unsignedInteger('output_tokens')->default(0);
            $table->unsignedInteger('reasoning_tokens')->default(0);
            $table->decimal('cost_usd', 10, 6)->default(0);
            $table->unsignedInteger('duration_ms')->nullable();
            $table->boolean('success')->default(true);
            $table->string('error', 500)->nullable();
            $table->timestamps();

            $table->index(['merchant_id', 'created_at']);
        });

        Schema::table('wa_messages', function (Blueprint $table) {
            $table->foreignId('wa_intake_id')->nullable()->after('order_id')->constrained('wa_intakes')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('wa_messages', function (Blueprint $table) {
            $table->dropConstrainedForeignId('wa_intake_id');
        });
        Schema::dropIfExists('ai_usage_logs');
        Schema::dropIfExists('wa_intakes');
        Schema::table('tenant_wa_settings', function (Blueprint $table) {
            $table->dropColumn([
                'intake_enabled', 'intake_keywords_enabled', 'intake_keywords', 'intake_ai_budget_usd',
                'intake_cod_enabled', 'intake_transfer_enabled', 'intake_bank_details',
                'payment_gateway_enabled', 'payment_gateway', 'payment_gateway_server_key',
                'payment_gateway_client_key', 'payment_gateway_sandbox',
            ]);
        });
    }
};
