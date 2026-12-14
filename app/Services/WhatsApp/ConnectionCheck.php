<?php

namespace App\Services\WhatsApp;

use App\Models\WaAccount;

/**
 * "Save and check" for a connected number (manual or Embedded Signup): the number and token
 * work; whether the number is also used in the WhatsApp Business app (coexistence); and
 * whether an app is subscribed to the WhatsApp Business Account's webhooks, subscribing the
 * token's app when none is (without it no inbound message or status reaches us).
 */
class ConnectionCheck
{
    public function __construct(private readonly WhatsAppClient $client) {}

    public function run(WaAccount $account): void
    {
        try {
            $info = $this->client->phoneNumber($account);
            $account->update([
                'display_phone_number' => $info['display_phone_number'] ?? $account->display_phone_number,
                'verified_name' => $info['verified_name'] ?? $account->verified_name,
                'status' => 'active', 'last_error' => null, 'connected_at' => $account->connected_at ?? now(),
            ]);
        } catch (WhatsAppApiException $e) {
            $account->update(['status' => 'error', 'last_error' => $e->getMessage(), 'checked_at' => now()]);
            return;
        }

        try {
            $details = $this->client->phoneNumberDetails($account);
            $account->update([
                'is_on_biz_app' => isset($details['is_on_biz_app']) ? (bool) $details['is_on_biz_app'] : null,
                'platform_type' => $details['platform_type'] ?? null,
                'number_status' => $details['status'] ?? null,
            ]);
        } catch (WhatsAppApiException) {
            // optional details; the connection itself is fine
        }

        $subscription = ['webhook_subscribed' => null, 'subscribed_apps' => null, 'subscription_error' => null];
        if (!$account->waba_id) {
            $subscription['subscription_error'] = 'Add the WhatsApp Business Account ID to check the webhook subscription.';
        } else {
            try {
                $apps = $this->client->subscribedApps($account);
                if (!$apps) {
                    $this->client->subscribeApp($account);
                    $apps = $this->client->subscribedApps($account);
                }
                $subscription = [
                    'webhook_subscribed' => count($apps) > 0,
                    'subscribed_apps' => collect($apps)->map(fn ($a) => $a['whatsapp_business_api_data']['name'] ?? $a['whatsapp_business_api_data']['id'] ?? 'app')->values()->all(),
                    'subscription_error' => null,
                ];
            } catch (WhatsAppApiException $e) {
                $subscription['subscription_error'] = $e->getMessage();
            }
        }
        $account->update($subscription + ['checked_at' => now()]);
    }
}
