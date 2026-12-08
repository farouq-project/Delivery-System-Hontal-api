<?php

namespace App\Jobs;

use App\Models\DeliveryOrder;
use App\Models\Scopes\MerchantScope;
use App\Models\TenantWaSetting;
use App\Services\WhatsApp\OrderNotifier;
use App\Models\WaAccount;
use App\Models\WaConversation;
use App\Models\WaMessage;
use App\Services\WhatsApp\WhatsAppApiException;
use App\Services\WhatsApp\WhatsAppClient;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

/**
 * Sends one queued wa_messages row. Rate limits and outages are retried with growing waits;
 * errors a retry cannot fix fail the message at once. Always on the WhatsApp queue
 * (config whatsapp.queue_connection), whatever the app's default connection is.
 */
class SendWhatsAppMessage implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 5;

    public function __construct(public readonly int $messageId)
    {
        $this->onConnection(config('whatsapp.queue_connection'));
        $this->onQueue(config('whatsapp.queue'));
        $this->afterCommit();
    }

    /** Seconds before each retry */
    public function backoff(): array
    {
        return [30, 120, 600, 1800];
    }

    public function handle(WhatsAppClient $client): void
    {
        $message = WaMessage::withoutGlobalScope(MerchantScope::class)->find($this->messageId);
        if (!$message || $message->status !== 'queued') {
            return; // already sent, failed or removed
        }
        if ($reason = $this->skipReason($message)) {
            $message->update(['status' => 'skipped', 'error_message' => $reason]); // never sent later
            return;
        }
        $account = $message->wa_account_id ? WaAccount::withoutGlobalScope(MerchantScope::class)->find($message->wa_account_id) : null;
        if (!$account || $account->status !== 'active') {
            $this->markFailed($message, null, 'The WhatsApp number is not connected.');
            return;
        }

        $message->increment('attempts');
        try {
            $result = $client->send($account, $message->payload ?? []);
        } catch (WhatsAppApiException $e) {
            if ($e->retryable) {
                $message->update(['error_code' => $e->errorCode, 'error_message' => $e->getMessage()]);
                throw $e; // retried after backoff(); failed() runs after the last attempt
            }
            $this->markFailed($message, $e->errorCode, $e->getMessage());
            return;
        }

        $message->update(['wamid' => $result['wamid'], 'status' => 'sent', 'sent_at' => now(), 'error_code' => null, 'error_message' => null]);
        if ($message->wa_conversation_id) {
            WaConversation::withoutGlobalScope(MerchantScope::class)->whereKey($message->wa_conversation_id)
                ->update(['last_outbound_at' => now(), 'last_message_at' => now()]);
            // A reply typed in Hontal answers the customer (order notification templates do not)
            if ($message->event === 'reply') {
                WaConversation::withoutGlobalScope(MerchantScope::class)->find($message->wa_conversation_id)?->resolveQuestions('reply');
            }
            // …except that "the driver is on the way" answers a waiting "sudah sampai mana?"
            if ($message->event === 'assigned') {
                WaConversation::withoutGlobalScope(MerchantScope::class)->find($message->wa_conversation_id)?->resolveStatusQuestions();
            }
        }
    }

    /**
     * Why a queued message must not go out now: WhatsApp or that notification was switched off,
     * an order notification is more than whatsapp.max_delay_minutes late, or the order moved on.
     */
    private function skipReason(WaMessage $message): ?string
    {
        if ($message->event === 'test') {
            return null;
        }
        $settings = TenantWaSetting::forMerchant((int) $message->merchant_id);
        if (!$settings->enabled) {
            return 'Not sent: WhatsApp notifications were switched off.';
        }
        if ($message->event === 'auto_reply' && !$settings->auto_reply_enabled) {
            return 'Not sent: the auto-reply was switched off.';
        }
        if ($message->event === 'intake_bot' && !$settings->intake_enabled) {
            return 'Not sent: order via chat was switched off.';
        }
        if (!in_array($message->event, TenantWaSetting::EVENTS, true)) {
            return null; // admin alerts and replies
        }
        if (!$settings->{"notify_{$message->event}"}) {
            return "Not sent: the {$message->event} notification was switched off.";
        }
        $maxDelay = (int) config('whatsapp.max_delay_minutes', 30);
        if ($message->created_at && $message->created_at->lt(now()->subMinutes($maxDelay))) {
            return "Not sent: more than {$maxDelay} minutes late.";
        }
        $status = $message->order_id ? DeliveryOrder::withoutGlobalScope(MerchantScope::class)->whereKey($message->order_id)->value('status') : null;
        if ($message->order_id && !OrderNotifier::stillValid($message->event, $status)) {
            return "Not sent: the order is no longer {$message->event} (now {$status}).";
        }
        return null;
    }

    public function failed(?Throwable $e): void
    {
        $message = WaMessage::withoutGlobalScope(MerchantScope::class)->find($this->messageId);
        if ($message && $message->status === 'queued') {
            $this->markFailed($message, $e instanceof WhatsAppApiException ? $e->errorCode : null, $e?->getMessage() ?? 'Sending failed.');
        }
    }

    private function markFailed(WaMessage $message, ?string $code, string $error): void
    {
        $message->update(['status' => 'failed', 'failed_at' => now(), 'error_code' => $code, 'error_message' => mb_substr($error, 0, 1000)]);
    }
}
