<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A new table only (no foreign keys, so the busy customers table is never locked). One row per
     * customer the merchant's team followed up on a day, from the CRM's "Follow up today" list.
     */
    public function up(): void
    {
        Schema::create('crm_follow_ups', function (Blueprint $table) {
            $table->id();
            $table->foreignId('merchant_id')->index();
            $table->foreignId('customer_id');
            $table->date('follow_up_date');          // the merchant's local date it was ticked
            $table->string('habit_status', 20)->nullable(); // due | overdue at that moment
            $table->timestamp('done_at');
            $table->foreignId('done_by')->nullable();
            $table->timestamps();
            $table->unique(['merchant_id', 'customer_id', 'follow_up_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('crm_follow_ups');
    }
};
