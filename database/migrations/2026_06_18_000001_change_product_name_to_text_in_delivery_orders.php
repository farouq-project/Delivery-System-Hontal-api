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
            DB::statement('ALTER TABLE delivery_orders MODIFY product_name TEXT NULL');
        } else {
            // SQLite keeps the original column (an enum is a CHECK constraint there): rebuild it
            // the way MySQL has it, so tests run on the same schema. Test databases only.
            Schema::table('delivery_orders', function (Blueprint $table) {
                $table->text('product_name')->nullable()->change();
            });
        }
    }

    public function down(): void
    {
        if (DB::connection()->getDriverName() !== 'sqlite') {
            DB::statement('ALTER TABLE delivery_orders MODIFY product_name VARCHAR(255) NOT NULL');
        }
    }
};
