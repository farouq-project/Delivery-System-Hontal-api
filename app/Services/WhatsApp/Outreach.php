<?php

namespace App\Services\WhatsApp;

use App\Models\Customer;
use App\Models\Merchant;
use App\Models\Scopes\MerchantScope;
use App\Models\User;
use App\Models\WaMarketingConsent;
use App\Models\WaMessage;
use App\Models\WaOutreachMessage;
use App\Models\WaOutreachPromo;
use App\Models\WaOutreachSetting;
use Carbon\Carbon;
use RuntimeException;

/**
 * Follow-ups and promos sent by the shop's admins from their own WhatsApp: Hontal prepares the
 * text and opens the chat (wa.me), the admin presses send in the WhatsApp Business app. No Meta
 * template, no message cost. Hontal keeps the rules:
 * - only between WINDOW_START and WINDOW_END in the shop's time zone;
 * - a follow-up at most once per customer per INTERVAL_DAYS;
 * - promos only to customers who answered yes to "boleh kirim info promo?", at most one promo per
 *   customer per INTERVAL_DAYS, and the same promo never twice;
 * - the consent question once per INTERVAL_DAYS until answered;
 * - nothing at all to a customer who said no or "stop".
 * A message counts as sent when the WhatsApp Business app's copy (echo) comes back; until then it is
 * "opened". Replies to the consent question and "stop" are read from the customer's messages.
 */
final class Outreach
{
    public const KINDS = ['follow_up', 'promo', 'opt_in'];
    public const INTERVAL_DAYS = 30;
    public const WINDOW_START = '08:00';
    public const WINDOW_END = '20:00';
    /** How long after "Open WhatsApp" the app's copy confirms the message */
    private const CONFIRM_HOURS = 3;
    /** How long a reply still answers the consent question */
    private const ANSWER_DAYS = 7;

    public const DEFAULT_FOLLOW_UP = 'Halo kak {nama} 😊 {produk} dari {toko} sudah siap lagi nih. Mau dipesankan seperti biasa kak?';
    public const DEFAULT_OPT_IN = "Halo kak {nama} 😊 Boleh kami kirim info promo dari {toko} sesekali lewat WhatsApp (paling sering sebulan sekali)?\nBalas YA kalau boleh ya kak. Kapan saja bisa balas STOP untuk berhenti 🙏";

    // ── What the admin may send ─────────────────────────────────────────────────────

    /**
     * The options for one customer: each kind (and each active promo) with allowed / why not, the
     * prepared text and the chat link.
     */
    public function options(int $merchantId, Customer $customer, ?Carbon $now = null): array
    {
        $settings = WaOutreachSetting::for($merchantId);
        $waId = PhoneNumber::toWaId($customer->phone);
        $now ??= now();
        $consent = $waId ? WaMarketingConsent::withoutGlobalScope(MerchantScope::class)->where('merchant_id', $merchantId)->where('wa_id', $waId)->first() : null;
        $base = fn (string $kind, ?WaOutreachPromo $promo = null) => [
            'kind' => $kind, 'promo_id' => $promo?->id, 'name' => $promo?->name,
            'check' => $this->check($merchantId, $waId, $kind, $promo, $now),
            'text' => $this->text($merchantId, $customer, $kind, $promo),
        ];
        $promos = WaOutreachPromo::withoutGlobalScope(MerchantScope::class)->where('merchant_id', $merchantId)->where('active', true)->orderBy('id')->get()
            ->filter(fn ($p) => self::running($p, $now, $merchantId));
        return [
            'enabled' => $settings->enabled, 'wa_id' => $waId,
            'consent' => $consent ? ['status' => $consent->status, 'source' => $consent->source, 'decided_at' => $consent->decided_at] : null,
            'window' => ['start' => self::WINDOW_START, 'end' => self::WINDOW_END],
            'options' => array_merge([$base('follow_up'), $base('opt_in')], $promos->map(fn ($p) => $base('promo', $p))->values()->all()),
        ];
    }

