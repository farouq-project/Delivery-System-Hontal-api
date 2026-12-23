<?php

namespace App\Services\WhatsApp;

use App\Models\AdminAlert;
use App\Models\Scopes\MerchantScope;
use App\Models\TenantWaSetting;
use App\Models\User;
use App\Models\WaAccount;
use App\Models\WaMetaEvent;
use App\Models\WaOnboarding;
use App\Services\Alerts\AdminAlerts;

/**
 * What Meta says about a connected WhatsApp number.
 * - Notices: account_update events (policy violation, restriction, disabled / reinstated,
 *   connection ended / restored) and the optional review, display-name, quality and alert
 *   webhooks are kept as wa_meta_events.
 * - check(): asks Meta for the number's status, display-name decision, quality, the account
 *   review and health_status (what blocks sending) and keeps a summary on the account.
 * Blocks and recoveries put an alert in the bell of Hontal's admins and of the merchant's admins
 * (in-app only). Nothing here changes sending; only a confirmed reconnection clears the
 * "connection ended" error Hontal set when Meta reported the account offboarded.
 */
final class MetaStatus
{
    public const LEVELS = ['ok' => 0, 'info' => 1, 'warning' => 2, 'critical' => 3];

    public const OFFBOARDED_ERROR = EmbeddedSignup::ENDED;

    /** Where a business asks Meta to review a decision */
    public const REVIEW_URL = 'https://business.facebook.com/business-support-home';

    /** Webhook fields besides account_update that carry account notices (subscribing to them is optional) */
    public const FIELDS = ['account_review_update', 'account_alerts', 'phone_number_name_update', 'phone_number_quality_update'];

    /** account_update events that are routine (the signup flow handles PARTNER_ADDED) */
    private const QUIET_EVENTS = ['PARTNER_ADDED', 'PARTNER_APP_INSTALLED', 'WEBHOOK_CONFIG_UPDATED'];

    /** health_status errors about WhatsApp calling over SIP, which Hontal does not use */
    private const IGNORED_CODES = [138024, 138025];

    public function __construct(private readonly WhatsAppClient $client) {}

    // ── Notices from Meta ───────────────────────────────────────────────────────────

    /** account_update: records the notice; ACCOUNT_RECONNECTED also restores what the offboarding notice ended */
    public function accountUpdate(string $wabaId, array $value, ?WaOnboarding $onboarding = null): ?WaMetaEvent
    {
        $event = (string) ($value['event'] ?? '');
        if ($event === '' || in_array($event, self::QUIET_EVENTS, true)) {
            return null;
        }
        $onboarding ??= WaOnboarding::where('waba_id', $wabaId)->first();
        $account = $this->accountFor($wabaId, $onboarding);
        if ($event === 'ACCOUNT_RECONNECTED') {
            $this->restore($account, $onboarding);
        }
        $recorded = $this->record($account, $onboarding, $wabaId, 'account_update', $event, self::describeAccountUpdate($value), $value);
        if ($account) {
            \App\Jobs\CheckMetaStatus::soon($account->id, force: true); // confirm with Meta what changed
        }
        return $recorded;
    }

    /** account_review_update, account_alerts, phone_number_name_update, phone_number_quality_update */
    public function field(string $field, string $wabaId, array $value): ?WaMetaEvent
    {
        $onboarding = WaOnboarding::where('waba_id', $wabaId)->first();
        $account = $this->accountFor($wabaId, $onboarding, $value['display_phone_number'] ?? null);
        $d = self::describeField($field, $value);
        if (!$d) {
            return null;
        }
        $recorded = $this->record($account, $onboarding, $wabaId, $field, $d['event'], $d, $value);
        if ($account) {
            \App\Jobs\CheckMetaStatus::soon($account->id, force: true);
        }
        return $recorded;
    }

