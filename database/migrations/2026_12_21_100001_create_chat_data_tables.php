<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Chat data for tuning each merchant's bot:
 * - wa_history_messages: the original message (location, contacts, file names …) and the media copy.
 * - wa_messages / wa_conversations: the business-scoped user ID (customers without a phone
 *   number in the webhook) and the media file kept on our disk. Added without locking the busy
 *   tables (ALGORITHM=INSTANT on MariaDB/MySQL); every new column is nullable.
 * - wa_data_settings: per merchant consent to use its chats for its own bot (default OFF),
 *   retention (12 months), media limit, shadow mode and knowledge-base switches (OFF).
 * - wa_import_batches / wa_imported_messages: WhatsApp "Export chat" files, kept apart from live chats.
 * - wa_data_audits: who exported, imported or deleted which merchant's chats, and how.
 */
return new class extends Migration
{
    private function addColumns(string $table, array $columns): void
    {
        // Safe to run again after a partial failure: columns already there are skipped
        $columns = array_filter($columns, fn ($name) => !Schema::hasColumn($table, $name), ARRAY_FILTER_USE_KEY);
        if (!$columns) {
            return;
        }
        $driver = DB::connection()->getDriverName();
        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            DB::statement('SET SESSION lock_wait_timeout = 5');
            $sql = implode(', ', array_map(fn ($c, $type) => "ADD COLUMN `{$c}` {$type} NULL", array_keys($columns), $columns));
            try {
                DB::statement("ALTER TABLE `{$table}` {$sql}, ALGORITHM=INSTANT");
            } catch (\Illuminate\Database\QueryException $e) {
                // Older server without instant ADD COLUMN: online rebuild, reads and writes keep going
                if (!str_contains($e->getMessage(), 'ALGORITHM')) {
                    throw $e;
                }
                DB::statement("ALTER TABLE `{$table}` {$sql}, ALGORITHM=INPLACE, LOCK=NONE");
            }
            return;
        }
        Schema::table($table, function (Blueprint $t) use ($columns) {
            foreach ($columns as $name => $type) {
                match (true) {
                    str_starts_with($type, 'VARCHAR') => $t->string($name, (int) filter_var($type, FILTER_SANITIZE_NUMBER_INT))->nullable(),
                    $type === 'LONGTEXT' => $t->longText($name)->nullable(),
                    default => $t->unsignedBigInteger($name)->nullable(),
                };
            }
        });
    }

    public function up(): void
    {
        $this->addColumns('wa_messages', [
            'user_id' => 'VARCHAR(140)', 'media_path' => 'VARCHAR(255)', 'media_mime' => 'VARCHAR(100)',
            'media_size' => 'BIGINT UNSIGNED', 'media_status' => 'VARCHAR(20)',
        ]);
        $this->addColumns('wa_conversations', ['user_id' => 'VARCHAR(140)']);
        $this->addColumns('wa_history_messages', [
            'payload' => 'LONGTEXT', 'media_path' => 'VARCHAR(255)', 'media_mime' => 'VARCHAR(100)',
            'media_size' => 'BIGINT UNSIGNED', 'media_status' => 'VARCHAR(20)',
        ]);

        Schema::create('wa_data_settings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('merchant_id')->unique()->constrained()->cascadeOnDelete();
            $table->boolean('training_consent')->default(false);       // "Allow Hontal to use this merchant's chats to improve its own bot"
            $table->timestamp('consent_changed_at')->nullable();
            $table->foreignId('consent_changed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedSmallInteger('retention_months')->default(12);
            $table->unsignedInteger('media_limit_mb')->default(1024);
            $table->boolean('shadow_mode')->default(false);              // bot drafts replies, never sends them
            $table->boolean('kb_live')->default(false);                  // the live bot also answers from approved knowledge-base entries
            $table->timestamp('pruned_at')->nullable();
            $table->timestamps();
        });

        Schema::create('wa_import_batches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('merchant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('purpose', 20)->default('training');
            $table->json('files');                                       // original file names
            $table->string('chat_title')->nullable();
            $table->json('business_senders');                            // sender names that are the business
            $table->string('date_order', 3);                             // dmy | mdy
            $table->json('counts');
            $table->timestamp('first_at')->nullable();
            $table->timestamp('last_at')->nullable();
            $table->timestamps();
        });

        Schema::create('wa_imported_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('batch_id')->constrained('wa_import_batches')->cascadeOnDelete();
            $table->foreignId('merchant_id')->constrained()->cascadeOnDelete();
            $table->string('thread', 191);                               // one exported chat (usually one customer)
            $table->unsignedInteger('position');
            $table->timestamp('sent_at')->nullable();
            $table->string('sender_role', 10);                           // customer | business | system
            $table->string('sender_name', 191)->nullable();
            $table->string('type', 20);                                  // text | media | deleted | system
            $table->text('body')->nullable();
            $table->string('media_name')->nullable();
            $table->timestamp('created_at')->nullable();

            $table->index(['merchant_id', 'sent_at']);
            $table->index(['batch_id', 'thread', 'position']);
        });

        Schema::create('wa_data_audits', function (Blueprint $table) {
            $table->id();
            $table->foreignId('merchant_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('actor_role', 30)->nullable();
            $table->string('action', 30);                                // export | import | delete_batch | delete_all | settings | analysis | ...
            $table->string('purpose', 20)->nullable();
            $table->json('details')->nullable();
            $table->string('ip', 45)->nullable();
            $table->timestamp('created_at')->nullable();

            $table->index(['merchant_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('wa_data_audits');
        Schema::dropIfExists('wa_imported_messages');
        Schema::dropIfExists('wa_import_batches');
        Schema::dropIfExists('wa_data_settings');
        // The added columns stay: dropping them would rebuild the busy tables; they are nullable and unused by the previous release.
    }
};
