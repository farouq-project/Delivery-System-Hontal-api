<?php

namespace App\Jobs;

use App\Models\Scopes\MerchantScope;
use App\Models\WaAccount;
use App\Models\WaIntake;
use App\Models\WaMessage;
use App\Services\Intake\IntakeEngine;
use App\Services\WhatsApp\WhatsAppClient;
use Carbon\CarbonInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;

/**
 * Delivers the bot's delayed answer (IntakeScheduler) on time although the queue worker only
 * starts once a minute: the job becomes available EARLY_SECONDS before the answer is due, so a
 * worker picks it up in time; it then waits the rest, shows "typing…" for the last
 * TYPING_SECONDS, and answers. Waiting plus answering stays well under the queue's retry_after.
 */
class SendIntakeReply implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public const EARLY_SECONDS = 40;
    public const TYPING_SECONDS = 15;

    public int $tries = 3;
    public int $timeout = 85;

    public function __construct(public readonly int $intakeId)
    {
        $this->onConnection(config('whatsapp.queue_connection'));
        $this->onQueue(config('whatsapp.queue'));
    }

    /** When the job should become available for a worker */
    public static function pickUpAt(CarbonInterface $due): CarbonInterface
    {
        return Carbon::instance($due)->subSeconds(self::EARLY_SECONDS)->max(now());
    }

    public function handle(IntakeEngine $engine, WhatsAppClient $client): void
    {
        $intake = WaIntake::withoutGlobalScope(MerchantScope::class)->find($this->intakeId);
        if (!$intake?->reply_due_at) {
            return; // answered already
        }
        $wait = now()->diffInSeconds($intake->reply_due_at, false);
        if ($wait > self::EARLY_SECONDS + 5) {
            self::dispatch($this->intakeId)->delay(self::pickUpAt($intake->reply_due_at)); // due moved later
            return;
        }
        if ($wait > self::TYPING_SECONDS) {
            Sleep::for((int) ($wait - self::TYPING_SECONDS))->seconds();
        }
        $this->typing($intake, $client);
        $due = WaIntake::withoutGlobalScope(MerchantScope::class)->whereKey($this->intakeId)->value('reply_due_at');
        if ($due && Carbon::parse($due)->isFuture()) {
            Sleep::until(Carbon::parse($due));
        }
        $engine->processDue($this->intakeId);
    }

    /** "typing…" on the customer's latest message, when the API takes it (best effort) */
    private function typing(WaIntake $intake, WhatsAppClient $client): void
    {
        try {
            $wamid = WaMessage::withoutGlobalScope(MerchantScope::class)->where('wa_conversation_id', $intake->wa_conversation_id)
                ->where('direction', 'inbound')->whereNotNull('wamid')->where('created_at', '>=', now()->subDay())->latest('id')->value('wamid');
            $account = WaAccount::withoutGlobalScope(MerchantScope::class)->find($intake->wa_account_id);
            if ($wamid && $account?->status === 'active') {
                $client->typing($account, $wamid);
            }
        } catch (\Throwable $e) {
            Log::info('[WA INTAKE] typing indicator not shown', ['intake_id' => $intake->id, 'error' => mb_substr($e->getMessage(), 0, 200)]);
        }
    }
}
