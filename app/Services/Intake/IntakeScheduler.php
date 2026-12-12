<?php

namespace App\Services\Intake;

use App\Jobs\ProcessIntake;
use App\Jobs\SendIntakeReply;
use App\Models\Scopes\MerchantScope;
use App\Models\TenantWaSetting;
use App\Models\WaIntake;
use App\Models\WaMessage;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * When the bot answers: about two minutes after the customer's message (a random delay between
 * the merchant's min and max seconds), like a person typing. Messages that arrive meanwhile are
 * answered together, at least 15 seconds after the last one. A merchant with a delay of 0 gets
 * the answer right after the webhook, as before.
 *
 * The pending answer is kept on the intake (reply_due_at); SendIntakeReply delivers it.
 */
class IntakeScheduler
{
    /** A delayed answer is never sooner than this after the customer's latest message */
    public const MIN_GAP_SECONDS = 15;

    /** The customer wrote in a chat the bot is working on */
    public function customerWrote(WaIntake $intake, WaMessage $message): void
    {
        $settings = TenantWaSetting::forMerchant((int) $intake->merchant_id);
        if ((int) $settings->intake_reply_delay_max <= 0) {
            $this->now($intake, false);
            return;
        }
        $at = Carbon::parse($message->created_at ?? now());
        $this->schedule($intake, fn (?CarbonInterface $pending) => $pending && $pending->isFuture()
            ? $pending->max($at->copy()->addSeconds(self::MIN_GAP_SECONDS))
            : $at->copy()->addSeconds($settings->replyDelay())->max(now()->addSeconds(self::MIN_GAP_SECONDS)), false);
    }

    /**
     * The bot should speak without a new customer message: it was just started, resumed, or an
     * admin priced an item or accepted the area. Still about two minutes after the customer's
     * last message, or shortly after the admin's action when that is long past.
     */
    public function nudge(WaIntake $intake): void
    {
        $settings = TenantWaSetting::forMerchant((int) $intake->merchant_id);
        if ((int) $settings->intake_reply_delay_max <= 0) {
            $this->now($intake, true);
            return;
        }
        $last = WaMessage::withoutGlobalScope(MerchantScope::class)->where('wa_conversation_id', $intake->wa_conversation_id)
            ->where('direction', 'inbound')->max('created_at');
        $due = ($last ? Carbon::parse($last)->addSeconds($settings->replyDelay()) : now())->max(now()->addSeconds(10));
        $this->schedule($intake, fn (?CarbonInterface $pending) => $pending && $pending->isFuture() ? $pending : $due, true);
    }

    /**
     * The admin replied from the WhatsApp app: the bot speaks no sooner than the end of their quiet
     * window, and then reads what the customer wrote after the admin's last reply.
     */
    public function afterQuiet(WaIntake $intake, CarbonInterface $until, bool $nudge = false): void
    {
        $at = Carbon::parse($until)->addSeconds(5);
        $this->schedule($intake, fn (?CarbonInterface $pending) => $pending && $pending->gt($at) ? $pending : $at, $nudge);
    }

    /** No delay: due now, answered right after the HTTP response */
    private function now(WaIntake $intake, bool $nudge): void
    {
        WaIntake::withoutGlobalScope(MerchantScope::class)->whereKey($intake->id)
            ->update(['reply_due_at' => now(), 'reply_nudge' => DB::raw($nudge ? '1' : 'reply_nudge')]);
        ProcessIntake::dispatchAfterResponse($intake->id);
    }

    /** Sets the due time (under a row lock) and queues the delivery when none is pending */
    private function schedule(WaIntake $intake, callable $due, bool $nudge): void
    {
        $dispatch = DB::transaction(function () use ($intake, $due, $nudge) {
            $row = WaIntake::withoutGlobalScope(MerchantScope::class)->lockForUpdate()->find($intake->id);
            if (!$row) {
                return null;
            }
            $pending = $row->reply_due_at && $row->reply_due_at->isFuture() ? $row->reply_due_at : null;
            $at = $due($pending);
            $row->update(['reply_due_at' => $at, 'reply_nudge' => $row->reply_nudge || $nudge]);
            return $pending ? null : $at; // a pending delivery re-reads the due time when it runs
        });
        if ($dispatch) {
            SendIntakeReply::dispatch($intake->id)->delay(SendIntakeReply::pickUpAt($dispatch));
        }
    }
}
