<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\ReadsReviewerEnv;
use App\Services\ReviewTenant;
use Illuminate\Console\Command;

/** Starts the Meta App Review tenant over: demo data seeded again, WhatsApp disconnected. Only that tenant. */
class ResetReviewer extends Command
{
    use ReadsReviewerEnv;

    protected $signature = 'hontal:reset-reviewer {--force : do not ask for confirmation} {--stdin : read DEMO_CUSTOMER_PHONE as KEY=VALUE from STDIN}';

    protected $description = 'Reset the Meta App Review merchant: fresh demo data, WhatsApp disconnected (account, password and plan stay)';

    public function handle(ReviewTenant $tenant): int
    {
        try {
            $merchant = $tenant->find();
        } catch (\RuntimeException $e) {
            $this->error($e->getMessage());
            return self::FAILURE;
        }
        if (!$merchant) {
            $this->error('No review tenant yet. Run php artisan hontal:create-reviewer first.');
            return self::FAILURE;
        }
        if (!$this->option('force') && !$this->confirm("Delete all demo data and the WhatsApp connection of {$merchant->company_name} (#{$merchant->id}) and seed it again?", false)) {
            $this->info('Nothing changed.');
            return self::SUCCESS;
        }

        $env = $this->reviewerEnv();
        try {
            $deleted = $tenant->reset($this->demoPhone($env['DEMO_CUSTOMER_PHONE']));
        } catch (\RuntimeException $e) {
            $this->error($e->getMessage());
            return self::FAILURE;
        }
        $this->table(['Table', 'Rows deleted'], collect($deleted)->map(fn ($n, $t) => [$t, $n])->values()->all() ?: [['—', 0]]);
        $this->info("{$merchant->company_name} reset: demo data seeded again, WhatsApp not connected.");
        return self::SUCCESS;
    }
}