    /** @return array{level: string, title: string, detail: ?string} */
    public static function describeAccountUpdate(array $v): array
    {
        $event = (string) ($v['event'] ?? '');
        $reason = $v['disconnection_info']['reason'] ?? null;
        return match ($event) {
            'ACCOUNT_VIOLATION' => ['level' => 'critical', 'title' => 'Meta reported a policy violation',
                'detail' => trim((isset($v['violation_info']['violation_type']) ? 'Type: ' . $v['violation_info']['violation_type'] . '. ' : '')
                    . 'Meta may restrict or disable the account. If it is wrong, request a review in Meta Business Support → Account Overview.')],
            'DISABLED_UPDATE' => self::banState($v['ban_info'] ?? []),
            'ACCOUNT_RESTRICTION' => ['level' => 'critical', 'title' => 'Meta restricted the account', 'detail' => self::restrictions($v['restriction_info'] ?? [])],
            'ACCOUNT_OFFBOARDED', 'PARTNER_REMOVED', 'PARTNER_APP_UNINSTALLED' => ['level' => 'critical', 'title' => 'The connection with Hontal ended in Meta',
                'detail' => 'Meta reported ' . ($reason ?? $event) . '. Messages stop until Meta reconnects the account or the client connects it again.'],
            'ACCOUNT_RECONNECTED' => ['level' => 'ok', 'title' => 'Meta reconnected the account', 'detail' => 'The number works with Hontal again.'],
            'ACCOUNT_DELETED' => ['level' => 'critical', 'title' => 'The WhatsApp account was deleted in Meta', 'detail' => null],
            'VERIFIED_ACCOUNT' => ['level' => 'ok', 'title' => 'Meta verified the account', 'detail' => null],
            default => ['level' => 'info', 'title' => 'Meta notice: ' . self::words($event), 'detail' => null],
        };
    }

    /** @return array{event: string, level: string, title: string, detail: ?string}|null */
    public static function describeField(string $field, array $v): ?array
    {
        switch ($field) {
            case 'account_review_update':
                $decision = strtoupper((string) ($v['decision'] ?? ''));
                return ['event' => $decision ?: 'REVIEW', 'level' => match ($decision) { 'APPROVED' => 'ok', 'REJECTED' => 'critical', default => 'info' },
                    'title' => match ($decision) { 'APPROVED' => 'Meta approved the account review', 'REJECTED' => 'Meta rejected the account review', default => 'Meta is reviewing the account' },
                    'detail' => $decision === 'REJECTED' ? 'Request a review in Meta Business Support → Account Overview if the decision is wrong.' : null];
            case 'phone_number_name_update':
                $decision = strtoupper((string) ($v['decision'] ?? ''));
                $name = $v['requested_verified_name'] ?? null;
                return ['event' => $decision ?: 'NAME', 'level' => match ($decision) { 'APPROVED' => 'ok', 'REJECTED', 'DECLINED' => 'warning', default => 'info' },
                    'title' => match ($decision) {
                        'APPROVED' => 'Display name approved' . ($name ? ": {$name}" : ''),
                        'REJECTED', 'DECLINED' => 'Display name not approved' . ($name ? ": {$name}" : ''),
                        default => 'Display name under review' . ($name ? ": {$name}" : ''),
                    },
                    'detail' => isset($v['rejection_reason']) && $v['rejection_reason'] !== 'NONE' ? 'Reason: ' . self::words((string) $v['rejection_reason']) . '.' : null];
            case 'phone_number_quality_update':
                $event = strtoupper((string) ($v['event'] ?? ''));
                $limit = isset($v['current_limit']) ? self::words((string) $v['current_limit']) : null;
                return ['event' => $event ?: 'QUALITY', 'level' => match ($event) { 'FLAGGED', 'DOWNGRADE' => 'warning', 'UNFLAGGED', 'UPGRADE' => 'ok', default => 'info' },
                    'title' => match ($event) {
                        'FLAGGED' => 'Quality flagged: many customers blocked or reported the number',
                        'UNFLAGGED' => 'Quality flag removed',
                        'DOWNGRADE' => 'Message limit lowered' . ($limit ? " to {$limit}" : ''),
                        'UPGRADE' => 'Message limit raised' . ($limit ? " to {$limit}" : ''),
                        default => 'Quality update' . ($limit ? ": {$limit}" : ''),
                    }, 'detail' => null];
            case 'account_alerts':
                $severity = strtoupper((string) ($v['alert_info']['alert_severity'] ?? $v['alert_severity'] ?? ''));
                $type = (string) ($v['alert_info']['alert_type'] ?? $v['alert_type'] ?? 'ALERT');
                $status = strtoupper((string) ($v['alert_info']['alert_status'] ?? $v['alert_status'] ?? 'ACTIVE'));
                return ['event' => mb_substr($type, 0, 60), 'level' => $status === 'NONE' ? 'ok' : match ($severity) { 'CRITICAL' => 'critical', 'WARNING' => 'warning', default => 'info' },
                    'title' => 'Meta alert: ' . self::words($type), 'detail' => $v['alert_info']['alert_description'] ?? $v['alert_description'] ?? null];
        }
        return null;
    }

