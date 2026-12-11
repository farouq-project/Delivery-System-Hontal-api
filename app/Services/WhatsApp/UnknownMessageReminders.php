<?php

namespace App\Services\WhatsApp;

use App\Jobs\RemindUnknownMessage;
use App\Models\Customer;
use App\Models\Scopes\MerchantScope;
use App\Models\TenantWaSetting;
use App\Models\WaConversation;
use App\Models\WaIntake;
use App\Models\WaMessage;
use App\Services\Alerts\AdminAlerts;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * A customer message the chat-order bot cannot answer gets no reply from the bot. It waits for an
 * admin instead: listed as waiting (Settings and Recent chats), and the admins get a push reminder
 * after 5 and after 30 minutes, until someone replies (in Hontal or the WhatsApp Business app) or
 * marks the chat handled. The bot answering a later message does not count as an answer.
 */
class UnknownMessageReminders
{
    /** Minutes after the message: one reminder each */
    public const LAYERS = [5, 30];

    public function __construct(private readonly AdminAlerts $alerts) {}

    public function schedule(WaMessage $message): void
    {
        $message->update(['attention_reason' => WaMessage::BOT_UNKNOWN, 'resolved_at' => null, 'resolved_by' => null]);
        $conversation = WaConversation::withoutGlobalScope(MerchantScope::class)->find($message->wa_conversation_id);
        $conversation?->update([
            'needs_attention' => true, 'attention_reason' => $conversation->attention_reason ?? WaMessage::BOT_UNKNOWN,
            'unanswered_since' => $conversation->unanswered_since ?? $message->created_at,
        ]);
        $at = Carbon::parse($message->created_at ?? now());
        foreach (self::LAYERS as $minutes) {
            RemindUnknownMessage::dispatch($message->id, $minutes)->delay($at->copy()->addMinutes($minutes));
        }
    }

    /** The reminder is due: sent when the message is still unanswered (later, when quiet hours end) */
    public function remind(int $messageId, int $minutes): void
    {
        $message = WaMessage::withoutGlobalScope(MerchantScope::class)->find($messageId);
        if (!$message || $message->resolved_at || $message->attention_reason !== WaMessage::BOT_UNKNOWN) {
            return; // answered or handled
        }
        $conversation = WaConversation::withoutGlobalScope(MerchantScope::class)->find($message->wa_conversation_id);
        if (!$conversation || ($conversation->handled_at && $conversation->handled_at->gte($message->created_at))) {
            return;
        }
        $waiting = WaMessage::withoutGlobalScope(MerchantScope::class)->where('wa_conversation_id', $conversation->id)
            ->where('attention_reason', WaMessage::BOT_UNKNOWN)->whereNull('resolved_at')->orderBy('id')->get();
        // One reminder per waiting stretch: an earlier message whose reminders are still coming speaks for this one
        $earlier = $waiting->first(fn (WaMessage $m) => $m->id < $message->id
            && $m->created_at->gt(now()->subMinutes(max(self::LAYERS))));
        if ($earlier) {
            return;
        }
        $merchantId = (int) $conversation->merchant_id;
        $settings = TenantWaSetting::forMerchant($merchantId);
        if ($quietUntil = UnansweredWatcher::quietUntil($settings, UnansweredWatcher::timezone($merchantId))) {
            RemindUnknownMessage::dispatch($messageId, $minutes)->delay($quietUntil->copy()->addSecond());
            return;
        }

        $name = ($conversation->customer_id
            ? Customer::withoutGlobalScope(MerchantScope::class)->whereKey($conversation->customer_id)->value('customer_name') : null)
            ?: $conversation->profile_name;
        $phone = PhoneNumber::display($conversation->wa_id);
        $said = $waiting->map(fn (WaMessage $m) => '“' . Str::limit(trim($m->displayText()), 200) . '”')->implode(' / ');
        $ulid = $message->wa_intake_id ? WaIntake::withoutGlobalScope(MerchantScope::class)->whereKey($message->wa_intake_id)->value('ulid') : null;
        $this->alerts->send($merchantId, 'intake_question', "Pesan pelanggan belum dibalas ({$minutes} menit)",
            ($name ? "{$name} ({$phone})" : $phone) . ": {$said} — bot tidak menjawab pesan ini; mohon dibalas langsung.",
            config('whatsapp.dashboard_url') . ($ulid ? "/chat-orders?intake={$ulid}" : '/chat-orders'),
            ['source_message_id' => $message->id]);
    }
}
