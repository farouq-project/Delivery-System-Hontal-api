<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * What Meta says about each connected WhatsApp number:
 * - wa_accounts: the last status check (number status, display name, quality, account review,
 *   what blocks sending) as a summary with its level, and when it was checked. Nullable columns,
 *   added without locking the table (ALGORITHM=INSTANT on MariaDB/MySQL).
 * - wa_meta_events: Meta's notices (violation, restriction, disabled/reinstated, offboarded/
 *   reconnected, review and display-name decisions, quality changes) and changes found by a check.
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
                    default => $t->timestamp($name)->nullable(),
                };
            }
        });
    }

    public function up(): void
    {
        $this->addColumns('wa_accounts', ['meta_health' => 'LONGTEXT', 'meta_level' => 'VARCHAR(10)', 'meta_checked_at' => 'TIMESTAMP']);

        Schema::create('wa_meta_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('merchant_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('wa_account_id')->nullable()->constrained('wa_accounts')->nullOnDelete();
            $table->foreignId('wa_onboarding_id')->nullable()->constrained('wa_onboardings')->nullOnDelete();
            $table->string('waba_id', 40)->nullable();
            $table->string('source', 40);                 // account_update | account_review_update | phone_number_name_update | … | check
            $table->string('event', 60);
            $table->string('level', 10);                  // critical | warning | info | ok
            $table->string('title');
            $table->text('detail')->nullable();
            $table->json('payload')->nullable();          // Meta's notice without tokens
            $table->timestamp('resolved_at')->nullable(); // a later "back to normal" closes it
            $table->timestamps();
            $table->index(['merchant_id', 'created_at']);
            $table->index(['waba_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('wa_meta_events');
        // The wa_accounts columns stay: nullable and unused by the previous release.
    }
};
