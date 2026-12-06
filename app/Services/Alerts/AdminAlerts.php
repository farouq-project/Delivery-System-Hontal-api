<?php

namespace App\Services\Alerts;

use App\Jobs\SendAdminAlert;
use App\Models\AdminAlert;
use App\Models\PushSubscription;
use App\Models\Scopes\MerchantScope;
use App\Models\TenantWaSetting;
use App\Models\User;
use App\Models\WaMessage;
use Illuminate\Support\Collection;

/**
 * Admin alerts (customer questions the auto-reply could not answer, failed deliveries) on every
 * channel the merchant has switched on: the dashboard bell (in-app), web push to the admins'
 * devices, email, and WhatsApp to the admin number (sent by the caller, logged here).
 * Each channel and recipient gets its own admin_alerts row with its status.
 */
class AdminAlerts
{
    /** Merchant users who receive admin alerts */
    public const ROLES = ['merchant_owner', 'dispatcher', 'merchant_ops'];

    /**
     * @param array{order_id?: int, source_message_id?: int} $context
     * @return Collection<int, AdminAlert>
     */
    public function send(int $merchantId, string $kind, string $title, string $body, ?string $url, array $context = [], ?WaMessage $whatsapp = null): Collection
    {
        $settings = TenantWaSetting::forMerchant($merchantId);
        $base = [
            'merchant_id' => $merchantId, 'kind' => $kind, 'title' => $title, 'body' => $body, 'url' => $url,
            'order_id' => $context['order_id'] ?? null, 'source_message_id' => $context['source_message_id'] ?? null,
        ];
        $users = $this->recipients($merchantId);
        $logged = collect();

        if ($settings->alert_in_app) {
            foreach ($users as $user) {
                $logged->push(AdminAlert::create($base + [
                    'user_id' => $user->id, 'channel' => 'in_app', 'recipient' => $user->name, 'status' => 'sent', 'sent_at' => now(),
                ]));
            }
        }

        if ($settings->alert_push) {
            $devices = PushSubscription::withoutGlobalScope(MerchantScope::class)
                ->where('merchant_id', $merchantId)->whereIn('user_id', $users->pluck('id'))->get();
            foreach ($devices as $device) {
                $logged->push($this->queue($base + [
                    'user_id' => $device->user_id, 'channel' => 'push', 'recipient' => self::deviceName($device),
                    'push_subscription_id' => $device->id,
                ], WebPush::configured() ? null : 'Web push keys are not configured on the server.'));
            }
        }

        if ($settings->alert_email) {
            foreach ($settings->alert_emails ?? [] as $email) {
                $logged->push($this->queue($base + ['channel' => 'email', 'recipient' => $email],
                    self::emailConfigured() ? null : 'Email is not set up on the server (MAIL_MAILER).'));
            }
        }

        if ($whatsapp) {
            $logged->push(AdminAlert::create($base + [
                'channel' => 'whatsapp', 'recipient' => '+' . $whatsapp->wa_id, 'wa_message_id' => $whatsapp->id,
                'status' => $whatsapp->status === 'skipped' ? 'skipped' : 'queued', 'error' => $whatsapp->error_message,
            ]));
        }

        return $logged;
    }

    /** @return Collection<int, User> */
    public function recipients(int $merchantId): Collection
    {
        return User::where('merchant_id', $merchantId)->whereIn('role', self::ROLES)->where('is_active', true)->get(['id', 'name']);
    }

    public static function emailConfigured(): bool
    {
        return !in_array(config('mail.default'), ['log', 'array', null], true);
    }

    /** "Chrome on Android" style label for the log, from the device's user agent */
    public static function deviceName(PushSubscription $device): string
    {
        $ua = (string) $device->user_agent;
        $os = match (true) {
            str_contains($ua, 'iPhone'), str_contains($ua, 'iPad') => 'iPhone/iPad',
            str_contains($ua, 'Android') => 'Android',
            str_contains($ua, 'Windows') => 'Windows',
            str_contains($ua, 'Mac OS') => 'Mac',
            default => 'device',
        };
        $browser = match (true) {
            str_contains($ua, 'Edg/') => 'Edge',
            str_contains($ua, 'Firefox') => 'Firefox',
            str_contains($ua, 'Chrome') => 'Chrome',
            str_contains($ua, 'Safari') => 'Safari',
            default => 'browser',
        };
        return "{$browser} on {$os}";
    }

    private function queue(array $attributes, ?string $skipReason): AdminAlert
    {
        $alert = AdminAlert::create($attributes + ['status' => $skipReason ? 'skipped' : 'queued', 'error' => $skipReason]);
        if (!$skipReason) {
            SendAdminAlert::dispatch($alert->id);
        }
        return $alert;
    }
}
