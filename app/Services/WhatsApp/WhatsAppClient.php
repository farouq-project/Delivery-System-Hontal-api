<?php

namespace App\Services\WhatsApp;

use App\Models\WaAccount;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;

/**
 * WhatsApp Business Platform — Cloud API (graph.facebook.com). Official API only.
 */
class WhatsAppClient
{
    /** Template message body for /{phone-number-id}/messages */
    public static function templatePayload(string $to, string $name, string $language, array $components = []): array
    {
        $template = ['name' => $name, 'language' => ['code' => $language]];
        if ($components) {
            $template['components'] = $components;
        }
        return ['messaging_product' => 'whatsapp', 'recipient_type' => 'individual', 'to' => $to, 'type' => 'template', 'template' => $template];
    }

    /** Free-form text — only inside the 24-hour customer service window */
    public static function textPayload(string $to, string $body, bool $previewUrl = false): array
    {
        return ['messaging_product' => 'whatsapp', 'recipient_type' => 'individual', 'to' => $to, 'type' => 'text',
                'text' => ['preview_url' => $previewUrl, 'body' => $body]];
    }

    /** Text with up to 3 reply buttons ([id => title], titles at most 20 characters) — inside the 24-hour window */
    public static function buttonsPayload(string $to, string $body, array $buttons): array
    {
        $list = [];
        foreach (array_slice($buttons, 0, 3, true) as $id => $title) {
            $list[] = ['type' => 'reply', 'reply' => ['id' => (string) $id, 'title' => mb_substr($title, 0, 20)]];
        }
        return ['messaging_product' => 'whatsapp', 'recipient_type' => 'individual', 'to' => $to, 'type' => 'interactive',
                'interactive' => ['type' => 'button', 'body' => ['text' => mb_substr($body, 0, 1024)], 'action' => ['buttons' => $list]]];
    }

    /** Asks the customer to share a location, with WhatsApp's own "Send location" button */
    public static function locationRequestPayload(string $to, string $body): array
    {
        return ['messaging_product' => 'whatsapp', 'recipient_type' => 'individual', 'to' => $to, 'type' => 'interactive',
                'interactive' => ['type' => 'location_request_message', 'body' => ['text' => mb_substr($body, 0, 1024)], 'action' => ['name' => 'send_location']]];
    }

    /** A map pin */
    public static function locationPayload(string $to, float $latitude, float $longitude, ?string $name = null, ?string $address = null): array
    {
        return ['messaging_product' => 'whatsapp', 'recipient_type' => 'individual', 'to' => $to, 'type' => 'location',
                'location' => array_filter(['latitude' => $latitude, 'longitude' => $longitude, 'name' => $name, 'address' => $address], fn ($v) => $v !== null)];
    }

    /**
     * Marks the customer's message as read and shows "typing…" in their chat until the next
     * message is sent (at most about 25 seconds).
     *
     * @throws WhatsAppApiException
     */
    public function typing(WaAccount $account, string $wamid): bool
    {
        $json = $this->call(fn (PendingRequest $http) => $http->post($this->url($account->phone_number_id . '/messages'), [
            'messaging_product' => 'whatsapp', 'status' => 'read', 'message_id' => $wamid, 'typing_indicator' => ['type' => 'text'],
        ]), $account);
        return (bool) ($json['success'] ?? false);
    }

    /**
     * Downloads a media file the customer sent (its URL is valid for a few minutes).
     *
     * @return array{body: string, mime: string}
     * @throws WhatsAppApiException
     */
    public function downloadMedia(WaAccount $account, string $mediaId): array
    {
        $meta = $this->call(fn (PendingRequest $http) => $http->get($this->url($mediaId)), $account);
        if (empty($meta['url'])) {
            throw new WhatsAppApiException('WhatsApp returned no media URL.');
        }
        try {
            $file = Http::withToken($account->access_token)->timeout(config('whatsapp.timeout', 15) * 2)->get($meta['url']);
        } catch (ConnectionException $e) {
            throw new WhatsAppApiException('Could not download the media: ' . $e->getMessage(), null, 0, true);
        }
        if ($file->failed()) {
            throw WhatsAppApiException::fromResponse($file->status(), $file->json());
        }
        return ['body' => $file->body(), 'mime' => (string) ($meta['mime_type'] ?? $file->header('Content-Type'))];
    }

    public function sendTemplate(WaAccount $account, string $to, string $name, string $language, array $components = []): array
    {
        return $this->send($account, self::templatePayload($to, $name, $language, $components));
    }

    public function sendText(WaAccount $account, string $to, string $body, bool $previewUrl = false): array
    {
        return $this->send($account, self::textPayload($to, $body, $previewUrl));
    }

    /**
     * Sends a prepared message body. Returns ['wamid' => …, 'wa_id' => …].
     *
     * @throws WhatsAppApiException
     */
    public function send(WaAccount $account, array $payload): array
    {
        $json = $this->call(fn (PendingRequest $http) => $http->post($this->url($account->phone_number_id . '/messages'), $payload), $account);

        $wamid = $json['messages'][0]['id'] ?? null;
        if (!$wamid) {
            throw new WhatsAppApiException('WhatsApp did not return a message id.', null, 200, false);
        }
        return ['wamid' => $wamid, 'wa_id' => $json['contacts'][0]['wa_id'] ?? null];
    }

