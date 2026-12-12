<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Hontal Delivery commercial agreements and monthly billing. New tables only: no existing table (orders, customers,
     * merchants) is altered, and nothing is created for existing merchants, so billing stays off until Hontal sets up
     * and activates an agreement for a merchant.
     */
    public function up(): void
    {
        // One row per agreement; a merchant keeps every past agreement (never overwritten)
        Schema::create('merchant_agreements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('merchant_id')->index();
            $table->string('model', 20);                         // revenue_share | subscription
            $table->decimal('commission_rate', 5, 2)->nullable(); // % of eligible orders (revenue_share)
            $table->unsignedBigInteger('monthly_fee')->nullable();       // IDR (subscription)
            $table->unsignedBigInteger('implementation_fee')->default(3000000);
            $table->date('starts_on');
            $table->date('ends_on')->nullable();
            $table->string('status', 20)->default('draft');      // draft | active | ended | terminated
            $table->string('customer_scope', 20)->default('all'); // all | new_only (a later revenue-share agreement)
            $table->date('implementation_deposit_paid_on')->nullable(); // first 50%
            $table->date('implementation_final_paid_on')->nullable();   // second 50%
            $table->string('reference', 120)->nullable();
            $table->text('notes')->nullable();
            $table->timestamp('activated_at')->nullable();
            $table->foreignId('activated_by')->nullable();
            $table->timestamp('ended_at')->nullable();
            $table->foreignId('ended_by')->nullable();
            $table->foreignId('created_by')->nullable();
            $table->timestamps();
            $table->index(['merchant_id', 'status']);
        });

        // The merchant's customers that already existed when a later revenue-share agreement started (excluded from it)
        Schema::create('merchant_agreement_customers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('agreement_id');
            $table->foreignId('customer_id');
            $table->string('reason', 20)->default('existing');   // existing | merged
            $table->timestamp('created_at')->nullable();
            $table->unique(['agreement_id', 'customer_id']);
        });

        // Who changed what on an agreement, and when
        Schema::create('merchant_agreement_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('agreement_id')->index();
            $table->foreignId('merchant_id');
            $table->string('action', 40);
            $table->json('changes')->nullable();
            $table->foreignId('user_id')->nullable();
            $table->timestamp('created_at')->nullable();
        });

        Schema::create('billing_invoices', function (Blueprint $table) {
            $table->id();
            $table->string('number', 40)->unique();
            $table->foreignId('merchant_id')->index();
            $table->foreignId('agreement_id');
            $table->string('type', 20);                          // commission | subscription
            $table->char('period', 7);                           // YYYY-MM
            $table->date('period_start');                        // the month, clipped to the agreement
            $table->date('period_end');
            $table->string('status', 20)->default('issued');     // issued | paid | void
            $table->unsignedTinyInteger('active_slot')->nullable(); // 1 unless void: one live invoice per slot
            $table->string('merchant_name');
            $table->decimal('commission_rate', 5, 2)->nullable();
            $table->unsignedInteger('eligible_orders')->default(0);
            $table->decimal('eligible_amount', 15, 2)->default(0);
            $table->unsignedInteger('cancelled_orders')->default(0);
            $table->unsignedInteger('excluded_orders')->default(0);
            $table->unsignedBigInteger('amount_due');             // IDR
            $table->text('payment_instructions')->nullable();
            $table->timestamp('issued_at')->nullable(); // always set when issued
            $table->foreignId('issued_by')->nullable();
            $table->string('client_reference', 191)->nullable(); // what the client reported paying with
            $table->timestamp('client_reported_at')->nullable();
            $table->date('paid_on')->nullable();
            $table->string('paid_reference', 191)->nullable();
            $table->timestamp('verified_at')->nullable();
            $table->foreignId('verified_by')->nullable();
            $table->timestamp('voided_at')->nullable();
            $table->foreignId('voided_by')->nullable();
            $table->string('void_reason', 500)->nullable();
            $table->foreignId('replaces_invoice_id')->nullable();
            $table->timestamps();
            $table->unique(['agreement_id', 'type', 'period', 'active_slot'], 'billing_invoices_one_live_per_period');
        });

        // Every order of the period as it stood when the invoice was issued: included, or excluded and why
        Schema::create('billing_invoice_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('invoice_id')->index();
            $table->foreignId('order_id');
            $table->string('order_number', 60)->nullable();
            $table->date('delivery_date');
            $table->foreignId('customer_id')->nullable();
            $table->string('order_status', 20);
            $table->decimal('amount', 15, 2)->default(0);
            $table->boolean('included');
            $table->string('reason', 30)->nullable();
        });

        Schema::create('billing_invoice_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('invoice_id')->index();
            $table->string('action', 40);                        // issued | client_reported | paid | voided
            $table->json('data')->nullable();
            $table->foreignId('user_id')->nullable();
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('billing_invoice_events');
        Schema::dropIfExists('billing_invoice_lines');
        Schema::dropIfExists('billing_invoices');
        Schema::dropIfExists('merchant_agreement_events');
        Schema::dropIfExists('merchant_agreement_customers');
        Schema::dropIfExists('merchant_agreements');
    }
};
