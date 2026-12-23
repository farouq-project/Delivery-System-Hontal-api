<?php

namespace App\Console\Commands;

use App\Services\WhatsApp\AdReferrals;
use Illuminate\Console\Command;

/** Finds Click-to-WhatsApp ads in customer messages stored before ads were tracked (safe to run again) */
class BackfillAdReferrals extends Command
{
    protected $signature = 'whatsapp:ad-referrals {--merchant= : One merchant only}';

    protected $description = 'Record the ads customer chats came from, from the messages already stored';

    public function handle(AdReferrals $ads): int
    {
        $added = $ads->backfill($this->option('merchant') ? (int) $this->option('merchant') : null);
        $this->info("{$added} ad chat(s) recorded.");
        return self::SUCCESS;
    }
}
