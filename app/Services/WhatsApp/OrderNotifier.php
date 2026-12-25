<?php

namespace App\Services\WhatsApp;

use App\Jobs\SendWhatsAppMessage;
use App\Models\DeliveryOrder;
use App\Models\Merchant;
use App\Models\Scopes\MerchantScope;
use App\Models\TenantWaSetting;
use App\Models\WaAccount;
use App\Models\WaConversation;
use App\Models\WaMessage;
use App\Models\WaTemplate;
use App\Services\Alerts\AdminAlerts;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * Order notifications on WhatsApp: decides whether one is due, writes it to wa_messages
 * (one per order and event) and queues the send.
 *
 * Nothing is sent or logged unless the merchant has WhatsApp on, the event switched on,
 * a connected number and a template for the event. Kirim (Hontal-delivered) orders and store pickups are skipped.
 */
class OrderNotifier
{
    /** Order statuses in which each notification still makes sense */
    private const STILL_VALID = [
        'assigned'  => ['assigned', 'in_progress'],
        'arriving'  => ['assigned', 'in_progress'],
        'delivered' => ['delivered'],
        'failed'    => ['failed'],
    ];

    public static function stillValid(string $event, ?string $status): bool
    {
        return in_array($status, self::STILL_VALID[$event] ?? [$event], true);
    }

    /**
     * Logs a notification that will not be sent (switched off, too late, the order moved on), when
     * it would otherwise have gone out. Never takes the order + event slot, so a later real change
     * of status can still notify.
     */
    public function skip(DeliveryOrder $order, string $event, string $reason): ?WaMessage
    {
        $merchantId = (int) $order->merchant_id;
        $account = WaAccount::activeFor($merchantId);
        $template = WaTemplate::forEvent($merchantId, $event);
        if ($order->delivery_type === 'hontal_kirim' || $order->fulfilment === DeliveryOrder::FULFILMENT_PICKUP
            || !TenantWaSetting::forMerchant($merchantId)->allows($event) || !$account || !$template) {
            return null;
        }
        return $this->record([
            'merchant_id' => $merchantId, 'wa_account_id' => $account->id, 'order_id' => $order->id, 'direction' => 'outbound',
            'event' => $event, 'type' => 'template', 'template_name' => $template->name, 'wa_id' => PhoneNumber::toWaId($order->customer_phone),
            'status' => 'skipped', 'error_message' => $reason,
        ]);
    }

    public function notify(DeliveryOrder $order, string $event, array $extra = []): ?WaMessage
    {
        if ($order->delivery_type === 'hontal_kirim' || $order->fulfilment === DeliveryOrder::FULFILMENT_PICKUP) {
            return null;
        }
        $merchantId = (int) $order->merchant_id;

        $settings = TenantWaSetting::forMerchant($merchantId);
        if (!$settings->allows($event)) {
            return null;
        }
        $account = WaAccount::activeFor($merchantId);
        $template = WaTemplate::forEvent($merchantId, $event);
        if (!$account || !$template) {
            return null;
        }

        if ($event === 'assigned' && !isset($extra['eta_minutes'])) {
            $extra['eta_minutes'] = app(AssignmentEta::class)->minutes($order, $settings);
        }

        $message = $this->queue($order, $event, $account, $template, PhoneNumber::toWaId($order->customer_phone),
            $this->variables($order, $settings, $extra), 'The order has no valid WhatsApp number.');

        // A failed delivery also alerts the merchant's admin number (with the driver's own words)
        if ($event === 'failed' && $message) {
            $this->alertAdmin($order, $settings, $account);
        }
        return $message;
    }