    // ── Asking Meta ─────────────────────────────────────────────────────────────────

    /**
     * Asks Meta about the number and keeps the summary on the account. $repair clears the
     * "connection ended" error once Meta confirms the number is connected again.
     *
     * @return array{ok: bool, level: ?string, repaired: bool, error: ?string}
     */
    public function check(WaAccount $account, bool $repair = false): array
    {
        if (!$account->phone_number_id || !$account->access_token) {
            return ['ok' => false, 'level' => $account->meta_level, 'repaired' => false, 'error' => 'No number or access token to check.'];
        }
        $previous = $account->meta_level;
        try {
            $number = $this->client->metaNumber($account);
        } catch (WhatsAppApiException $e) {
            if (!self::accessLost($e)) {
                return ['ok' => false, 'level' => $previous, 'repaired' => false, 'error' => $e->getMessage()]; // try again later
            }
            $problems = [['key' => 'access', 'level' => 'critical', 'title' => "Hontal's access to this number no longer works",
                'detail' => mb_substr($e->getMessage(), 0, 300) . ' The client may have removed Hontal, or Meta disabled the account.', 'action' => self::REVIEW_URL]];
            $this->store($account, $problems, [], null, null, $previous);
            return ['ok' => true, 'level' => 'critical', 'repaired' => false, 'error' => null];
        }
        $health = $review = null;
        try {
            $health = $this->client->metaHealth($account);
        } catch (WhatsAppApiException) {
            // optional: an older API version or missing permission
        }
        try {
            $review = $account->waba_id ? $this->client->metaReview($account) : null;
        } catch (WhatsAppApiException) {
            // optional
        }
        $problems = self::problems($number, $health, $review);
        $level = $this->store($account, $problems, $number, $health, $review, $previous);

        $repaired = false;
        if ($repair && strtoupper((string) ($number['status'] ?? '')) === 'CONNECTED') {
            $repaired = $this->restore($account, WaOnboarding::where('wa_account_id', $account->id)->latest('id')->first());
        }
        return ['ok' => true, 'level' => $level, 'repaired' => $repaired, 'error' => null];
    }