    /** @return array{allowed: bool, reason: ?string, next_at: ?string} */
    public function check(int $merchantId, ?string $waId, string $kind, ?WaOutreachPromo $promo, Carbon $now): array
    {
        $no = fn (string $reason, ?Carbon $next = null) => ['allowed' => false, 'reason' => $reason, 'next_at' => $next?->toIso8601String()];
        if (!WaOutreachSetting::for($merchantId)->enabled) {
            return $no('off');
        }
        if (!$waId) {
            return $no('no_number');
        }
        $tz = self::tz($merchantId);
        $local = $now->copy()->setTimezone($tz);
        $start = $local->copy()->setTimeFromTimeString(self::WINDOW_START);
        $end = $local->copy()->setTimeFromTimeString(self::WINDOW_END);
        if ($local->lt($start) || $local->gte($end)) {
            return $no('outside_hours', ($local->lt($start) ? $start : $start->copy()->addDay())->setTimezone(config('app.timezone')));
        }
        $consent = WaMarketingConsent::withoutGlobalScope(MerchantScope::class)->where('merchant_id', $merchantId)->where('wa_id', $waId)->value('status');
        if ($consent === 'no') {
            return $no('opted_out');
        }
        $sent = fn (string $k) => WaOutreachMessage::withoutGlobalScope(MerchantScope::class)->where('merchant_id', $merchantId)->where('wa_id', $waId)->where('kind', $k);
        $recent = fn (string $k) => $sent($k)->where('opened_at', '>', $now->copy()->subDays(self::INTERVAL_DAYS))->max('opened_at');
        switch ($kind) {
            case 'follow_up':
                if ($last = $recent('follow_up')) {
                    return $no('follow_up_recently', Carbon::parse($last)->addDays(self::INTERVAL_DAYS));
                }
                break;
            case 'opt_in':
                if ($consent === 'yes') {
                    return $no('already_agreed');
                }
                if ($last = $recent('opt_in')) {
                    return $no('asked_recently', Carbon::parse($last)->addDays(self::INTERVAL_DAYS));
                }
                break;
            case 'promo':
                if (!$promo || !$promo->active || !self::running($promo, $now, $merchantId)) {
                    return $no('promo_not_running');
                }
                if ($consent !== 'yes') {
                    return $no('no_consent');
                }
                if ($sent('promo')->where('promo_id', $promo->id)->exists()) {
                    return $no('promo_already_sent');
                }
                if ($last = $recent('promo')) {
                    return $no('promo_recently', Carbon::parse($last)->addDays(self::INTERVAL_DAYS));
                }
                break;
            default:
                return $no('unknown');
        }
        return ['allowed' => true, 'reason' => null, 'next_at' => null];
    }

    /**
     * "Open WhatsApp": checked again, logged, and the chat link with the text returned.
     *
     * @throws RuntimeException when the rules do not allow it now
     */
    public function open(int $merchantId, Customer $customer, string $kind, ?int $promoId, User $user, ?Carbon $now = null): array
    {
        $now ??= now();
        $promo = $promoId ? WaOutreachPromo::withoutGlobalScope(MerchantScope::class)->where('merchant_id', $merchantId)->find($promoId) : null;
        $waId = PhoneNumber::toWaId($customer->phone);
        $check = $this->check($merchantId, $waId, $kind, $promo, $now);
        if (!$check['allowed']) {
            throw new RuntimeException(self::reasonText($check['reason']));
        }
        $text = $this->text($merchantId, $customer, $kind, $promo);
        $message = WaOutreachMessage::create([
            'merchant_id' => $merchantId, 'customer_id' => $customer->id, 'wa_id' => $waId, 'kind' => $kind, 'promo_id' => $promo?->id,
            'body' => $text, 'user_id' => $user->id, 'opened_at' => $now,
        ]);
        return ['id' => $message->id, 'link' => 'https://wa.me/' . $waId . '?text=' . rawurlencode($text), 'text' => $text];
    }

