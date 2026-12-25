<?php

namespace App\Services\WhatsApp;

use App\Jobs\SendWhatsAppMessage;
use App\Models\DeliveryOrder;
use App\Models\MerchantSetting;
use App\Models\Scopes\MerchantScope;
use App\Models\TenantWaSetting;
use App\Models\WaAccount;
use App\Models\WaConversation;
use App\Models\WaMessage;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * Answers "where is my order?" with the order's tracking link.
 *
 * Only when the merchant has it switched on (master switch included), the message matches one
 * of the merchant's keywords (typos forgiven, see TrackingKeywords), it is under 24 hours old
 * (WhatsApp allows free-form text only then), the admin has not replied from the WhatsApp
 * Business app in the last minutes, and the sender has exactly one of the merchant's orders on
 * the way. At most one reply per order per cooldown. With no order or several on the way
 * nothing is replied: the question stays open in Settings and the admins are alerted on every
 * channel switched on (at most once per customer per cooldown). Each open question closes when a
 * later auto-reply, the admin or a reply from the WhatsApp Business app answers that customer.
 */
class TrackingAutoReply
{
    public function __construct(private readonly CustomerQuestionAlert $alert) {}

    public function handle(WaAccount $account, WaConversation $conversation, WaMessage $inbound, CarbonInterface $sentAt): ?WaMessage
    {
        $merchantId = (int) $account->merchant_id;
        $settings   = TenantWaSetting::forMerchant($merchantId);

        if (!$settings->autoReplies() || $inbound->type !== 'text' || !self::matches((string) $inbound->body, $settings->keywords())) {
            return null;
        }
        if ($sentAt->lt(now()->subDay()) || $conversation->wa_id === PhoneNumber::toWaId($settings->admin_wa_number)) {
            return null; // outside the 24-hour window, or the admin's own number
        }
        if ($this->adminIsReplying($conversation)) {
            return null; // the admin is talking to this customer in the WhatsApp Business app
        }

        $orders     = self::ordersOnTheWay($merchantId, $conversation->wa_id);
        $trackingOn = (bool) (MerchantSetting::where('merchant_id', $merchantId)->value('public_tracking_enabled') ?? true);

        if ($orders->count() !== 1 || !$trackingOn) {
            $this->flag($account, $conversation, $settings, $inbound, $orders, $trackingOn ? null : 'tracking_off');
            return null;
        }

        $order = $orders->first();
        $inbound->update(['order_id' => $order->id]); // the question shows in the order's WhatsApp log

        return Cache::lock("wa:auto-reply:{$order->id}", 10)->get(fn () => $this->reply($account, $conversation, $settings, $order)) ?: null;
    }

    /**
     * The tracking link for one order, for the chat-order bot answering "sudah sampai mana?" after an
     * order: whatever the auto-reply switch, but only with public tracking on and not again within
     * the cooldown. Null when nothing was sent.
     */
    public function linkFor(WaAccount $account, WaConversation $conversation, DeliveryOrder $order, ?WaMessage $inbound = null): ?WaMessage
    {
        if (!(bool) (MerchantSetting::where('merchant_id', $account->merchant_id)->value('public_tracking_enabled') ?? true)) {
            return null;
        }
        $inbound?->update(['order_id' => $order->id]);
        $settings = TenantWaSetting::forMerchant((int) $account->merchant_id);
        return Cache::lock("wa:auto-reply:{$order->id}", 10)->get(fn () => $this->reply($account, $conversation, $settings, $order)) ?: null;
    }

    /** Sent within the cooldown already */
    public function recentlySent(DeliveryOrder $order): bool
    {
        return WaMessage::withoutGlobalScope(MerchantScope::class)->where('order_id', $order->id)->where('event', 'auto_reply')
            ->where('created_at', '>=', now()->subMinutes($this->cooldown()))->exists();
    }

    public static function matches(string $text, array $keywords): bool
    {
        return TrackingKeywords::matches($text, $keywords);
    }

