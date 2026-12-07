<?php

namespace App\Services\Intake;

use App\Jobs\SendWhatsAppMessage;
use App\Models\Scopes\MerchantScope;
use App\Models\WaConversation;
use App\Models\WaIntake;
use App\Models\WaMessage;
use App\Services\WhatsApp\WhatsAppClient;

/**
 * The bot's outgoing messages. Each is logged in wa_messages (event intake_bot) and sent by the
 * usual SendWhatsAppMessage job: tried right away, since a chat cannot wait for the next queue
 * run, and queued with the job's retries when that first try fails. A bot message answers the
 * customer, so it closes their open questions like any reply.
 */
class IntakeMessenger
{
    public function text(WaIntake $intake, string $body): WaMessage
    {
        return $this->send($intake, 'text', WhatsAppClient::textPayload($intake->wa_id, $body), $body);
    }

    /** @param array<string, string> $buttons id => title */
    public function buttons(WaIntake $intake, string $body, array $buttons): WaMessage
    {
        return $this->send($intake, 'interactive', WhatsAppClient::buttonsPayload($intake->wa_id, $body, $buttons),
            $body . "\n[" . implode('] [', $buttons) . ']');
    }

    public function locationRequest(WaIntake $intake, string $body): WaMessage
    {
        return $this->send($intake, 'interactive', WhatsAppClient::locationRequestPayload($intake->wa_id, $body), $body . "\n[Kirim lokasi]");
    }

    public function pin(WaIntake $intake, float $lat, float $lng, string $address): WaMessage
    {
        return $this->send($intake, 'location', WhatsAppClient::locationPayload($intake->wa_id, $lat, $lng, 'Lokasi pengantaran', $address),
            "📍 {$address} ({$lat}, {$lng})");
    }

    private function send(WaIntake $intake, string $type, array $payload, string $body): WaMessage
    {
        $message = WaMessage::create([
            'merchant_id' => $intake->merchant_id, 'wa_account_id' => $intake->wa_account_id, 'wa_conversation_id' => $intake->wa_conversation_id,
            'wa_intake_id' => $intake->id, 'order_id' => $intake->order_id, 'direction' => 'outbound', 'event' => 'intake_bot',
            'type' => $type, 'wa_id' => $intake->wa_id, 'body' => mb_substr($body, 0, 4000), 'payload' => $payload, 'status' => 'queued',
        ]);
        try {
            SendWhatsAppMessage::dispatchSync($message->id);
        } catch (\Throwable) {
            SendWhatsAppMessage::dispatch($message->id); // retried with the job's back-off
        }
        WaConversation::withoutGlobalScope(MerchantScope::class)->find($intake->wa_conversation_id)?->resolveQuestions('intake');
        return $message;
    }
}
