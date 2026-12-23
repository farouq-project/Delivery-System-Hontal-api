<?php

namespace App\Services\WhatsApp;

use App\Models\Merchant;
use App\Models\Scopes\MerchantScope;
use App\Models\User;
use App\Models\WaAccount;
use App\Models\WaContact;
use App\Models\WaHistoryMessage;
use App\Models\WaOnboarding;
use App\Jobs\DownloadWhatsAppMedia;
use App\Services\ChatData\ChatText;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Client onboarding through Embedded Signup (Hontal as Tech Provider).
 *
 * 1. Detect: the signup page sends us the session event and the code (exchanged at once — it
 *    lives 5 minutes — for the client's business token); the account_update webhook
 *    (PARTNER_ADDED) and Meta's list of shared accounts find the rest.
 * 2. A Hontal admin attaches the account and one of its numbers to a merchant: our app is
 *    subscribed to the account's webhooks, the number is registered unless it is also in the
 *    WhatsApp Business app (coexistence), and the usual connection check runs.
 * 3. Optional, coexistence only: contacts and up to 180 days of chats, once, within 24 hours.
 *
 * Every call on a client's account uses that client's business token (scoped to its own assets);
 * Hontal's system user token only fetches a business token when no signup code reached us and
 * lists the shared accounts.
 */
class EmbeddedSignup
{
    /** How the account's error starts after Meta ended the connection (ACCOUNT_OFFBOARDED, PARTNER_REMOVED …) */
    public const ENDED = 'The WhatsApp connection ended in Meta';

    public const FINISH_EVENTS = ['FINISH', 'FINISH_WHATSAPP_BUSINESS_APP_ONBOARDING', 'FINISH_ONLY_WABA'];

    /** History webhook error: the business chose not to share its chats */
    private const HISTORY_DECLINED = 2593109;

    public function __construct(
        private readonly MetaGraph $graph,
        private readonly WhatsAppClient $client,
        private readonly ConnectionCheck $check,
    ) {}

    // ── 1. Detect ────────────────────────────────────────────────────────────────────

    /**
     * The signup finished in a merchant owner's or Hontal admin's browser.
     *
     * @throws WhatsAppApiException
     */
    public function complete(User $user, string $event, array $data, ?string $code): WaOnboarding
    {
        $token = $code ? $this->graph->exchangeCode($code) : null;

        $wabaId = (string) ($data['waba_id'] ?? ($data['messaging_account_ids'][0] ?? '') ?: '');
        $granted = [];
        if ($token) {
            try {
                $granted = $this->graph->grantedWabaIds($token);
            } catch (WhatsAppApiException) {
                // debug_token unavailable: the account ID from the signup page stands, checked when attached
            }
            if ($granted && $wabaId !== '' && !in_array($wabaId, $granted, true)) {
                throw new WhatsAppApiException('The WhatsApp account from the signup does not match the access Meta granted. Start the signup again.');
            }
            $wabaId = $wabaId !== '' ? $wabaId : ($granted[0] ?? '');
        }
        if (!preg_match('/^\d{5,30}$/', $wabaId)) {
            throw new WhatsAppApiException('No WhatsApp Business Account came back from the signup. Start it again, and click Finish at the end.');
        }

        $onboarding = WaOnboarding::firstOrNew(['waba_id' => $wabaId]);
        $onboarding->source ??= 'embedded_signup';
        if (!$onboarding->exists || in_array($onboarding->status, ['removed', 'ignored'], true)) {
            $onboarding->status = 'detected';
            $onboarding->onboarded_at = now();
        }
        $onboarding->onboarded_at ??= now();
        $onboarding->owner_business_id = $this->id($data['business_id'] ?? null) ?? $onboarding->owner_business_id;
        $onboarding->phone_number_id = $this->id($data['phone_number_id'] ?? null) ?? $onboarding->phone_number_id;
        if ($event === 'FINISH_WHATSAPP_BUSINESS_APP_ONBOARDING' || ($data['is_on_biz_app'] ?? null) === true) {
            $onboarding->is_on_biz_app = true;
        }
        if ($token) {
            $onboarding->business_token = $token;
            $onboarding->token_source = 'code';
        }
        $onboarding->requested_by = $user->id;
        if ($user->merchant_id && !$user->isSuperAdmin()) {
            $onboarding->requested_for_merchant_id = $user->merchant_id;
        }
        $onboarding->last_event = $event;
        $onboarding->last_error = null;
        $onboarding->payload = ['event' => $event, 'data' => array_intersect_key($data, array_flip([
            'waba_id', 'phone_number_id', 'business_id', 'messaging_account_ids', 'is_on_biz_app', 'waba_ids',
        ]))];
        $onboarding->save();

        if ($token) {
            $this->refresh($onboarding, quiet: true);
        }
        return $onboarding->fresh();
    }

    /**
     * account_update webhook. PARTNER_ADDED (and PARTNER_APP_INSTALLED) means a client finished
     * the signup or shared an account; PARTNER_REMOVED / PARTNER_APP_UNINSTALLED and
     * ACCOUNT_OFFBOARDED mean the connection ended.
     */
    public function recordWebhook(string $entryId, array $value): ?WaOnboarding
    {
        $event = (string) ($value['event'] ?? '');
        $wabaId = $this->id($value['waba_info']['waba_id'] ?? null);
        $owner = $this->id($value['waba_info']['owner_business_id'] ?? null);
        $payload = array_intersect_key($value, array_flip(['event', 'waba_info', 'disconnection_info', 'ban_info', 'violation_info', 'restriction_info', 'lock_info']));

        if (in_array($event, ['PARTNER_ADDED', 'PARTNER_APP_INSTALLED'], true) && $wabaId) {
            $onboarding = WaOnboarding::firstOrNew(['waba_id' => $wabaId]);
            $onboarding->source ??= 'webhook';
            if (!$onboarding->exists || in_array($onboarding->status, ['removed', 'ignored'], true)) {
                // new, or shared again after it ended: an admin attaches it (again)
                $onboarding->status = 'detected';
                $onboarding->onboarded_at = now();
                $onboarding->removed_reason = null;
            }
            $onboarding->onboarded_at ??= now();
            $onboarding->owner_business_id = $owner ?? $onboarding->owner_business_id;
            $onboarding->last_event = $event;
            $onboarding->payload = $payload;
            $onboarding->save();
            return $onboarding;
        }

        // ACCOUNT_OFFBOARDED / ACCOUNT_RECONNECTED name the account in the entry, the others in waba_info
        $wabaId ??= $this->id($entryId);
        $onboarding = $wabaId ? WaOnboarding::where('waba_id', $wabaId)->first() : null;
        if ($onboarding) {
            $onboarding->last_event = $event ?: $onboarding->last_event;
            $onboarding->payload = $payload;

            if (in_array($event, ['PARTNER_REMOVED', 'PARTNER_APP_UNINSTALLED', 'ACCOUNT_OFFBOARDED'], true)) {
                $reason = (string) ($value['disconnection_info']['reason'] ?? $event);
                $onboarding->status = 'removed';
                $onboarding->removed_reason = mb_substr($reason, 0, 60);
                if ($account = $this->accountOf($onboarding)) {
                    $account->update(['status' => 'error', 'last_error' => self::ENDED . " ({$reason}). Meta may reconnect it; otherwise connect the number again with “Hubungkan WhatsApp”."]);
                }
            }
            if ($event === 'ACCOUNT_RECONNECTED') {
                $this->reattach($onboarding);
            }
            $onboarding->save();
        }
        // Violations, restrictions, disabled / reinstated, reconnected: kept, shown and alerted (also for manual connections)
        if ($wabaId) {
            try {
                app(MetaStatus::class)->accountUpdate($wabaId, $value, $onboarding);
            } catch (\Throwable $e) {
                report($e);
            }
        }
        return $onboarding;
    }

    /**
     * Meta's list of accounts shared with Hontal's business: adds the ones not known yet.
     *
     * @throws WhatsAppApiException
     */
    public function discover(): int
    {
        $added = 0;
        foreach ($this->graph->sharedAccounts() as $w) {
            $onboarding = WaOnboarding::firstOrNew(['waba_id' => $w['id']]);
            if (!$onboarding->exists) {
                $existing = WaAccount::withoutGlobalScope(MerchantScope::class)->where('waba_id', $w['id'])->latest('id')->first();
                $onboarding->fill([
                    'source' => 'api', 'status' => $existing ? 'attached' : 'detected',
                    'merchant_id' => $existing?->merchant_id, 'wa_account_id' => $existing?->id,
                    'phone_number_id' => $existing?->phone_number_id,
                ]);
                $added++;
            }
            $onboarding->waba_name = $w['name'] ?? $onboarding->waba_name;
            $onboarding->owner_business_id = $w['owner_business_id'] ?? $onboarding->owner_business_id;
            $onboarding->save();
        }
        return $added;
    }

    /**
     * Fetches the account's name and numbers (with coexistence and platform details). Gets the
     * client's business token through Hontal's system user when no signup code reached us.
     *
     * @throws WhatsAppApiException
     */
    public function refresh(WaOnboarding $onboarding, bool $quiet = false): WaOnboarding
    {
        try {
            $token = $this->token($onboarding);
            try {
                $waba = $this->graph->waba($onboarding->waba_id, $token);
                $onboarding->waba_name = $waba['name'] ?? $onboarding->waba_name;
                $onboarding->owner_business_id ??= $this->id($waba['owner_business_info']['id'] ?? null);
            } catch (WhatsAppApiException) {
                // the name is optional
            }
            $numbers = $this->graph->phoneNumbers($onboarding->waba_id, $token);
            $onboarding->phone_numbers = $numbers;
            $chosen = collect($numbers)->firstWhere('id', $onboarding->phone_number_id) ?? ($numbers[0] ?? null);
            if ($chosen) {
                $onboarding->phone_number_id = $chosen['id'];
                $onboarding->display_phone_number = $chosen['display_phone_number'];
                $onboarding->verified_name = $chosen['verified_name'];
                $onboarding->platform_type = $chosen['platform_type'];
                $onboarding->number_status = $chosen['status'];
                if ($chosen['is_on_biz_app'] !== null) {
                    $onboarding->is_on_biz_app = $chosen['is_on_biz_app'];
                }
            }
            $onboarding->last_error = null;
            // Meta ended the connection earlier and the number works again: attached as before
            if ($onboarding->status === 'removed' && strtoupper((string) ($chosen['status'] ?? '')) === 'CONNECTED') {
                $this->reattach($onboarding);
            }
            $onboarding->save();
        } catch (WhatsAppApiException $e) {
            $onboarding->update(['last_error' => $e->getMessage()]);
            if (!$quiet) {
                throw $e;
            }
        }
        return $onboarding;
    }

    // ── 2. Attach ────────────────────────────────────────────────────────────────────

    /**
     * Connects the account's number to a merchant: subscribes Hontal's app to the account's
     * webhooks, registers the number unless it is also in the WhatsApp Business app, and runs
     * the connection check. A merchant with another connected number keeps it unless $replace.
     *
     * @throws WhatsAppApiException
     */
    public function attach(WaOnboarding $onboarding, Merchant $merchant, User $admin, ?string $phoneNumberId = null, ?string $pin = null, bool $replace = false): WaAccount
    {
        if ($onboarding->status === 'attached' && $onboarding->merchant_id && (int) $onboarding->merchant_id !== (int) $merchant->id) {
            throw new WhatsAppApiException('This WhatsApp account is already attached to another merchant.');
        }
        $this->refresh($onboarding);
        $token = $this->token($onboarding);

        $phoneNumberId = $phoneNumberId ?: $onboarding->phone_number_id;
        $number = collect($onboarding->phone_numbers ?? [])->firstWhere('id', $phoneNumberId);
        if (!$number) {
            throw new WhatsAppApiException('Choose one of this WhatsApp account\'s numbers.');
        }

        $elsewhere = WaAccount::withoutGlobalScope(MerchantScope::class)->where('phone_number_id', $phoneNumberId)
            ->where('merchant_id', '<>', $merchant->id)->exists();
        if ($elsewhere) {
            throw new WhatsAppApiException('This WhatsApp number is already connected to another business.');
        }
        $current = WaAccount::activeFor($merchant->id);
        if ($current && $current->phone_number_id !== $phoneNumberId && !$replace) {
            throw new WhatsAppApiException("This merchant already has a connected number ({$current->display_phone_number}). Tick “Replace the current number” to switch.");
        }

        $coexistence = ($number['is_on_biz_app'] ?? null) === true;
        $account = WaAccount::withoutGlobalScope(MerchantScope::class)->where('merchant_id', $merchant->id)
            ->where('phone_number_id', $phoneNumberId)->first()
            ?? new WaAccount(['merchant_id' => $merchant->id, 'phone_number_id' => $phoneNumberId]);
        $account->fill([
            'connection_type' => 'embedded_signup', 'waba_id' => $onboarding->waba_id, 'access_token' => $token,
            'app_secret' => null, // webhooks are signed with Hontal's app secret
            'display_phone_number' => $number['display_phone_number'], 'verified_name' => $number['verified_name'],
        ]);
        $account->status = $account->exists ? $account->status : 'pending';

        // Coexistence numbers are registered already; others need Cloud API registration with a two-step PIN
        if (!$coexistence && ($number['platform_type'] ?? null) !== 'CLOUD_API') {
            if (!preg_match('/^\d{6}$/', (string) $pin)) {
                throw new WhatsAppApiException('This number still has to be registered for Cloud API: enter a 6-digit two-step verification PIN.');
            }
            $this->client->register($account, (string) $pin);
        }
        // Always subscribe Hontal's app, even when another app is subscribed already
        $this->client->subscribeApp($account);

        DB::transaction(function () use ($account, $current, $replace, $phoneNumberId) {
            if ($current && $replace && $current->phone_number_id !== $phoneNumberId) {
                $current->update(['status' => 'disconnected', 'access_token' => null, 'last_error' => null]);
            }
            $account->save();
        });
        $this->check->run($account);

        $onboarding->update([
            'status' => 'attached', 'merchant_id' => $merchant->id, 'wa_account_id' => $account->id, 'phone_number_id' => $phoneNumberId,
            'attached_by' => $admin->id, 'attached_at' => now(), 'is_on_biz_app' => $account->is_on_biz_app ?? $onboarding->is_on_biz_app,
            'platform_type' => $account->platform_type ?? $onboarding->platform_type, 'number_status' => $account->number_status ?? $onboarding->number_status,
            'last_error' => $account->status === 'active' ? null : $account->last_error,
        ]);
        return $account->fresh();
    }

    /** What is done and what is left for an attached account */
    public function checklist(WaOnboarding $onboarding): array
    {
        $account = $this->accountOf($onboarding);
        $templates = $account ? \App\Models\WaTemplate::withoutGlobalScope(MerchantScope::class)->where('merchant_id', $account->merchant_id)
            ->whereIn('name', array_keys(HontalTemplates::STANDARD))->pluck('meta_status', 'name') : collect();
        $approved = $templates->filter(fn ($s) => $s === 'APPROVED')->count();
        $deadline = $onboarding->syncDeadline();

        $items = [
            ['key' => 'token', 'ok' => (bool) $onboarding->business_token, 'label' => 'Business token',
             'detail' => $onboarding->business_token ? ($onboarding->token_source === 'code' ? 'From the signup.' : 'From Hontal\'s system user.') : 'Missing: click Refresh (needs Hontal\'s system user token).'],
            ['key' => 'attached', 'ok' => $onboarding->status === 'attached', 'label' => 'Attached to a merchant',
             'detail' => $onboarding->merchant?->company_name ?? 'Not yet.'],
            ['key' => 'subscribed', 'ok' => $account?->webhook_subscribed, 'label' => 'Hontal subscribed to the account\'s webhooks',
             'detail' => $account?->webhook_subscribed ? implode(', ', $account->subscribed_apps ?? []) : ($account?->subscription_error ?? 'Done when attached.')],
            ['key' => 'number', 'ok' => $account ? $account->status === 'active' : null, 'label' => 'Number works with Cloud API',
             'detail' => $account ? trim(($account->number_status ?? '') . ' ' . ($account->platform_type ?? '') . ($account->last_error ? ' — ' . $account->last_error : '')) : 'Done when attached.'],
            ['key' => 'coexistence', 'ok' => $onboarding->is_on_biz_app === null ? null : true, 'label' => 'WhatsApp Business app',
             'detail' => $onboarding->is_on_biz_app ? 'Also in the WhatsApp Business app (coexistence): not registered again; replies from the app arrive as smb_message_echoes.'
                 : ($onboarding->is_on_biz_app === false ? 'Cloud API only.' : 'Unknown until refreshed.')],
            ['key' => 'webhook', 'ok' => $account?->last_webhook_at ? true : null, 'label' => 'Webhook receiving',
             'detail' => $account?->last_webhook_at ? 'Last event ' . $account->last_webhook_at->format('Y-m-d H:i') . ' WIB.' : 'Send a WhatsApp message to the number to check.'],
            ['key' => 'templates', 'ok' => $templates->isEmpty() ? null : $approved === count(HontalTemplates::STANDARD), 'label' => 'Hontal templates',
             'detail' => $templates->isEmpty() ? 'Not copied yet.' : "{$approved} of " . count(HontalTemplates::STANDARD) . ' approved.'],
            ['key' => 'payment', 'ok' => null, 'label' => 'Payment method (client)',
             'detail' => 'The client adds a payment method in WhatsApp Manager → Overview (needed for paid template messages).'],
        ];
        if ($onboarding->is_on_biz_app) {
            $synced = $onboarding->contacts_sync_at && $onboarding->history_sync_at;
            $items[] = ['key' => 'sync', 'ok' => $synced ? true : null, 'label' => 'Contacts and chat history (optional)',
                        'detail' => $synced ? 'Requested ' . $onboarding->history_sync_at->format('Y-m-d H:i') . ($onboarding->history_declined ? ' — the client did not share chat history.' : '.')
                            : ($deadline && $deadline->isFuture() ? 'Possible once, until ' . $deadline->format('Y-m-d H:i') . ' WIB.' : 'The 24-hour window has passed.')];
        }
        return $items;
    }

    // ── 3. Coexistence sync (optional) ───────────────────────────────────────────────

    /** @throws WhatsAppApiException */
    public function syncCoexistence(WaOnboarding $onboarding): WaOnboarding
    {
        if (!$onboarding->canSync()) {
            throw new WhatsAppApiException($onboarding->is_on_biz_app !== true
                ? 'Only for a number that is also in the WhatsApp Business app.'
                : 'Not possible any more: attach first, and it works once within 24 hours of the signup.');
        }
        $account = $this->accountOf($onboarding);
        if (!$onboarding->contacts_sync_at) {
            $id = $this->client->smbAppData($account, 'smb_app_state_sync');
            $onboarding->update(['contacts_sync_at' => now(), 'contacts_sync_request_id' => $id]);
        }
        if (!$onboarding->history_sync_at) {
            $id = $this->client->smbAppData($account, 'history');
            $onboarding->update(['history_sync_at' => now(), 'history_sync_request_id' => $id, 'history_progress' => 0]);
        }
        return $onboarding->fresh();
    }

    /** history webhook: chats from before the connection, stored apart from live messages — only after Hontal asked for them */
    public function storeHistory(WaAccount $account, array $value): int
    {
        $onboarding = WaOnboarding::where('wa_account_id', $account->id)->whereNotNull('history_sync_at')->first();
        if (!$onboarding) {
            return 0;
        }
        $business = preg_replace('/\D+/', '', (string) ($value['metadata']['display_phone_number'] ?? $account->display_phone_number));
        $stored = 0;
        foreach ($value['history'] ?? [] as $chunk) {
            foreach ($chunk['errors'] ?? [] as $error) {
                if ((int) ($error['code'] ?? 0) === self::HISTORY_DECLINED) {
                    $onboarding->update(['history_declined' => true, 'history_progress' => 100]);
                }
            }
            $progress = $chunk['metadata']['progress'] ?? null;
            $phase = $chunk['metadata']['phase'] ?? null;
            $rows = [];
            $media = [];
            foreach ($chunk['threads'] ?? [] as $thread) {
                $waId = preg_replace('/\D+/', '', (string) ($thread['id'] ?? ''));
                foreach ($thread['messages'] ?? [] as $m) {
                    if (empty($m['id'])) {
                        continue;
                    }
                    $type = (string) ($m['type'] ?? 'unknown');
                    $from = preg_replace('/\D+/', '', (string) ($m['from'] ?? ''));
                    $mediaId = ChatText::mediaId($type, $m);
                    if ($mediaId) {
                        $media[] = (string) $m['id'];
                    }
                    $rows[] = [
                        'merchant_id' => $account->merchant_id, 'wa_account_id' => $account->id, 'wa_id' => mb_substr($waId ?: $from, 0, 40),
                        'wamid' => mb_substr((string) $m['id'], 0, 191), 'direction' => $from !== '' && $from === $business ? 'outbound' : 'inbound',
                        'type' => mb_substr($type, 0, 30), 'body' => $m['text']['body'] ?? $m[$type]['caption'] ?? "[{$type}]",
                        'status' => isset($m['history_context']['status']) ? mb_substr((string) $m['history_context']['status'], 0, 20) : null,
                        'sent_at' => is_numeric($m['timestamp'] ?? null) ? Carbon::createFromTimestamp((int) $m['timestamp'])->setTimezone(config('app.timezone')) : null,
                        'phase' => is_numeric($phase) ? (int) $phase : null, 'created_at' => now(), 'updated_at' => now(),
                        // The original message (location, contacts, file name …) and, for a file, a copy to fetch
                        'payload' => json_encode($m, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), 'media_status' => $mediaId ? 'pending' : null,
                    ];
                }
            }
            foreach (array_chunk($rows, 500) as $part) {
                $stored += WaHistoryMessage::insertOrIgnore($part);
            }
            // Meta sends files only for the last 14 days of history and its links expire: copy them now
            foreach (array_chunk($media, 500) as $part) {
                WaHistoryMessage::withoutGlobalScope(MerchantScope::class)->whereIn('wamid', $part)->where('media_status', 'pending')->pluck('id')
                    ->each(function ($id) {
                        try {
                            DownloadWhatsAppMedia::dispatch((int) $id, 'history');
                        } catch (\Throwable $e) {
                            report($e); // the message is stored either way
                        }
                    });
            }
            if (is_numeric($progress)) {
                $onboarding->update(['history_progress' => max((int) $onboarding->history_progress, min(100, (int) $progress))]);
            }
        }
        return $stored;
    }

    /** smb_app_state_sync webhook: the business app's contacts (added, edited or removed) — only after Hontal asked for them */
    public function storeContacts(WaAccount $account, array $value): int
    {
        if (!WaOnboarding::where('wa_account_id', $account->id)->whereNotNull('contacts_sync_at')->exists()) {
            return 0;
        }
        $count = 0;
        foreach ($value['state_sync'] ?? [] as $item) {
            if (($item['type'] ?? null) !== 'contact') {
                continue;
            }
            $waId = preg_replace('/\D+/', '', (string) ($item['contact']['phone_number'] ?? ''));
            if ($waId === '') {
                continue; // only a business-scoped user ID: nothing to match a chat with
            }
            $contact = WaContact::withoutGlobalScope(MerchantScope::class)->firstOrNew(['wa_account_id' => $account->id, 'wa_id' => $waId]);
            $contact->merchant_id = $account->merchant_id;
            if (($item['action'] ?? 'add') === 'remove') {
                $contact->removed_at = now();
            } else {
                $contact->full_name = isset($item['contact']['full_name']) ? mb_substr((string) $item['contact']['full_name'], 0, 255) : $contact->full_name;
                $contact->first_name = isset($item['contact']['first_name']) ? mb_substr((string) $item['contact']['first_name'], 0, 255) : $contact->first_name;
                $contact->removed_at = null;
            }
            $contact->save();
            $count++;
        }
        return $count;
    }

    // ── Helpers ──────────────────────────────────────────────────────────────────────

    /** @throws WhatsAppApiException */
    private function token(WaOnboarding $onboarding): string
    {
        if ($onboarding->business_token) {
            return $onboarding->business_token;
        }
        if (!$onboarding->owner_business_id) {
            throw new WhatsAppApiException('The client\'s business portfolio ID is unknown, so no business token can be fetched. Ask the client to run the signup again.');
        }
        $token = $this->graph->businessTokenFor($onboarding->owner_business_id);
        $onboarding->update(['business_token' => $token, 'token_source' => 'system_user']);
        return $token;
    }

    /**
     * Undoes the ACCOUNT_OFFBOARDED handling once Meta reconnects the account: the onboarding is
     * attached again to the merchant it had, and the account's "connection ended" error is cleared.
     * Nothing is sent to Meta and no switch changes. Saves the account; the caller saves the onboarding.
     */
    private function reattach(WaOnboarding $onboarding): void
    {
        if ($onboarding->status === 'removed' && $onboarding->merchant_id && $onboarding->wa_account_id) {
            $onboarding->status = 'attached';
            $onboarding->removed_reason = null;
        }
        $account = $this->accountOf($onboarding);
        if ($account && $account->status === 'error' && str_starts_with((string) $account->last_error, self::ENDED)) {
            $account->update(['status' => 'active', 'last_error' => null]);
        }
    }

    private function accountOf(WaOnboarding $onboarding): ?WaAccount
    {
        return $onboarding->wa_account_id
            ? WaAccount::withoutGlobalScope(MerchantScope::class)->find($onboarding->wa_account_id)
            : null;
    }

    private function id(mixed $value): ?string
    {
        $value = is_scalar($value) ? (string) $value : '';
        return preg_match('/^\d{5,30}$/', $value) ? $value : null;
    }
}
