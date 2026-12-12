<?php

namespace App\Jobs;

use App\Models\Scopes\MerchantScope;
use App\Models\WaIntake;
use App\Services\Intake\IntakeEngine;
use Carbon\CarbonInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Carbon;
use Illuminate\Support\Sleep;

/**
 * Delivers the bot's delayed answer (IntakeScheduler) on time although the queue worker only
 * starts once a minute: the job becomes available EARLY_SECONDS before the answer is due, so a
 * worker picks it up in time; it then waits the rest and reads the customer's messages. Only
 * when the bot is about to answer does the customer see "typing…" (TYPING_SECONDS) and their
 * messages turn read; a message the bot leaves for the admin stays unread. Waiting plus
 * answering stays well under the queue's retry_after.
 */
class SendIntakeReply implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public const EARLY_SECONDS = 40;
    public const TYPING_SECONDS = 4;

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

    public function handle(IntakeEngine $engine): void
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
        $due = WaIntake::withoutGlobalScope(MerchantScope::class)->whereKey($this->intakeId)->value('reply_due_at');
        if ($due && Carbon::parse($due)->isFuture()) {
            Sleep::until(Carbon::parse($due));
        }
        // "typing…" only once the bot knows it will answer: never while it stays silent
        $engine->processDue($this->intakeId, self::TYPING_SECONDS);
    }
}