    /** @return list<array{key: string, level: string, title: string, detail: ?string, action: ?string}> */
    public static function problems(array $number, ?array $health, ?string $review): array
    {
        $p = [];
        $add = function (string $key, string $level, string $title, ?string $detail = null, ?string $action = null) use (&$p) {
            $p[$key] ??= compact('key', 'level', 'title', 'detail', 'action');
        };
        switch (strtoupper((string) ($number['status'] ?? ''))) {
            case 'BANNED':
                $add('number_banned', 'critical', 'WhatsApp banned this number', 'Customers cannot reach the business on WhatsApp. Request a review in Meta Business Support → Account Overview.', self::REVIEW_URL);
                break;
            case 'RESTRICTED':
                $add('number_restricted', 'critical', 'Meta restricted this number', 'Sending is limited. See Account Overview in Meta Business Support.', self::REVIEW_URL);
                break;
            case 'DISCONNECTED':
            case 'DELETED':
                $add('number_disconnected', 'critical', 'The number is no longer connected to the WhatsApp Business Platform', null);
                break;
            case 'FLAGGED':
                $add('number_flagged', 'warning', 'Quality flagged: many customers blocked or reported the number', 'Send fewer unrequested messages; the flag clears when quality improves.');
                break;
            case 'RATE_LIMITED':
                $add('number_rate_limited', 'warning', 'Meta is limiting how fast this number can send', null);
                break;
            case 'PENDING':
            case 'UNVERIFIED':
                $add('number_pending', 'info', 'The number is not fully set up in Meta yet', null);
                break;
        }
        $name = strtoupper((string) ($number['name_status'] ?? ''));
        if (in_array($name, ['DECLINED', 'REJECTED', 'NON_EXISTS'], true)) {
            $add('name_declined', 'warning', 'Display name not approved', 'Customers see the number instead of the business name. Change the display name in WhatsApp Manager.');
        } elseif (in_array($name, ['PENDING_REVIEW', 'PENDING'], true)) {
            $add('name_pending', 'info', 'Display name waiting for Meta\'s review', null);
        }
        $quality = strtoupper((string) ($number['quality_rating'] ?? ''));
        if ($quality === 'RED') {
            $add('quality_red', 'warning', 'Quality rating is low (red)', 'Many customers blocked or reported recent messages.');
        } elseif ($quality === 'YELLOW') {
            $add('quality_yellow', 'info', 'Quality rating is medium (yellow)', null);
        }
        $review = strtoupper((string) $review);
        if ($review === 'REJECTED') {
            $add('review_rejected', 'critical', 'Meta rejected the account review', 'Request a review in Meta Business Support → Account Overview if the decision is wrong.', self::REVIEW_URL);
        } elseif ($review === 'PENDING') {
            $add('review_pending', 'info', 'Meta is still reviewing the account', null);
        }
        foreach ($health['entities'] ?? [] as $entity) {
            foreach ($entity['errors'] ?? [] as $error) {
                $code = (int) ($error['error_code'] ?? 0);
                if (in_array($code, self::IGNORED_CODES, true)) {
                    continue;
                }
                match ($code) {
                    141006 => $add('payment', 'warning', 'No working payment method',
                        'The business cannot start conversations with templates. Customers can still message and get replies within 24 hours. Add a payment method in WhatsApp Manager → Payment settings.'),
                    141010 => $add('business_unverified', 'info', 'Business not verified',
                        'Sending stays limited until Meta verifies the business (Business settings → Security Centre).'),
                    default => $add('health_' . $code, ($entity['can_send_message'] ?? '') === 'BLOCKED' ? 'warning' : 'info',
                        mb_substr((string) ($error['error_description'] ?? "Meta error {$code}"), 0, 190), $error['possible_solution'] ?? null),
                };
            }
        }
        return array_values($p);
    }

    /** The summary for screens; $forMerchant leaves out notes only Hontal acts on */
    public static function summary(WaAccount $account, bool $forMerchant = false): ?array
    {
        $h = $account->meta_health;
        if (!$h && !$account->meta_checked_at) {
            return null;
        }
        $problems = collect($h['problems'] ?? [])->when($forMerchant, fn ($c) => $c->whereIn('level', ['critical', 'warning']))->values()->all();
        return [
            'level' => $account->meta_level, 'checked_at' => $account->meta_checked_at,
            'problems' => $problems,
            'number_status' => $h['number_status'] ?? null, 'name_status' => $h['name_status'] ?? null,
            'quality' => $h['quality'] ?? null, 'review' => $h['review'] ?? null, 'can_send' => $h['can_send'] ?? null,
            // Hontal still says "connection ended" while Meta says the number is connected: a check with repair fixes it
            'stale_disconnect' => $account->status === 'error' && str_starts_with((string) $account->last_error, self::OFFBOARDED_ERROR)
                && ($h['number_status'] ?? null) === 'CONNECTED',
            'review_url' => self::REVIEW_URL,
        ];
    }

    // ── Internals ───────────────────────────────────────────────────────────────────

    private function store(WaAccount $account, array $problems, array $number, ?array $health, ?string $review, ?string $previous): string
    {
        $level = collect($problems)->reduce(fn ($max, $p) => self::LEVELS[$p['level']] > self::LEVELS[$max] ? $p['level'] : $max, 'ok');
        $account->forceFill([
            'meta_health' => [
                'problems' => $problems, 'number_status' => isset($number['status']) ? strtoupper((string) $number['status']) : null,
                'name_status' => $number['name_status'] ?? null, 'quality' => $number['quality_rating'] ?? null,
                'limit' => $number['messaging_limit_tier'] ?? null, 'review' => $review, 'can_send' => $health['can_send_message'] ?? null,
            ],
            'meta_level' => $level, 'meta_checked_at' => now(),
        ])->saveQuietly();

        // A check that finds a block (or the end of one) is a notice too
        if (($level === 'critical' && $previous !== 'critical') || ($previous === 'critical' && $level !== 'critical')) {
            $top = collect($problems)->firstWhere('level', 'critical');
            $onboarding = WaOnboarding::where('wa_account_id', $account->id)->latest('id')->first();
            $this->record($account, $onboarding, (string) $account->waba_id, 'check', $level === 'critical' ? 'CHECK_BLOCKED' : 'CHECK_CLEARED',
                $level === 'critical'
                    ? ['level' => 'critical', 'title' => $top['title'] ?? 'Meta reports a problem', 'detail' => $top['detail'] ?? null]
                    : ['level' => 'ok', 'title' => 'Meta no longer reports a block', 'detail' => null],
                ['level' => $level, 'previous' => $previous]);
        }
        return $level;
    }

