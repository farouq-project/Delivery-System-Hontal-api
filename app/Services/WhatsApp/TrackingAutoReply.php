<?php

namespace App\Services\WhatsApp;

use App\Jobs\SendWhatsAppMessage;
use App\Models\Customer;
use App\Models\DeliveryOrder;
use App\Models\MerchantSetting;
use App\Models\Scopes\MerchantScope;
use App\Models\TenantWaSetting;
use App\Models\WaAccount;
use App\Models\WaConversation;
use App\Models\WaMessage;
use App\Models\WaTemplate;
use App\Services\Alerts\AdminAlerts;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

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
    public function __construct(private readonly AdminAlerts $alerts) {}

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
     * are alerted on every channel (not more than once per customer per cooldown).
     */
    private function flag(WaAccount $account, WaConversation $conversation, TenantWaSetting $settings, WaMessage $inbound, Collection $orders, ?string $reason): void
    {
        $reason ??= $orders->isEmpty() ? 'no_active_order' : 'several_active_orders';
        $alertDue = !$conversation->attention_at || $conversation->attention_at->lt(now()->subMinutes($this->cooldown()));

        $inbound->update(['attention_reason' => $reason]);
        $conversation->update([
            'needs_attention'  => true,
            'attention_reason' => $reason,
            'attention_at'     => $alertDue ? now() : $conversation->attention_at,
        ]);
        if (!$alertDue) {
            return;
        }

        $name = ($conversation->customer_id
            ? Customer::withoutGlobalScope(MerchantScope::class)->whereKey($conversation->customer_id)->value('customer_name')
            : null) ?: $conversation->profile_name;
        $phone = PhoneNumber::display($conversation->wa_id);
        $contact = $name ? "{$name} ({$phone})" : $phone;
        $situation = match ($reason) {
            'no_active_order'       => 'tidak ada pesanan yang sedang diantar untuk nomor ini',
            'several_active_orders' => $orders->count() . ' pesanan sedang diantar untuk nomor ini',
            default                 => 'pelacakan publik sedang nonaktif',
        };

        $whatsapp = $this->alertAdmin($account, $conversation, $settings, $inbound, $orders, $name, $phone, $situation);
        if ($whatsapp) {
            $inbound->update(['alert_message_id' => $whatsapp->id]);
        }
        $this->alerts->send(
            (int) $account->merchant_id, 'question', 'Pertanyaan pelanggan perlu dibalas',
            $contact . ': “' . Str::limit(trim((string) $inbound->body), 200) . '” — ' . $situation . '.',
            config('whatsapp.dashboard_url') . '/settings?tab=whatsapp',
            ['source_message_id' => $inbound->id, 'order_id' => $orders->count() === 1 ? $orders->first()->id : null],
            $whatsapp,
        );
    }

    /**
     * The WhatsApp alert to the admin number: the question alert template, or without one the
     * failed-delivery admin template with the note where the driver's failure text normally goes.
     */
    private function alertAdmin(WaAccount $account, WaConversation $conversation, TenantWaSetting $settings, WaMessage $inbound, Collection $orders, ?string $name, string $phone, string $situation): ?WaMessage
    {
        $to = PhoneNumber::toWaId($settings->admin_wa_number);
        if (!$to) {
            return null;
        }
        $merchantId = (int) $account->merchant_id;
        $template = WaTemplate::forEvent($merchantId, 'inquiry_admin');
        if (!$template) {
            $template = WaTemplate::forEvent($merchantId, 'failed_admin');
            if (!$template) {
                return null;
            }
            Log::warning('[WA] no template for customer question alerts; using the failed-delivery admin template', [
                'merchant_id' => $merchantId, 'template' => $template->name,
            ]);
        }

        $variables = [
            'order_number'   => $orders->pluck('order_number')->implode(', ') ?: '-',
            'driver_name'    => $orders->map(fn ($o) => $o->driver()->withoutGlobalScopes()->value('driver_name'))->filter()->unique()->implode(', ') ?: '-',
            'failure_detail' => 'Pertanyaan pelanggan belum dibalas otomatis (' . $situation . '): "'
                . Str::limit((string) $inbound->body, 120) . '". Mohon dibalas manual.',
            'customer_phone' => $phone,
            'customer_name'  => $name ?: '-',
            // hontal_pertanyaan_admin: "Pelanggan: {{1}}. Pesan: {{2}}."
            'customer_contact'  => $name ? "{$name} ({$phone})" : $phone,
            'customer_question' => Str::limit(trim((string) $inbound->body), 300),
        ];

        ['payload' => $payload, 'body' => $body] = TemplateMessage::build($template, $variables, $to);
        $adminChat = WaConversation::withoutGlobalScope(MerchantScope::class)->firstOrCreate(
            ['wa_account_id' => $account->id, 'wa_id' => $to],
            ['merchant_id' => $account->merchant_id],
        );
        $alert = [
            'order_id' => $orders->count() === 1 ? $orders->first()->id : null, 'event' => 'inquiry_admin', 'type' => 'template',
            'template_name' => $template->name, 'body' => $body, 'payload' => $payload,
        ];
        // Logged, not sent, when the admin number is the shop's own: Meta would reject it
        return $this->push($account, $adminChat, $account->isOwnNumber($to)
            ? $alert + ['status' => 'skipped', 'error_message' => WaAccount::OWN_NUMBER_ERROR]
            : $alert);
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
