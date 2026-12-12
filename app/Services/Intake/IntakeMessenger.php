<?php

namespace App\Services\Intake;

use App\Jobs\SendWhatsAppMessage;
use App\Models\Scopes\MerchantScope;
use App\Models\WaConversation;
use App\Models\WaIntake;
use App\Models\WaMessage;
use App\Models\WaAccount;
use App\Services\WhatsApp\WhatsAppClient;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;

/**
 * The bot's outgoing messages. Each is logged in wa_messages (event intake_bot) and sent by the
 * usual SendWhatsAppMessage job: tried right away, since a chat cannot wait for the next queue
 * run, and queued with the job's retries when that first try fails (e.g. Meta's #131000). The
 * first try calls the job directly: a synchronous dispatch would run the job's failed() on the
 * first error and mark the message failed before any retry. A bot message answers the customer,
 * so it closes their open questions like any reply.
 */
class IntakeMessenger
{
    /** Seconds of "typing…" before the bot's next message; null: none (used once) */
    private ?int $typing = null;

    /**
     * Shows "typing…" just before the bot's first message of this run, so the customer only sees
     * it when the bot really answers. The same WhatsApp call marks their messages as read (blue
     * ticks): while the bot stays silent and leaves a message for the admin, it stays unread.
     */
    public function typingFirst(?int $seconds): void
    {
        $this->typing = $seconds;
    }

    /** Before the bot speaks (also before a tracking link it sends): "typing…" once, then a short pause */
    public function aboutToSpeak(WaIntake $intake): void
    {
        $seconds = $this->typing;
        if ($seconds === null) {
            return;
        }
        $this->typing = null;
        try {
            $wamid = WaMessage::withoutGlobalScope(MerchantScope::class)->where('wa_conversation_id', $intake->wa_conversation_id)
                ->where('direction', 'inbound')->whereNotNull('wamid')->where('created_at', '>=', now()->subDay())->latest('id')->value('wamid');
            $account = WaAccount::withoutGlobalScope(MerchantScope::class)->find($intake->wa_account_id);
            if ($wamid && $account?->status === 'active' && app(WhatsAppClient::class)->typing($account, $wamid)) {
                Sleep::for($seconds)->seconds();
            }
        } catch (\Throwable $e) {
            Log::info('[WA INTAKE] typing indicator not shown', ['intake_id' => $intake->id, 'error' => mb_substr($e->getMessage(), 0, 200)]);
        }
    }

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
        $this->aboutToSpeak($intake);
        $message = WaMessage::create([
            'merchant_id' => $intake->merchant_id, 'wa_account_id' => $intake->wa_account_id, 'wa_conversation_id' => $intake->wa_conversation_id,
            'wa_intake_id' => $intake->id, 'order_id' => $intake->order_id, 'direction' => 'outbound', 'event' => 'intake_bot',
            'type' => $type, 'wa_id' => $intake->wa_id, 'body' => mb_substr($body, 0, 4000), 'payload' => $payload, 'status' => 'queued',
        ]);
        DB::afterCommit(function () use ($message) { // inside a transaction: once the row is saved
            try {
                (new SendWhatsAppMessage($message->id))->handle(app(WhatsAppClient::class));
            } catch (\Throwable) {
                SendWhatsAppMessage::dispatch($message->id)->delay(now()->addSeconds(30)); // then the job's own retries
            }
        });
        WaConversation::withoutGlobalScope(MerchantScope::class)->find($intake->wa_conversation_id)?->resolveQuestions('intake');
        return $message;
    }
}
