<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A simple public business page per merchant (app.hontal.id/toko/{slug}), for businesses without a
 * website — e.g. the "website" Meta asks for when a WhatsApp number is connected. Off until the
 * owner publishes it; the owner chooses which details show. A new table: nothing existing changes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('merchant_public_pages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('merchant_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('slug', 60)->unique();
            $table->boolean('enabled')->default(false);
            $table->string('description', 500)->nullable();
            $table->boolean('show_address')->default(true);
            $table->boolean('show_phone')->default(true);
            $table->boolean('show_email')->default(true);
            $table->boolean('show_hours')->default(true);
            $table->boolean('show_products')->default(true);
            $table->timestamp('published_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('merchant_public_pages');
    }
};