    /** Undoes what Hontal did on ACCOUNT_OFFBOARDED, once Meta says the account is back */
    private function restore(?WaAccount $account, ?WaOnboarding $onboarding): bool
    {
        $restored = false;
        if ($account && $account->status === 'error' && str_starts_with((string) $account->last_error, self::OFFBOARDED_ERROR)) {
            $account->update(['status' => 'active', 'last_error' => null]);
            $restored = true;
        }
        if ($onboarding && $onboarding->status === 'removed' && $onboarding->merchant_id && $onboarding->wa_account_id
            && (!$account || (int) $onboarding->wa_account_id === (int) $account->id)) {
            $onboarding->update(['status' => 'attached', 'removed_reason' => null]);
            $restored = true;
        }
        return $restored;
    }

    private function record(?WaAccount $account, ?WaOnboarding $onboarding, string $wabaId, string $source, string $event, array $d, array $payload): ?WaMetaEvent
    {
        $merchantId = $account?->merchant_id ?? $onboarding?->merchant_id;
        $waba = $wabaId !== '' ? $wabaId : ($account?->waba_id ?? $onboarding?->waba_id);
        // Meta sometimes sends the same notice more than once
        if (WaMetaEvent::withoutGlobalScope(MerchantScope::class)->where('waba_id', $waba)->where('source', $source)->where('event', $event)
            ->where('title', $d['title'])->where('created_at', '>=', now()->subMinutes(30))->exists()) {
            return null;
        }
        $openProblem = WaMetaEvent::withoutGlobalScope(MerchantScope::class)->where('waba_id', $waba)->whereIn('level', ['critical', 'warning'])
            ->whereNull('resolved_at')->exists();
        $e = WaMetaEvent::create([
            'merchant_id' => $merchantId, 'wa_account_id' => $account?->id, 'wa_onboarding_id' => $onboarding?->id, 'waba_id' => $waba,
            'source' => $source, 'event' => mb_substr($event, 0, 60), 'level' => $d['level'], 'title' => mb_substr($d['title'], 0, 250),
            'detail' => $d['detail'] ?? null, 'payload' => self::clean($payload),
        ]);
        if ($d['level'] === 'ok') {
            WaMetaEvent::withoutGlobalScope(MerchantScope::class)->where('waba_id', $waba)->where('id', '!=', $e->id)
                ->whereIn('level', ['critical', 'warning'])->whereNull('resolved_at')->update(['resolved_at' => now()]);
        }
        if ($d['level'] === 'critical' || ($d['level'] === 'ok' && $openProblem)) {
            $this->notify($e, $account, $onboarding);
        }
        return $e;
    }

    /** In-app alerts: Hontal's admins always, the merchant's admins when they have the bell switched on */
    private function notify(WaMetaEvent $e, ?WaAccount $account, ?WaOnboarding $onboarding): void
    {
        if (!$e->merchant_id) {
            return; // an account not attached to a merchant yet: it shows on the WhatsApp Onboarding page
        }
        $merchant = \App\Models\Merchant::withoutGlobalScopes()->whereKey($e->merchant_id)->value('company_name');
        $number = $account?->display_phone_number ?? $onboarding?->display_phone_number;
        $what = ($e->level === 'ok' ? '✅ ' : '⚠️ ') . $e->title;
        $base = ['merchant_id' => $e->merchant_id, 'kind' => 'whatsapp_meta', 'channel' => 'in_app', 'status' => 'sent', 'sent_at' => now()];

        foreach (User::where('role', 'super_admin')->where('is_active', true)->get(['id', 'name']) as $admin) {
            AdminAlert::create($base + ['user_id' => $admin->id, 'recipient' => $admin->name, 'url' => '/admin/whatsapp',
                'title' => mb_substr("WhatsApp {$merchant}: {$what}", 0, 190), 'body' => trim(($number ? "{$number}. " : '') . ($e->detail ?? ''))]);
        }
        if (TenantWaSetting::forMerchant((int) $e->merchant_id)->alert_in_app) {
            foreach (app(AdminAlerts::class)->recipients((int) $e->merchant_id) as $user) {
                AdminAlert::create($base + ['user_id' => $user->id, 'recipient' => $user->name, 'url' => '/settings?tab=whatsapp',
                    'title' => mb_substr("WhatsApp: {$what}", 0, 190), 'body' => trim(($e->detail ?? '') . ($e->level === 'ok' ? '' : ' Hontal has been told.'))]);
            }
        }
    }

