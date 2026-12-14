<?php

namespace App\Services\WhatsApp;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * Graph API calls for onboarding client accounts, with an explicit token: the code exchange,
 * the client's business token, and the accounts and numbers it was given. Messages and
 * templates of a connected number go through WhatsAppClient with that account's token.
 */
class MetaGraph
{
    /**
     * Exchanges the code Embedded Signup returned (valid 5 minutes) for the client's business token.
     *
     * @throws WhatsAppApiException
     */
    public function exchangeCode(string $code): string
    {
        $json = $this->request('get', 'oauth/access_token', null, [
            'client_id' => MetaPlatform::appId(), 'client_secret' => MetaPlatform::appSecret(), 'code' => $code,
        ]);
        if (empty($json['access_token'])) {
            throw new WhatsAppApiException('Meta returned no access token for the signup code.');
        }
        return (string) $json['access_token'];
    }

    /**
     * The client's business token from Hontal's system user (when no signup code reached us,
     * e.g. the account was found through the webhook or the list of shared accounts).
     *
     * @throws WhatsAppApiException
     */
    public function businessTokenFor(string $clientBusinessId): string
    {
        $system = MetaPlatform::systemToken();
        if (!$system) {
            throw new WhatsAppApiException('Add Hontal\'s system user token first (WhatsApp onboarding → Meta app).');
        }
        $json = $this->request('post', $clientBusinessId . '/system_user_access_tokens', $system, [
            'appsecret_proof' => MetaPlatform::proof($system), 'fetch_only' => 'true',
        ], asForm: true);
        if (empty($json['access_token'])) {
            throw new WhatsAppApiException('Meta returned no business token for this client.');
        }
        return (string) $json['access_token'];
    }

    /**
     * WhatsApp Business Account IDs a token was granted (newest first), from debug_token.
     *
     * @return string[]
     * @throws WhatsAppApiException
     */
    public function grantedWabaIds(string $token): array
    {
        $system = MetaPlatform::systemToken();
        $auth = $system ?: (MetaPlatform::appId() . '|' . MetaPlatform::appSecret());
        $json = $this->request('get', 'debug_token', $auth, ['input_token' => $token]);
        foreach ($json['data']['granular_scopes'] ?? [] as $scope) {
            if (($scope['scope'] ?? null) === 'whatsapp_business_management') {
                return array_values(array_map('strval', $scope['target_ids'] ?? []));
            }
        }
        return [];
    }

    /**
     * Accounts clients shared with Hontal's business portfolio.
     *
     * @return array<int, array{id: string, name: ?string, owner_business_id: ?string}>
     * @throws WhatsAppApiException
     */
    public function sharedAccounts(): array
    {
        $system = MetaPlatform::systemToken();
        $business = MetaPlatform::businessId();
        if (!$system || !$business) {
            throw new WhatsAppApiException('Add Hontal\'s business portfolio ID and system user token first.');
        }
        $all = [];
        $after = null;
        for ($page = 0; $page < 10; $page++) {
            $json = $this->request('get', $business . '/client_whatsapp_business_accounts', $system, array_filter([
                'fields' => 'id,name,owner_business_info', 'limit' => 100, 'after' => $after,
                'appsecret_proof' => MetaPlatform::proof($system),
            ]));
            foreach ($json['data'] ?? [] as $w) {
                $all[] = ['id' => (string) $w['id'], 'name' => $w['name'] ?? null, 'owner_business_id' => isset($w['owner_business_info']['id']) ? (string) $w['owner_business_info']['id'] : null];
            }
            $after = $json['paging']['cursors']['after'] ?? null;
            if (!$after || empty($json['paging']['next'])) {
                break;
            }
        }
        return $all;
    }

    /** @throws WhatsAppApiException */
    public function waba(string $wabaId, string $token): array
    {
        return $this->request('get', $wabaId, $token, ['fields' => 'id,name,owner_business_info']);
    }

    /**
     * The numbers of a WhatsApp Business Account, each with its coexistence and platform details.
     *
     * @throws WhatsAppApiException
     */
    public function phoneNumbers(string $wabaId, string $token): array
    {
        $json = $this->request('get', $wabaId . '/phone_numbers', $token, [
            'fields' => 'id,display_phone_number,verified_name,quality_rating,platform_type,status,code_verification_status',
        ]);
        $numbers = [];
        foreach ($json['data'] ?? [] as $n) {
            $row = [
                'id' => (string) $n['id'], 'display_phone_number' => $n['display_phone_number'] ?? null, 'verified_name' => $n['verified_name'] ?? null,
                'quality_rating' => $n['quality_rating'] ?? null, 'platform_type' => $n['platform_type'] ?? null, 'status' => $n['status'] ?? null,
                'is_on_biz_app' => null,
            ];
            try {
                $details = $this->request('get', $row['id'], $token, ['fields' => 'is_on_biz_app,platform_type,status']);
                $row['is_on_biz_app'] = isset($details['is_on_biz_app']) ? (bool) $details['is_on_biz_app'] : null;
                $row['platform_type'] = $details['platform_type'] ?? $row['platform_type'];
                $row['status'] = $details['status'] ?? $row['status'];
            } catch (WhatsAppApiException) {
                // optional details
            }
            $numbers[] = $row;
        }
        return $numbers;
    }

    /** @throws WhatsAppApiException */
    private function request(string $method, string $path, ?string $token, array $data = [], bool $asForm = false): array
    {
        $url = rtrim(config('whatsapp.graph_url'), '/') . '/' . config('whatsapp.graph_version') . '/' . $path;
        $http = Http::acceptJson()->timeout(config('whatsapp.timeout', 15));
        if ($token) {
            $http = $http->withToken($token);
        }
        if ($asForm) {
            $http = $http->asForm();
        }
        try {
            $response = $method === 'get' ? $http->get($url, $data) : $http->post($url, $data);
        } catch (ConnectionException) {
            // Not the exception's text: it holds the URL, and with it the secret or token in the query
            throw new WhatsAppApiException('Could not reach Meta (network error or timeout). Try again.', null, 0, true);
        }
        if ($response->failed()) {
            throw WhatsAppApiException::fromResponse($response->status(), $response->json());
        }
        return $response->json() ?? [];
    }
}
