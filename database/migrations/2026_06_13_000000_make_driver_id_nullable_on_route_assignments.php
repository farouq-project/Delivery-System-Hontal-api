<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::connection()->getDriverName() !== 'sqlite') {
            DB::statement('ALTER TABLE route_assignments MODIFY driver_id BIGINT UNSIGNED NULL');
        } else {
            // SQLite keeps the original column (an enum is a CHECK constraint there): rebuild it
            // the way MySQL has it, so tests run on the same schema. Test databases only.
            Schema::table('route_assignments', function (Blueprint $table) {
                $table->unsignedBigInteger('driver_id')->nullable()->change();
            });
        }
    }

    public function down(): void
    {
        if (DB::connection()->getDriverName() !== 'sqlite') {
            DB::statement('ALTER TABLE route_assignments MODIFY driver_id BIGINT UNSIGNED NOT NULL');
        }
    }
};
