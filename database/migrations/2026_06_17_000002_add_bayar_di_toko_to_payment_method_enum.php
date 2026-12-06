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
            DB::statement("ALTER TABLE delivery_orders MODIFY COLUMN payment_method ENUM('cash','transfer','qris','bayar_di_toko') NULL");
        } else {
            // SQLite keeps the original column (an enum is a CHECK constraint there): rebuild it
            // the way MySQL has it, so tests run on the same schema. Test databases only.
            Schema::table('delivery_orders', function (Blueprint $table) {
                $table->string('payment_method', 20)->nullable()->change();
            });
        }
    }

    public function down(): void
    {
        DB::statement("UPDATE delivery_orders SET payment_method = NULL WHERE payment_method = 'bayar_di_toko'");

        if (DB::connection()->getDriverName() !== 'sqlite') {
            DB::statement("ALTER TABLE delivery_orders MODIFY COLUMN payment_method ENUM('cash','transfer','qris') NULL");
        }
    }
};
