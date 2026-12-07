<?php

namespace App\Services\WhatsApp;

use App\Jobs\CheckUnansweredConversation;
use App\Models\Merchant;
use App\Models\Scopes\MerchantScope;
use App\Models\TenantWaSetting;
use App\Models\WaAccount;
use App\Models\WaConversation;
use App\Models\WaMessage;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * "Unanswered message" alerts. A customer message that needs a reply (not just thanks or an
 * acknowledgement, see Pleasantries) starts the chat's unanswered stretch; if nobody answers
 * within the merchant's minutes — a reply from the WhatsApp Business app, a Hontal auto-reply
 * or reply, or "mark handled" — the admins get one alert for the stretch. Order notification
 * templates are not answers. Inside quiet hours the alert waits until they end, and goes out only
 * if the chat is still unanswered then. A change of the minutes applies to customers already
 * waiting (see rescheduleWaiting).
 */
class UnansweredWatcher
{
    public function __construct(private readonly CustomerQuestionAlert $alert) {}

    /** A customer message arrived (called by the webhook, before the tracking auto-reply). */
    public function received(WaAccount $account, WaConversation $conversation, WaMessage $message): void
    {
        $settings = TenantWaSetting::forMerchant((int) $account->merchant_id);
        if (!$settings->unanswered_alert_enabled || $account->status !== 'active'
            || $conversation->unanswered_since !== null // already waiting: the running check covers it
            || $conversation->wa_id === PhoneNumber::toWaId($settings->admin_wa_number)
            || !Pleasantries::needsReply((string) $message->type, $message->body)) {
            return;
        }

        $since = Carbon::parse($message->created_at ?? now());
        $conversation->update(['unanswered_since' => $since, 'unanswered_alerted_at' => null]);
        CheckUnansweredConversation::dispatch($conversation->id, $since->getTimestamp())
            ->delay($since->copy()->addMinutes($this->minutes($settings)));
    }

    /** The delayed check: alert once if the stretch that started at $since is still unanswered. */
    public function check(int $conversationId, int $since): void
    {
        // Two checks for one stretch (e.g. after the minutes changed) never alert twice
        Cache::lock("wa-unanswered:{$conversationId}", 60)->get(fn () => $this->checkNow($conversationId, $since));
    }

    /**
     * The merchant changed the minutes: every customer still waiting is checked against the new
     * value (at once when it has passed already).
     */
    public function rescheduleWaiting(int $merchantId): int
    {
        $settings = TenantWaSetting::forMerchant($merchantId);
        if (!$settings->unanswered_alert_enabled) {
            return 0;
        }
        $waiting = WaConversation::withoutGlobalScope(MerchantScope::class)->where('merchant_id', $merchantId)
            ->whereNotNull('unanswered_since')->whereNull('unanswered_alerted_at')->get(['id', 'unanswered_since']);
        foreach ($waiting as $conversation) {
            CheckUnansweredConversation::dispatch($conversation->id, $conversation->unanswered_since->getTimestamp())
                ->delay($conversation->unanswered_since->copy()->addMinutes($this->minutes($settings))->max(now()));
        }
        return $waiting->count();
    }

    private function checkNow(int $conversationId, int $since): void
    {
        $conversation = WaConversation::withoutGlobalScope(MerchantScope::class)->find($conversationId);
        if (!$conversation || !$conversation->unanswered_since || $conversation->unanswered_alerted_at
            || $conversation->unanswered_since->getTimestamp() !== $since) {
            return; // answered meanwhile, already alerted (e.g. as a tracking question), or a newer stretch
        }
        $merchantId = (int) $conversation->merchant_id;
        $settings = TenantWaSetting::forMerchant($merchantId);
        $account = WaAccount::withoutGlobalScope(MerchantScope::class)->find($conversation->wa_account_id);
        if (!$settings->unanswered_alert_enabled || !$account || $account->status !== 'active') {
            return;
        }
        $dueAt = $conversation->unanswered_since->copy()->addMinutes($this->minutes($settings));
        if (now()->lt($dueAt)) {
            // Not due yet: the minutes were raised after the message came in
            CheckUnansweredConversation::dispatch($conversation->id, $since)->delay($dueAt);
            return;
        }

        // The customer's messages of this stretch are listed as waiting in Settings from now on
        $waiting = WaMessage::withoutGlobalScope(MerchantScope::class)
            ->where('wa_conversation_id', $conversation->id)->where('direction', 'inbound')
            ->where('created_at', '>=', $conversation->unanswered_since)->orderBy('id')->get();
        WaMessage::withoutGlobalScope(MerchantScope::class)->whereIn('id', $waiting->pluck('id'))->whereNull('attention_reason')
            ->update(['attention_reason' => 'unanswered']);
        $conversation->update(['needs_attention' => true, 'attention_reason' => $conversation->attention_reason ?? 'unanswered']);

        $quietUntil = self::quietUntil($settings, self::timezone($merchantId));
        if ($quietUntil) {
            CheckUnansweredConversation::dispatch($conversation->id, $since)->delay($quietUntil->copy()->addSecond());
            return; // sent when quiet hours end, if still unanswered
        }

        $minutes = (int) floor(abs($conversation->unanswered_since->diffInMinutes(now())));
        $conversation->update(['unanswered_alerted_at' => now(), 'attention_at' => now()]);
        $whatsapp = $this->alert->send($account, $conversation, $waiting, 'unanswered', "belum dibalas {$minutes} menit",
            TrackingAutoReply::ordersOnTheWay($merchantId, $conversation->wa_id));
        if ($whatsapp) {
            WaMessage::withoutGlobalScope(MerchantScope::class)->whereIn('id', $waiting->pluck('id'))->whereNull('alert_message_id')
                ->update(['alert_message_id' => $whatsapp->id]);
        }
    }

    /**
     * When quiet hours end, if $at falls inside them (merchant's local time; a span like 21:00–07:00
     * crosses midnight). Null outside quiet hours or when they are off.
     */
    public static function quietUntil(TenantWaSetting $settings, string $timezone, ?CarbonInterface $at = null): ?Carbon
    {
        if (!$settings->quiet_hours_enabled || !$settings->quiet_start || !$settings->quiet_end) {
            return null;
        }
        $now = Carbon::instance($at ?? now())->setTimezone($timezone);
        [$sh, $sm] = array_map('intval', explode(':', (string) $settings->quiet_start));
        [$eh, $em] = array_map('intval', explode(':', (string) $settings->quiet_end));
        $start = $now->copy()->setTime($sh, $sm);
        $end = $now->copy()->setTime($eh, $em);

        if ($start->equalTo($end)) {
            return null;
        }
        if ($start->lt($end)) {
            return $now->gte($start) && $now->lt($end) ? $end : null; // e.g. 12:00–13:00
        }
        if ($now->gte($start)) {
            return $end->addDay(); // evening part of 21:00–07:00
        }
        return $now->lt($end) ? $end : null; // early-morning part
    }

    public static function timezone(int $merchantId): string
    {
        return Merchant::withoutGlobalScopes()->whereKey($merchantId)->value('timezone') ?: config('app.timezone');
    }

    private function minutes(TenantWaSetting $settings): int
    {
        return max(1, (int) ($settings->unanswered_minutes ?: 10));
    }
}
