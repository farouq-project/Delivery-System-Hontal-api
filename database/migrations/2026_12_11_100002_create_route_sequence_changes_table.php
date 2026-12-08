<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A new table only. Each change to a driver's stop order made by a person: a drag on the live
     * map ("manual": those stops then keep their place when the route is optimised again) or
     * "Optimise again" (with the distance before and after, and its undo).
     */
    public function up(): void
    {
        Schema::create('route_sequence_changes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('merchant_id')->index();
            $table->foreignId('route_id');
            $table->foreignId('route_assignment_id')->index();
            $table->foreignId('user_id')->nullable();
            $table->string('kind', 20); // manual | optimise
            $table->json('before_stop_ids');
            $table->json('after_stop_ids');
            $table->json('moved_stop_ids')->nullable();
            $table->unsignedInteger('before_m')->nullable();
            $table->unsignedInteger('after_m')->nullable();
            $table->unsignedInteger('before_min')->nullable();
            $table->unsignedInteger('after_min')->nullable();
            $table->string('distance_source', 10)->nullable(); // road | straight
            $table->timestamp('undone_at')->nullable();
            $table->foreignId('undone_by')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('route_sequence_changes');
    }
};
