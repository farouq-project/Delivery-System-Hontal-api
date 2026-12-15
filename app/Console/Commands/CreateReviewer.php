<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\ReadsReviewerEnv;
use App\Models\WaAccount;
use App\Services\ReviewTenant;
use Illuminate\Console\Command;

/**
 * The Meta App Review account: an isolated merchant with demo data and a reviewer owner.
 * Safe to run again: it updates features, the 12 months and the password, and never touches
 * demo data that exists or a WhatsApp number the reviewer connected.
 */
class CreateReviewer extends Command
{
    use ReadsReviewerEnv;

    protected $signature = 'hontal:create-reviewer {--stdin : read REVIEWER_EMAIL / REVIEWER_PASSWORD / DEMO_CUSTOMER_PHONE as KEY=VALUE lines from STDIN}';

    protected $description = 'Create or update the isolated Meta App Review merchant, its reviewer owner and demo data';

    public function handle(ReviewTenant $tenant): int
    {
        $env = $this->reviewerEnv();
        $email = $env['REVIEWER_EMAIL'] ?? 'reviewer@hontal.id';
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $this->error('REVIEWER_EMAIL is not a valid email address.');
            return self::FAILURE;
        }
        $password = $env['REVIEWER_PASSWORD'];
        if ($password === null) {
            $this->warn('REVIEWER_PASSWORD is not set: the account gets a random password nobody knows. Run again with REVIEWER_PASSWORD to sign in.');
        } elseif (mb_strlen($password) < 12) {
            $this->warn('REVIEWER_PASSWORD is shorter than 12 characters; a longer one is safer for an account shared with Meta.');
        }

        try {
            $r = $tenant->ensure($email, $password, $this->demoPhone($env['DEMO_CUSTOMER_PHONE']));
        } catch (\RuntimeException $e) {
            $this->error($e->getMessage());
            return self::FAILURE;
        }

        $merchant = $r['merchant'];
        $connected = WaAccount::activeFor($merchant->id);
        $this->table(['', ''], [
            ['Merchant', "{$merchant->company_name} (#{$merchant->id}) " . ($r['created'] ? '— created' : '— already there, updated')],
            ['Owner', "{$r['owner']->email} (merchant_owner)"],
            ['Password', $r['password_set'] ? 'set from REVIEWER_PASSWORD' : 'unchanged / unknown'],
            ['Subscription', 'active until ' . now()->addMonths(12)->toDateString() . ', no billing'],
            ['Demo data', $r['seeded'] ? 'seeded' : 'kept as it was (use hontal:reset-reviewer to start over)'],
            ['WhatsApp', $connected ? "connected ({$connected->display_phone_number})" : 'not connected'],
        ]);
        $this->line('Sign in at https://app.hontal.id/login → Settings → WhatsApp.');
        return self::SUCCESS;
    }
}