    /** The admin records the customer's answer themselves (asked in person, on the phone …) */
    public function setConsent(int $merchantId, Customer $customer, ?string $status, User $user, ?string $note = null): ?WaMarketingConsent
    {
        $waId = PhoneNumber::toWaId($customer->phone);
        if (!$waId) {
            throw new RuntimeException(self::reasonText('no_number'));
        }
        if ($status === null) {
            WaMarketingConsent::withoutGlobalScope(MerchantScope::class)->where('merchant_id', $merchantId)->where('wa_id', $waId)->delete();
            return null;
        }
        return WaMarketingConsent::withoutGlobalScope(MerchantScope::class)->updateOrCreate(['merchant_id' => $merchantId, 'wa_id' => $waId],
            ['customer_id' => $customer->id, 'status' => $status, 'source' => 'admin', 'decided_at' => now(), 'user_id' => $user->id, 'note' => $note]);
    }

    // ── From the webhook ────────────────────────────────────────────────────────────

    /** A message sent from the WhatsApp Business app: confirms the follow-up / promo the admin opened in Hontal */
    public function echo(WaMessage $echo): ?WaOutreachMessage
    {
        $open = WaOutreachMessage::withoutGlobalScope(MerchantScope::class)->where('merchant_id', $echo->merchant_id)->where('wa_id', $echo->wa_id)
            ->whereNull('confirmed_at')->where('opened_at', '>=', now()->subHours(self::CONFIRM_HOURS))->latest('opened_at')->first();
        if (!$open || !self::similar((string) $open->body, (string) $echo->body)) {
            return null;
        }
        $open->update(['confirmed_at' => $echo->sent_at ?? now(), 'wa_message_id' => $echo->id]);
        return $open;
    }

    /** A customer's message: "stop" ends all follow-ups and promos; YA / tidak answers the consent question */
    public function reply(WaMessage $message): ?WaMarketingConsent
    {
        $text = mb_strtolower(trim((string) $message->body));
        if ($text === '' || $message->direction !== 'inbound') {
            return null;
        }
        $merchantId = (int) $message->merchant_id;
        $existing = WaMarketingConsent::withoutGlobalScope(MerchantScope::class)->where('merchant_id', $merchantId)->where('wa_id', $message->wa_id)->first();
        if (preg_match('/^\W*(stop|berhenti|unsubscribe)\W*$/u', $text) || preg_match('/\bjangan\s+(di\s*)?kirim\w*\s+(lagi|promo|info)/u', $text)) {
            return $this->decide($merchantId, $message, 'no', 'keyword');
        }
        if ($existing) {
            return null; // already answered: only "stop" changes it
        }
        $asked = WaOutreachMessage::withoutGlobalScope(MerchantScope::class)->where('merchant_id', $merchantId)->where('wa_id', $message->wa_id)
            ->where('kind', 'opt_in')->where('opened_at', '>=', now()->subDays(self::ANSWER_DAYS))->exists();
        if (!$asked) {
            return null;
        }
        $yes = \App\Services\Intake\QuickReply::yesNo($text);
        $yes ??= preg_match('/^\W*(ya+|iya+|boleh|mau|ok(e|ey)?|siap|silakan|silahkan)\b/u', $text) ? true
            : (preg_match('/^\W*(tidak|gak|ga|nggak|enggak|ngga|jangan|no)\b/u', $text) ? false : null);
        return $yes === null ? null : $this->decide($merchantId, $message, $yes ? 'yes' : 'no', 'reply');
    }

    // ── Texts ───────────────────────────────────────────────────────────────────────

    public function text(int $merchantId, Customer $customer, string $kind, ?WaOutreachPromo $promo = null): string
    {
        $settings = WaOutreachSetting::for($merchantId);
        $template = match ($kind) {
            'follow_up' => $settings->follow_up_text ?: self::DEFAULT_FOLLOW_UP,
            'opt_in' => $settings->opt_in_text ?: self::DEFAULT_OPT_IN,
            default => (string) $promo?->body,
        };
        $products = $this->lastProducts($merchantId, (int) $customer->id);
        return trim(strtr($template, [
            '{nama}' => trim((string) $customer->customer_name) ?: 'kak',
            '{toko}' => (string) Merchant::withoutGlobalScopes()->whereKey($merchantId)->value('company_name'),
            '{produk}' => $products ?: 'Pesanannya',
        ]));
    }

