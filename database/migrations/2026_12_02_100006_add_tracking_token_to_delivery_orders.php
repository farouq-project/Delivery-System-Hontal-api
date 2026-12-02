<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // Random token for public tracking links (/track/{token}). Nullable: older orders get one
    // the first time a link is needed. Existing ULID links keep working (config tracking.allow_ulid_links).
    public function up(): void
    {
        Schema::table('delivery_orders', function (Blueprint $table) {
            $table->string('tracking_token', 40)->nullable()->unique()->after('ulid');
        });
    }

    public function down(): void
    {
        Schema::table('delivery_orders', function (Blueprint $table) {
            $table->dropUnique(['tracking_token']);
            $table->dropColumn('tracking_token');
        });
    }
};
