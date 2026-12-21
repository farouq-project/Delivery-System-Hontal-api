<?php

namespace App\Console\Commands;

use App\Models\WaAccount;
use App\Services\ChatData\ChatRetention;
use Illuminate\Console\Command;

/** Deletes chats older than each merchant's retention (wa_data_settings.retention_months, default 12) */
class PruneChatsCommand extends Command
{
    protected $signature = 'chats:prune {--merchant= : only this merchant ID}';

    protected $description = 'Delete WhatsApp chats older than each merchant\'s retention setting';

    public function handle(ChatRetention $retention): int
    {
        $ids = $this->option('merchant') ? [(int) $this->option('merchant')]
            : WaAccount::withoutGlobalScopes()->distinct()->pluck('merchant_id')->map(fn ($id) => (int) $id)->all();
        foreach ($ids as $id) {
            $d = $retention->prune($id);
            $this->line("Merchant #{$id}: {$d['messages']} messages, {$d['history']} history, {$d['imports']} imports, {$d['files']} files deleted.");
        }
        return self::SUCCESS;
    }
}