    /** Checks the number and token: display number, verified name, quality rating */
    public function phoneNumber(WaAccount $account): array
    {
        return $this->call(fn (PendingRequest $http) => $http->get($this->url($account->phone_number_id), [
            'fields' => 'display_phone_number,verified_name,quality_rating',
        ]), $account);
    }

    /** Coexistence and platform details (is_on_biz_app, platform_type, status), asked apart so a missing field cannot fail the connection check. */
    public function phoneNumberDetails(WaAccount $account): array
    {
        return $this->call(fn (PendingRequest $http) => $http->get($this->url($account->phone_number_id), [
            'fields' => 'is_on_biz_app,platform_type,status',
        ]), $account);
    }

    /** What Meta says about the number: status (CONNECTED, FLAGGED, BANNED …), display-name decision, quality, message limit */
    public function metaNumber(WaAccount $account): array
    {
        return $this->call(fn (PendingRequest $http) => $http->get($this->url($account->phone_number_id), [
            'fields' => 'status,name_status,quality_rating,messaging_limit_tier',
        ]), $account);
    }

    /** What blocks or limits sending, per number, account, business and app (asked apart: a newer field) */
    public function metaHealth(WaAccount $account): ?array
    {
        return $this->call(fn (PendingRequest $http) => $http->get($this->url($account->phone_number_id), [
            'fields' => 'health_status',
        ]), $account)['health_status'] ?? null;
    }

    /** Meta's review of the WhatsApp Business Account: APPROVED, PENDING or REJECTED */
    public function metaReview(WaAccount $account): ?string
    {
        return $this->call(fn (PendingRequest $http) => $http->get($this->url((string) $account->waba_id), [
            'fields' => 'account_review_status',
        ]), $account)['account_review_status'] ?? null;
    }

    /** Apps subscribed to the WhatsApp Business Account's webhooks; without one, nothing inbound arrives. */
    public function subscribedApps(WaAccount $account): array
    {
        return $this->call(fn (PendingRequest $http) => $http->get($this->url($account->waba_id . '/subscribed_apps')), $account)['data'] ?? [];
    }

    /** Subscribes the app that owns the access token to the WhatsApp Business Account's webhooks. */
    public function subscribeApp(WaAccount $account): bool
    {
        return (bool) ($this->call(fn (PendingRequest $http) => $http->post($this->url($account->waba_id . '/subscribed_apps')), $account)['success'] ?? false);
    }

    /**
     * Registers the number for Cloud API with a 6-digit two-step verification PIN. Not for a
     * number that is also in the WhatsApp Business app (coexistence): that one is registered already.
     */
    public function register(WaAccount $account, string $pin): bool
    {
        return (bool) ($this->call(fn (PendingRequest $http) => $http->post($this->url($account->phone_number_id . '/register'), [
            'messaging_product' => 'whatsapp', 'pin' => $pin,
        ]), $account)['success'] ?? false);
    }

    /**
     * Coexistence: asks WhatsApp to send the business app's contacts (smb_app_state_sync) or
     * its chat history (history) as webhooks. Allowed once each, within 24 hours of onboarding.
     */
    public function smbAppData(WaAccount $account, string $syncType): ?string
    {
        $json = $this->call(fn (PendingRequest $http) => $http->post($this->url($account->phone_number_id . '/smb_app_data'), [
            'messaging_product' => 'whatsapp', 'sync_type' => $syncType,
        ]), $account);
        return isset($json['request_id']) ? (string) $json['request_id'] : null;
    }

    /**
     * Submits a template for review. Returns Meta's id, status (PENDING, APPROVED …) and category.
     *
     * @throws WhatsAppApiException
     */
    public function createTemplate(WaAccount $account, array $template): array
    {
        if (!$account->waba_id) {
            throw new WhatsAppApiException('Add the WhatsApp Business Account ID first.');
        }
        return $this->call(fn (PendingRequest $http) => $http->post($this->url($account->waba_id . '/message_templates'), $template), $account);
    }

    /** Message templates of the WhatsApp Business account (first 5 pages of 100) */
    public function templates(WaAccount $account): array
    {
        if (!$account->waba_id) {
            throw new WhatsAppApiException('Add the WhatsApp Business Account ID to sync templates.');
        }
        $all = [];
        $after = null;
        for ($page = 0; $page < 5; $page++) {
            $json = $this->call(fn (PendingRequest $http) => $http->get($this->url($account->waba_id . '/message_templates'), array_filter([
                'fields' => 'id,name,language,status,category,components,rejected_reason',
                'limit'  => 100,
                'after'  => $after,
            ])), $account);
            array_push($all, ...($json['data'] ?? []));
            $after = $json['paging']['cursors']['after'] ?? null;
            if (!$after || empty($json['paging']['next'])) {
                break;
            }
        }
        return $all;
    }

    private function url(string $path): string
    {
        return rtrim(config('whatsapp.graph_url'), '/') . '/' . config('whatsapp.graph_version') . '/' . $path;
    }

    private function call(callable $request, WaAccount $account): array
    {
        if (!$account->access_token) {
            throw new WhatsAppApiException('No access token for this WhatsApp number.');
        }
        try {
            $response = $request(Http::withToken($account->access_token)->acceptJson()->timeout(config('whatsapp.timeout', 15)));
        } catch (ConnectionException $e) {
            throw new WhatsAppApiException('Could not reach WhatsApp: ' . $e->getMessage(), null, 0, true);
        }
        if ($response->failed()) {
            throw WhatsAppApiException::fromResponse($response->status(), $response->json());
        }
        return $response->json() ?? [];
    }
}