    /** A failed delivery alerts the admins on every channel switched on (WhatsApp, web push, email, in-app). */
    private function alertAdmin(DeliveryOrder $order, TenantWaSetting $settings, WaAccount $account): void
    {
        $variables = $this->variables($order, $settings, [], true);
        $template = WaTemplate::forEvent((int) $order->merchant_id, 'failed_admin');
        $to = PhoneNumber::toWaId($settings->admin_wa_number);
        $whatsapp = null;
        if ($template && $to) {
            // The shop's own number cannot be messaged: logged as skipped with the reason instead
            $whatsapp = $this->queue($order, 'failed_admin', $account, $template, $account->isOwnNumber($to) ? null : $to,
                $variables, $account->isOwnNumber($to) ? WaAccount::OWN_NUMBER_ERROR : null);
        }

        app(AdminAlerts::class)->send(
            (int) $order->merchant_id, 'failed_delivery', "Pengiriman gagal: {$order->order_number}",
            'Kurir ' . ($variables['driver_name'] ?: '-') . ': ' . ($variables['failure_detail'] ?: '-')
                . '. Pelanggan: ' . $order->customer_name . ' (' . ($order->customer_phone ?: '-') . ').',
            config('whatsapp.dashboard_url') . '/orders?search=' . rawurlencode((string) $order->order_number),
            ['order_id' => $order->id],
            $whatsapp,
        );
    }

    /** Logs one message (unique per order + event) and queues it; null when it was already logged. */
    private function queue(DeliveryOrder $order, string $event, WaAccount $account, WaTemplate $template, ?string $to, array $variables, ?string $noNumberError): ?WaMessage
    {
        $dedupe = "order:{$order->id}:{$event}";
        if (WaMessage::withoutGlobalScope(MerchantScope::class)->where('dedupe_key', $dedupe)->exists()) {
            return null;
        }
        $base = [
            'merchant_id' => $order->merchant_id, 'wa_account_id' => $account->id, 'order_id' => $order->id,
            'direction' => 'outbound', 'event' => $event, 'type' => 'template', 'template_name' => $template->name,
            'dedupe_key' => $dedupe,
        ];
        if (!$to) {
            return $noNumberError ? $this->record($base + ['status' => 'skipped', 'error_message' => $noNumberError]) : null;
        }

        ['payload' => $payload, 'body' => $body] = TemplateMessage::build($template, $variables, $to);
        $conversation = WaConversation::withoutGlobalScope(MerchantScope::class)->firstOrCreate(
            ['wa_account_id' => $account->id, 'wa_id' => $to],
            ['merchant_id' => $order->merchant_id, 'customer_id' => $event === 'failed_admin' ? null : $order->customer_id],
        );
        $message = $this->record($base + [
            'wa_conversation_id' => $conversation->id, 'wa_id' => $to, 'body' => $body, 'payload' => $payload, 'status' => 'queued',
        ]);
        if ($message) {
            SendWhatsAppMessage::dispatch($message->id);
        }
        return $message;
    }

    /**
     * Values a template can use. failure_reason is always the customer-friendly text; the
     * driver's own words (failure_detail) and contact details exist only for the admin alert.
     */
    public function variables(DeliveryOrder $order, TenantWaSetting $settings, array $extra = [], bool $forAdmin = false): array
    {
        $token = $order->ensureTrackingToken();
        $values = [
            'customer_name'  => $order->customer_name,
            'order_number'   => $order->order_number,
            'merchant_name'  => Merchant::withoutGlobalScopes()->whereKey($order->merchant_id)->value('company_name'),
            'driver_name'    => $order->driver_id ? $order->driver()->withoutGlobalScopes()->value('driver_name') : null,
            'tracking_token' => $token,
            'tracking_url'   => config('whatsapp.tracking_base_url') . '/track/' . $token,
            'eta_minutes'    => (string) ($extra['eta_minutes'] ?? $settings->eta_minutes),
            'failure_reason' => FailureReasons::customerText($order->failure_reason, $settings->failure_messages),
            'products'       => $order->product_name,
            'order_value'    => 'Rp ' . number_format((float) $order->order_value, 0, ',', '.'),
        ];
        if ($forAdmin) {
            $values += [
                'failure_detail'   => $order->failure_reason,
                'customer_phone'   => $order->customer_phone,
                'delivery_address' => $order->delivery_address,
            ];
        }
        return $values;
    }

    /** Writes the log row; null when another process already logged this order + event. */
    private function record(array $attributes): ?WaMessage
    {
        try {
            return WaMessage::create($attributes);
        } catch (UniqueConstraintViolationException) {
            return null;
        }
    }
}
