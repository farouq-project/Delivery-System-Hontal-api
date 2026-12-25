<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Pricing v2 (one scheme: setup per location + 5% of every delivery order). Columns are only added, each with a
     * default that keeps existing rows on the old rules:
     *   - merchant_agreements.commission_basis: new_customers (the old rule; existing agreements, TelurKu included) or
     *     all_delivery (every delivery order); setup_plan: how the setup fee is invoiced (null = not invoiced, as before);
     *   - billing_invoices.installment: which setup instalment an invoice is;
     *   - billing_invoice_lines.needs_check: a delivered order without a driver, to be checked (not treated as pickup);
     *   - delivery_orders.fulfilment: delivery (every existing order) or pickup;
     *   - order_fulfilment_changes: who chose or changed an order's fulfilment, and when.
     * delivery_orders is large and busy: on MySQL/MariaDB its column is added with ALGORITHM=INSTANT and a short lock wait,
     * so the ALTER fails fast instead of copying the table or blocking orders.
     */
    public function up(): void
    {
        Schema::table('merchant_agreements', function (Blueprint $table) {
            $table->string('commission_basis', 20)->default('new_customers');
            $table->string('setup_plan', 12)->nullable(); // single | instalments
        });
        Schema::table('billing_invoices', function (Blueprint $table) {
            $table->unsignedTinyInteger('installment')->nullable();
        });
        Schema::table('billing_invoice_lines', function (Blueprint $table) {
            $table->boolean('needs_check')->default(false);
        });

        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement('SET SESSION lock_wait_timeout = 5');
            DB::statement("ALTER TABLE delivery_orders ADD COLUMN fulfilment VARCHAR(10) NOT NULL DEFAULT 'delivery', ALGORITHM=INSTANT");
        } else {
            Schema::table('delivery_orders', function (Blueprint $table) {
                $table->string('fulfilment', 10)->default('delivery');
            });
        }

        Schema::create('order_fulfilment_changes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('merchant_id');
            $table->foreignId('order_id')->index();
            $table->string('from_value', 10)->nullable(); // null = the first choice (POS)
            $table->string('to_value', 10);
            $table->string('source', 10);                 // pos | admin
            $table->foreignId('user_id')->nullable();
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('order_fulfilment_changes');
        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement('SET SESSION lock_wait_timeout = 5');
            DB::statement('ALTER TABLE delivery_orders DROP COLUMN fulfilment, ALGORITHM=INSTANT');
        } else {
            Schema::table('delivery_orders', fn (Blueprint $table) => $table->dropColumn('fulfilment'));
        }
        Schema::table('billing_invoice_lines', fn (Blueprint $table) => $table->dropColumn('needs_check'));
        Schema::table('billing_invoices', fn (Blueprint $table) => $table->dropColumn('installment'));
        Schema::table('merchant_agreements', fn (Blueprint $table) => $table->dropColumn(['commission_basis', 'setup_plan']));
    }
};
