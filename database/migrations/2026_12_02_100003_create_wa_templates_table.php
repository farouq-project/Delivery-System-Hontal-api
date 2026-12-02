<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Message templates approved in the merchant's WhatsApp Business account.
        // `event` says which notification uses it; `parameters` lists the variable for each
        // {{n}} in the body, in order; `button_url_parameter` fills a dynamic URL button.
        Schema::create('wa_templates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('merchant_id')->constrained('merchants')->cascadeOnDelete();
            $table->foreignId('wa_account_id')->nullable()->constrained('wa_accounts')->nullOnDelete();
            $table->string('name');
            $table->string('language', 15)->default('id');
            $table->string('category', 20)->nullable();           // UTILITY | MARKETING | AUTHENTICATION
            $table->string('event', 20)->nullable();              // assigned | arriving | delivered | failed
            $table->text('body_text')->nullable();
            $table->json('parameters')->nullable();
            $table->string('button_url_parameter', 40)->nullable();
            $table->string('meta_template_id', 64)->nullable();
            $table->string('meta_status', 20)->nullable();        // APPROVED | PENDING | REJECTED …
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['merchant_id', 'name', 'language']);
            $table->index(['merchant_id', 'event']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('wa_templates');
    }
};
