<?php

namespace Tests\Feature\Pos;

use Illuminate\Support\Facades\DB;

/**
 * Test-only workaround for a pre-existing SQLite incompatibility in the migration chain.
 *
 * 2026_07_14_200001_fix_routing_algorithm_enum widens merchant_settings.routing_algorithm
 * with a MySQL-only ALTER, so on SQLite the column keeps its original CHECK constraint.
 * 2026_08_14_000010_seed_kirim_platform_settings then inserts routing_algorithm='balanced',
 * which that stale CHECK rejects, and every RefreshDatabase test fails during migration.
 * Production MySQL is unaffected.
 *
 * Disabling CHECK enforcement on the in-memory test connection lets the chain complete
 * without touching any migration or production code.
 */
trait IgnoresSqliteCheckConstraints
{
    protected function beforeRefreshingDatabase(): void
    {
        if (DB::connection()->getDriverName() === 'sqlite') {
            DB::connection()->statement('PRAGMA ignore_check_constraints = 1');
        }
    }
}