    public static function reasonText(?string $reason): string
    {
        return match ($reason) {
            'off' => 'Follow-up & promo is switched off (WhatsApp → Follow-up & promo).',
            'no_number' => 'This customer has no WhatsApp number.',
            'outside_hours' => 'Only between ' . self::WINDOW_START . ' and ' . self::WINDOW_END . '.',
            'opted_out' => 'The customer asked not to receive follow-ups or promos.',
            'follow_up_recently' => 'Already followed up in the last ' . self::INTERVAL_DAYS . ' days.',
            'already_agreed' => 'The customer already agreed to promos.',
            'asked_recently' => 'Already asked in the last ' . self::INTERVAL_DAYS . ' days.',
            'promo_not_running' => 'This promo is not running.',
            'no_consent' => 'Ask first: the customer has not agreed to promos.',
            'promo_already_sent' => 'This promo was already sent to this customer.',
            'promo_recently' => 'A promo was already sent in the last ' . self::INTERVAL_DAYS . ' days.',
            default => 'Not possible now.',
        };
    }

    // ── Internals ───────────────────────────────────────────────────────────────────

    private function decide(int $merchantId, WaMessage $message, string $status, string $source): WaMarketingConsent
    {
        $customerId = \App\Models\WaConversation::withoutGlobalScope(MerchantScope::class)->whereKey($message->wa_conversation_id)->value('customer_id');
        return WaMarketingConsent::withoutGlobalScope(MerchantScope::class)->updateOrCreate(['merchant_id' => $merchantId, 'wa_id' => $message->wa_id],
            ['customer_id' => $customerId, 'status' => $status, 'source' => $source, 'decided_at' => now(), 'user_id' => null, 'note' => null]);
    }

    /** The products of the customer's last order, for {produk} */
    private function lastProducts(int $merchantId, int $customerId): ?string
    {
        $o = \App\Models\DeliveryOrder::withoutGlobalScopes()->where('merchant_id', $merchantId)->where('customer_id', $customerId)
            ->latest('id')->first(['product_name', 'items']);
        $names = collect($o?->items ?? [])->pluck('name')->filter()->unique()->take(2)->implode(' & ');
        return $names ?: ($o?->product_name ? \Illuminate\Support\Str::limit(preg_replace('/\s*[x×]\s*\d+.*$/u', '', $o->product_name), 60, '') : null);
    }

    private static function running(WaOutreachPromo $p, Carbon $now, int $merchantId): bool
    {
        $day = $now->copy()->setTimezone(self::tz($merchantId))->toDateString();
        return (!$p->starts_on || $p->starts_on->toDateString() <= $day) && (!$p->ends_on || $p->ends_on->toDateString() >= $day);
    }

    private static function tz(int $merchantId): string
    {
        return Merchant::withoutGlobalScopes()->whereKey($merchantId)->value('timezone') ?: 'Asia/Jakarta';
    }

    /** The app's copy matches the prepared text (the admin may have edited a few words) */
    private static function similar(string $a, string $b): bool
    {
        $norm = fn ($t) => trim(preg_replace('/\s+/u', ' ', mb_strtolower($t)));
        [$a, $b] = [$norm($a), $norm($b)];
        if ($a === '' || $b === '') {
            return false;
        }
        if (str_contains($b, mb_substr($a, 0, 40)) || str_contains($a, mb_substr($b, 0, 40))) {
            return true;
        }
        $words = fn ($t) => array_unique(array_filter(preg_split('/[^\p{L}\p{N}]+/u', $t) ?: [], fn ($w) => mb_strlen($w) > 2));
        $x = $words($a);
        $y = $words($b);
        $union = count(array_unique(array_merge($x, $y)));
        return $union > 0 && count(array_intersect($x, $y)) / $union >= 0.6;
    }
}
