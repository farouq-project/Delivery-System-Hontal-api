<?php

namespace App\Jobs;

use App\Models\Scopes\MerchantScope;
use App\Models\WaAccount;
use App\Services\WhatsApp\MetaStatus;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;

/**
 * Asks Meta about one WhatsApp number (see MetaStatus::check). Runs on the WhatsApp queue after a
 * notice from Meta, and when someone opens a WhatsApp page and the last check is older than
 * STALE_HOURS — the server has no scheduler, so checks follow activity.
 */
class CheckMetaStatus implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public const STALE_HOURS = 6;

    public int $tries = 1;

    public function __construct(public int $accountId)
    {
        $this->onConnection(config('whatsapp.queue_connection'))->onQueue(config('whatsapp.queue'));
    }

    /** Queues a check unless one was queued in the last 10 minutes; without $force only when the last one is old */
    public static function soon(int $accountId, bool $force = false): void
    {
        try {
            if (!$force && !config('whatsapp.meta_auto_check', true)) {
                return;
            }
            if (!$force) {
                $checked = WaAccount::withoutGlobalScope(MerchantScope::class)->whereKey($accountId)->value('meta_checked_at');
                if ($checked && now()->diffInHours($checked, true) < self::STALE_HOURS) {
                    return;
                }
            }
            if (Cache::add("meta-check:{$accountId}", 1, 600)) {
                self::dispatch($accountId);
            }
        } catch (\Throwable $e) {
            report($e); // a status check never gets in the way
        }
    }

    public function handle(MetaStatus $status): void
    {
        $account = WaAccount::withoutGlobalScope(MerchantScope::class)->find($this->accountId);
        if ($account) {
            $status->check($account);
        }
    }
}