    /** The merchant's orders for this number that are on the way (Kirim orders are not notified) */
    public static function ordersOnTheWay(int $merchantId, string $waId): Collection
    {
        return DeliveryOrder::withoutGlobalScope(MerchantScope::class)
            ->where('merchant_id', $merchantId)
            ->whereIn('status', ['assigned', 'in_progress'])
            ->where('delivery_type', '<>', 'hontal_kirim')
            ->where('fulfilment', DeliveryOrder::FULFILMENT_DELIVERY)
            ->whereNotNull('customer_phone')
            ->get()
            ->filter(fn (DeliveryOrder $o) => PhoneNumber::toWaId($o->customer_phone) === $waId)
            ->values();
    }

    /** A reply sent from the WhatsApp Business app (coexistence) to this customer within the cooldown */
    private function adminIsReplying(WaConversation $conversation): bool
    {
        return WaMessage::withoutGlobalScope(MerchantScope::class)
            ->where('wa_conversation_id', $conversation->id)
            ->where('event', 'app_reply')
            ->where('created_at', '>=', now()->subMinutes($this->cooldown()))
            ->exists();
    }

    private function reply(WaAccount $account, WaConversation $conversation, TenantWaSetting $settings, DeliveryOrder $order): ?WaMessage
    {
        $recent = WaMessage::withoutGlobalScope(MerchantScope::class)
            ->where('order_id', $order->id)
            ->where('event', 'auto_reply')
            ->where('created_at', '>=', now()->subMinutes($this->cooldown()))
            ->exists();
        if ($recent) {
            return null;
        }

        $link = config('whatsapp.tracking_base_url') . '/track/' . $order->ensureTrackingToken();
        $text = str_replace('{link}', $link, $settings->replyText());

        $conversation->resolveQuestions('auto_reply'); // earlier questions from this customer are answered too
        return $this->push($account, $conversation, [
            'order_id' => $order->id, 'event' => 'auto_reply', 'type' => 'text', 'body' => $text,
            'payload' => WhatsAppClient::textPayload($conversation->wa_id, $text, true),
        ]);
    }

    /**
     * No single order to answer about: the question stays open for the merchant, and the admins
     * are alerted on every channel — once per waiting customer: not again while an alert for this
     * unanswered stretch is out, nor within the cooldown. This alert also counts as the stretch's
     * unanswered-message alert, so the same message never alerts twice.
     */
    private function flag(WaAccount $account, WaConversation $conversation, TenantWaSetting $settings, WaMessage $inbound, Collection $orders, ?string $reason): void
    {
        $reason ??= $orders->isEmpty() ? 'no_active_order' : 'several_active_orders';
        $alertDue = $conversation->unanswered_alerted_at === null
            && (!$conversation->attention_at || $conversation->attention_at->lt(now()->subMinutes($this->cooldown())));

        $inbound->update(['attention_reason' => $reason]);
        $conversation->update([
            'needs_attention'       => true,
            'attention_reason'      => $reason,
            'attention_at'          => $alertDue ? now() : $conversation->attention_at,
            'unanswered_alerted_at' => $conversation->unanswered_alerted_at ?? ($conversation->unanswered_since ? now() : null),
        ]);
        if (!$alertDue) {
            return;
        }

        $situation = match ($reason) {
            'no_active_order'       => 'tidak ada pesanan yang sedang diantar untuk nomor ini',
            'several_active_orders' => $orders->count() . ' pesanan sedang diantar untuk nomor ini',
            default                 => 'pelacakan publik sedang nonaktif',
        };
        $whatsapp = $this->alert->send($account, $conversation, collect([$inbound]), 'question', $situation, $orders);
        if ($whatsapp) {
            $inbound->update(['alert_message_id' => $whatsapp->id]);
        }
    }

    /** Logs an outgoing message and queues the send (unless it is logged as skipped). */
    private function push(WaAccount $account, WaConversation $conversation, array $attributes): WaMessage
    {
        $message = WaMessage::create($attributes + [
            'merchant_id' => $account->merchant_id, 'wa_account_id' => $account->id, 'wa_conversation_id' => $conversation->id,
            'direction' => 'outbound', 'wa_id' => $conversation->wa_id, 'status' => 'queued',
        ]);
        if ($message->status === 'queued') {
            SendWhatsAppMessage::dispatch($message->id);
        }
        return $message;
    }

    private function cooldown(): int
    {
        return (int) config('whatsapp.auto_reply_cooldown_minutes', 10);
    }
}
