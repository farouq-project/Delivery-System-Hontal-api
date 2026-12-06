<?php

namespace App\Jobs;

use App\Models\AdminAlert;
use App\Models\PushSubscription;
use App\Models\Scopes\MerchantScope;
use App\Services\Alerts\WebPush;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Mail;
use RuntimeException;
use Throwable;

/** Delivers one queued admin alert by web push or email, on the WhatsApp queue. */
class SendAdminAlert implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    public function __construct(public readonly int $alertId)
    {
        $this->onConnection(config('whatsapp.queue_connection'));
        $this->onQueue(config('whatsapp.queue'));
        $this->afterCommit();
    }

    public function backoff(): array
    {
        return [30, 120];
    }

    public function handle(WebPush $push): void
    {
        $alert = AdminAlert::withoutGlobalScope(MerchantScope::class)->find($this->alertId);
        if (!$alert || $alert->status !== 'queued') {
            return;
        }

        if ($alert->channel === 'push') {
            $device = PushSubscription::withoutGlobalScope(MerchantScope::class)->find($alert->push_subscription_id);
            if (!$device) {
                $alert->update(['status' => 'skipped', 'error' => 'The device turned notifications off.']);
                return;
            }
            $result = $push->send($device, [
                'title' => $alert->title, 'body' => $alert->body, 'url' => $alert->url, 'tag' => "alert-{$alert->id}",
            ]);
            if ($result['ok']) {
                $alert->update(['status' => 'sent', 'sent_at' => now(), 'error' => null]);
                $device->update(['last_success_at' => now(), 'last_error' => null]);
            } elseif ($result['gone']) {
                $device->delete(); // unsubscribed or expired: never try that device again
                $alert->update(['status' => 'failed', 'error' => 'The device is no longer subscribed; it was removed.']);
            } elseif ($result['status'] === 0 || $result['status'] === 429 || $result['status'] >= 500) {
                $alert->update(['error' => $result['error']]);
                throw new RuntimeException((string) $result['error']); // retried
            } else {
                $alert->update(['status' => 'failed', 'error' => $result['error']]);
                $device->update(['last_error' => $result['error']]);
            }
            return;
        }

        if ($alert->channel === 'email') {
            Mail::raw($alert->body . ($alert->url ? "\n\n" . $alert->url : ''), function ($message) use ($alert) {
                $message->to($alert->recipient)->subject($alert->title);
            });
            $alert->update(['status' => 'sent', 'sent_at' => now(), 'error' => null]);
        }
    }

    public function failed(?Throwable $e): void
    {
        AdminAlert::withoutGlobalScope(MerchantScope::class)->whereKey($this->alertId)->where('status', 'queued')
            ->update(['status' => 'failed', 'error' => mb_substr($e?->getMessage() ?? 'Sending failed.', 0, 500)]);
    }
}
