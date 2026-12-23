<?php

namespace App\Services\WhatsApp;

use App\Models\Customer;
use App\Models\DeliveryOrder;
use App\Models\Scopes\MerchantScope;
use App\Models\WaAdReferral;
use App\Models\WaMessage;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Click-to-WhatsApp ads, counted without typing anything in. A customer who taps a Facebook or
 * Instagram ad's "Send message" button arrives with a `referral` (the ad's id, headline, link) on
 * their first message. Per ad: chats, customers new to the shop, and the orders those customers
 * placed within ATTRIBUTION_DAYS of the chat (cancelled ones left out) with their value.
 * Ad spend is not in the webhook: it stays in the merchant's campaigns.
 */
final class AdReferrals
{
    public const ATTRIBUTION_DAYS = 7;

    /** Keeps the ad a customer message came from (once per message) */
    public function record(WaMessage $message, array $referral): ?WaAdReferral
    {
        if (!$referral || WaAdReferral::withoutGlobalScope(MerchantScope::class)->where('wa_message_id', $message->id)->exists()) {
            return null;
        }
        return WaAdReferral::create([
            'merchant_id' => $message->merchant_id, 'wa_account_id' => $message->wa_account_id,
            'wa_conversation_id' => $message->wa_conversation_id, 'wa_message_id' => $message->id, 'wa_id' => mb_substr((string) $message->wa_id, 0, 40),
            'source_type' => self::cut($referral['source_type'] ?? null, 20), 'source_id' => self::cut($referral['source_id'] ?? null, 100),
            'source_url' => self::cut($referral['source_url'] ?? null, 500), 'headline' => self::cut($referral['headline'] ?? null, 255),
            'body' => isset($referral['body']) ? Str::limit((string) $referral['body'], 2000, '') : null,
            'media_type' => self::cut($referral['media_type'] ?? null, 20), 'ctwa_clid' => self::cut($referral['ctwa_clid'] ?? null, 255),
            'received_at' => $message->created_at ?? now(),
        ]);
    }

    /** Ads found in messages stored before this was built (the original message is kept); returns how many were added */
    public function backfill(?int $merchantId = null): int
    {
        $added = 0;
        WaMessage::withoutGlobalScope(MerchantScope::class)->where('direction', 'inbound')
            ->when($merchantId, fn ($q) => $q->where('merchant_id', $merchantId))
            ->where('payload', 'like', '%"referral"%')
            ->chunkById(500, function ($messages) use (&$added) {
                foreach ($messages as $m) {
                    if (is_array($m->payload['referral'] ?? null) && $this->record($m, $m->payload['referral'])) {
                        $added++;
                    }
                }
            });
        return $added;
    }

    /**
     * @return array{from: string, to: string, attribution_days: int,
     *   totals: array{chats: int, customers: int, new_customers: int, orders: int, revenue: float},
     *   ads: list<array<string, mixed>>}
     */
    public function report(int $merchantId, Carbon $from, Carbon $to): array
    {
        $referrals = WaAdReferral::withoutGlobalScope(MerchantScope::class)->where('merchant_id', $merchantId)
            ->whereBetween('received_at', [$from, $to])->orderBy('received_at')->get();

        // The shop's customers by WhatsApp number (a chat becomes a customer once a record has that number)
        $customers = Customer::withoutGlobalScopes()->where('merchant_id', $merchantId)->whereNotNull('phone')->get(['id', 'phone', 'created_at'])
            ->mapWithKeys(fn ($c) => [(string) PhoneNumber::toWaId($c->phone) => $c])->forget('');

        $ads = $referrals->groupBy(fn (WaAdReferral $r) => $r->source_id ?: ($r->headline ?: ($r->source_url ?: 'unknown')))
            ->map(function (Collection $rows) use ($merchantId, $customers) {
                // Each customer counts once per ad, from their first chat through it
                $first = $rows->groupBy('wa_id')->map(fn ($r) => $r->first());
                $orders = 0;
                $converted = 0;
                $revenue = 0.0;
                $known = 0;
                $new = 0;
                foreach ($first as $waId => $ref) {
                    $customer = $customers->get((string) $waId);
                    $start = $ref->received_at;
                    $end = $start->copy()->addDays(self::ATTRIBUTION_DAYS);
                    if ($customer) {
                        $known++;
                        if ($customer->created_at && $customer->created_at->gte($start->copy()->subDay())) {
                            $new++; // first recorded around or after the ad chat
                        }
                    }
                    $placed = DeliveryOrder::withoutGlobalScopes()->where('merchant_id', $merchantId)->whereBetween('created_at', [$start, $end])
                        ->whereNotIn('status', ['cancelled'])
                        ->where(function ($q) use ($customer, $waId) {
                            $customer ? $q->where('customer_id', $customer->id) : $q->whereRaw('1 = 0');
                            // orders typed without the customer record: the number's last 9 digits, ignoring - . + and spaces
                            $q->orWhereRaw("REPLACE(REPLACE(REPLACE(REPLACE(customer_phone, '-', ''), ' ', ''), '+', ''), '.', '') LIKE ?", ['%' . substr((string) $waId, -9)]);
                        })->get(['id', 'order_value']);
                    $orders += $placed->count();
                    $converted += $placed->isNotEmpty() ? 1 : 0;
                    $revenue += (float) $placed->sum('order_value');
                }
                $r0 = $rows->first();
                return [
                    'key' => $r0->source_id ?: ($r0->headline ?: $r0->source_url),
                    'source_id' => $r0->source_id, 'source_type' => $r0->source_type, 'headline' => $r0->headline,
                    'source_url' => $r0->source_url, 'media_type' => $r0->media_type,
                    'chats' => $first->count(), 'customers' => $known, 'new_customers' => $new,
                    'orders' => $orders, 'revenue' => round($revenue, 2),
                    // share of the ad's chats that led to at least one order
                    'conversion' => $first->count() ? round($converted / $first->count() * 100, 1) : null,
                    'first_at' => $rows->min('received_at'), 'last_at' => $rows->max('received_at'),
                ];
            })->sortByDesc('chats')->values();

        return [
            'from' => $from->toDateString(), 'to' => $to->toDateString(), 'attribution_days' => self::ATTRIBUTION_DAYS,
            'totals' => [
                'chats' => (int) $ads->sum('chats'), 'customers' => (int) $ads->sum('customers'), 'new_customers' => (int) $ads->sum('new_customers'),
                'orders' => (int) $ads->sum('orders'), 'revenue' => round((float) $ads->sum('revenue'), 2),
            ],
            'ads' => $ads->all(),
        ];
    }

    private static function cut(mixed $value, int $max): ?string
    {
        return is_scalar($value) && (string) $value !== '' ? mb_substr((string) $value, 0, $max) : null;
    }
}