    private function accountFor(string $wabaId, ?WaOnboarding $onboarding, ?string $displayNumber = null): ?WaAccount
    {
        if ($onboarding?->wa_account_id) {
            return WaAccount::withoutGlobalScope(MerchantScope::class)->find($onboarding->wa_account_id);
        }
        if ($wabaId === '') {
            return null;
        }
        $accounts = WaAccount::withoutGlobalScope(MerchantScope::class)->where('waba_id', $wabaId)->latest('id')->get();
        if ($displayNumber && $accounts->count() > 1) {
            $digits = preg_replace('/\D+/', '', $displayNumber);
            return $accounts->first(fn ($a) => preg_replace('/\D+/', '', (string) $a->display_phone_number) === $digits) ?? $accounts->first();
        }
        return $accounts->first();
    }

    private static function accessLost(WhatsAppApiException $e): bool
    {
        return in_array((int) $e->errorCode, [10, 190, 200], true) || ((int) $e->errorCode === 100 && $e->subcode === 33)
            || in_array($e->httpStatus, [401, 403], true);
    }

    private static function banState(array $ban): array
    {
        $state = strtoupper((string) (is_array($ban['waba_ban_state'] ?? null) ? end($ban['waba_ban_state']) : ($ban['waba_ban_state'] ?? '')));
        $date = isset($ban['waba_ban_date']) ? ' (' . $ban['waba_ban_date'] . ')' : '';
        return match ($state) {
            'REINSTATE' => ['level' => 'ok', 'title' => 'Meta reinstated the WhatsApp account', 'detail' => null],
            'SCHEDULE_FOR_DISABLE' => ['level' => 'critical', 'title' => 'Meta will disable the WhatsApp account' . $date,
                'detail' => 'Request a review in Meta Business Support → Account Overview before the date if it is wrong.'],
            default => ['level' => 'critical', 'title' => 'Meta disabled the WhatsApp account' . $date,
                'detail' => 'Customers cannot reach the business on WhatsApp. Request a review in Meta Business Support → Account Overview.'],
        };
    }

    private static function restrictions(array $list): ?string
    {
        $what = collect($list)->map(fn ($r) => match ($r['restriction_type'] ?? '') {
            'RESTRICTED_BIZ_INITIATED_MESSAGING' => 'cannot start conversations',
            'RESTRICTED_CUSTOMER_INITIATED_MESSAGING' => 'cannot reply to customers',
            'RESTRICTED_ADD_PHONE_NUMBER_ACTION' => 'cannot add phone numbers',
            default => self::words((string) ($r['restriction_type'] ?? 'restricted')),
        } . (isset($r['expiration']) && is_numeric($r['expiration'])
            ? ' until ' . \Carbon\Carbon::createFromTimestamp((int) $r['expiration'])->setTimezone('Asia/Jakarta')->format('d M Y H:i') . ' WIB' : ''))->filter();
        return $what->isNotEmpty() ? ucfirst($what->implode('; ')) . '.' : null;
    }

    private static function words(string $code): string
    {
        return ucfirst(strtolower(str_replace('_', ' ', $code)));
    }

    /** Meta's notice without anything that looks like a token */
    private static function clean(array $value): array
    {
        $out = [];
        foreach ($value as $k => $v) {
            if (is_string($k) && ($k === 'code' || preg_match('/token|secret/i', $k))) {
                continue;
            }
            $out[$k] = is_array($v) ? self::clean($v) : $v;
        }
        return $out;
    }
}
