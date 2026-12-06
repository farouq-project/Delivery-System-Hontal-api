<?php

namespace App\Services\WhatsApp;

use App\Jobs\SendWhatsAppMessage;
use App\Models\Customer;
use App\Models\Scopes\MerchantScope;
use App\Models\TenantWaSetting;
use App\Models\WaAccount;
use App\Models\WaConversation;
use App\Models\WaMessage;
use App\Models\WaTemplate;
use App\Services\Alerts\AdminAlerts;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Tells the admins that a customer is waiting for a reply (a tracking question the auto-reply
 * could not answer, or a message nobody answered in time), on every channel switched on: the
 * question template to the admin WhatsApp number, and in-app, push and email via AdminAlerts.
 */
class CustomerQuestionAlert
{
    private const TITLES = [
        'question'   => 'Pertanyaan pelanggan perlu dibalas',
        'unanswered' => 'Pesan pelanggan belum dibalas',
    ];

    public function __construct(private readonly AdminAlerts $alerts) {}

    /**
     * @param Collection<int, WaMessage> $messages the customer's waiting messages, oldest first
     * @param Collection<int, \App\Models\DeliveryOrder> $orders the customer's orders on the way
     * @return WaMessage|null the WhatsApp alert, when one was logged
     */
    public function send(WaAccount $account, WaConversation $conversation, Collection $messages, string $kind, string $situation, Collection $orders): ?WaMessage
    {
        $settings = TenantWaSetting::forMerchant((int) $account->merchant_id);
        $name = ($conversation->customer_id
            ? Customer::withoutGlobalScope(MerchantScope::class)->whereKey($conversation->customer_id)->value('customer_name')
            : null) ?: $conversation->profile_name;
        $phone = PhoneNumber::display($conversation->wa_id);
        $contact = $name ? "{$name} ({$phone})" : $phone;
        $said = $messages->map(fn (WaMessage $m) => trim((string) $m->body))->filter()->values();

        $whatsapp = $this->whatsapp($account, $conversation, $settings, $said, $orders, $name, $phone, $contact, $situation);

        $single = $orders->count() === 1 ? $orders->first() : null;
        $this->alerts->send(
            (int) $account->merchant_id, $kind, self::TITLES[$kind] ?? self::TITLES['question'],
            $contact . ': ' . $said->map(fn ($s) => '“' . Str::limit($s, 200) . '”')->implode(' / ') . ' — ' . $situation . '.',
            config('whatsapp.dashboard_url') . ($single ? '/orders?search=' . rawurlencode((string) $single->order_number) : '/settings?tab=whatsapp'),
            ['source_message_id' => $messages->first()?->id, 'order_id' => $single?->id],
            $whatsapp,
        );
        return $whatsapp;
    }

    /**
     * The WhatsApp alert to the admin number: the question template, or without one the
     * failed-delivery admin template with the note where the driver's failure text normally goes.
     */
    private function whatsapp(WaAccount $account, WaConversation $conversation, TenantWaSetting $settings, Collection $said, Collection $orders,
                              ?string $name, string $phone, string $contact, string $situation): ?WaMessage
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

        $question = Str::limit($said->implode(' / '), 300);
        $variables = [
            'order_number'   => $orders->pluck('order_number')->implode(', ') ?: '-',
            'driver_name'    => $orders->map(fn ($o) => $o->driver()->withoutGlobalScopes()->value('driver_name'))->filter()->unique()->implode(', ') ?: '-',
            'failure_detail' => 'Pesan pelanggan belum dibalas (' . $situation . '): "' . Str::limit($said->implode(' / '), 120) . '". Mohon dibalas manual.',
            'customer_phone' => $phone,
            'customer_name'  => $name ?: '-',
            // hontal_pertanyaan_admin: "Pelanggan: {{1}}. Pesan: {{2}}."
            'customer_contact'  => $contact,
            'customer_question' => $question,
        ];

        ['payload' => $payload, 'body' => $body] = TemplateMessage::build($template, $variables, $to);
        $adminChat = WaConversation::withoutGlobalScope(MerchantScope::class)->firstOrCreate(
            ['wa_account_id' => $account->id, 'wa_id' => $to],
            ['merchant_id' => $account->merchant_id],
        );
        $attributes = [
            'merchant_id' => $account->merchant_id, 'wa_account_id' => $account->id, 'wa_conversation_id' => $adminChat->id,
            'order_id' => $orders->count() === 1 ? $orders->first()->id : null, 'direction' => 'outbound', 'event' => 'inquiry_admin',
            'type' => 'template', 'template_name' => $template->name, 'wa_id' => $to, 'body' => $body, 'payload' => $payload,
        ];
        // Logged, not sent, when the admin number is the shop's own: Meta would reject it
        $message = WaMessage::create($attributes + ($account->isOwnNumber($to)
            ? ['status' => 'skipped', 'error_message' => WaAccount::OWN_NUMBER_ERROR]
            : ['status' => 'queued']));
        if ($message->status === 'queued') {
            SendWhatsAppMessage::dispatch($message->id);
        }
        return $message;
    }
}
