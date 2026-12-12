<?php

namespace App\Services;

use App\Models\CrmFollowUp;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The CRM's "Follow up today" list: customers expected to buy about now ("due") or later than
 * their usual gap ("overdue"), from their buying habits. Ticking "OK" records that the team
 * followed them up today. A customer ticked off comes back only if they still have not ordered
 * after half their usual gap (at least 3, at most 7 days); one who orders drops off by itself
 * (their habit status moves on). Lapsed and one-time customers are not on it: that is
 * reactivation, not a routine follow-up.
 *
 * The day's list is capped (DAILY_CAP, or more on request): today's ticks count towards it, so
 * ticking does not pull in more names, and the rest wait for the next days, most urgent first.
 */
class CrmFollowUpService
{
    public const STATUSES = ['overdue', 'due'];

    public const AGAIN_MIN_DAYS = 3;

    public const AGAIN_MAX_DAYS = 7;

    public const DAILY_CAP = 40;

    /**
     * @param  array  $habits  CustomerHabitService::forMerchant() for today
     * @param  int|null  $limit  customers on the day's list; null = everyone due or overdue
     * @return array{date: string, items: list<array>, total: int, done: int, limit: int|null, eligible: int, waiting: int}
     */
    public function today(int $merchantId, CarbonImmutable $today, array $habits, ?int $limit = self::DAILY_CAP): array
    {
        $date = $today->toDateString();
        $since = $today->subDays(self::AGAIN_MAX_DAYS)->toDateString();
        $rows = CrmFollowUp::withoutGlobalScopes()->where('merchant_id', $merchantId)->where('follow_up_date', '>=', $since)
            ->orderBy('follow_up_date')->get(['customer_id', 'follow_up_date', 'done_at', 'done_by']);
        $todays = $rows->filter(fn ($r) => $r->follow_up_date->toDateString() === $date)->keyBy('customer_id');
        $earlier = $rows->filter(fn ($r) => $r->follow_up_date->toDateString() < $date)->groupBy('customer_id')
            ->map(fn ($g) => $g->last()->follow_up_date->toDateString());
        $names = DB::table('users')->whereIn('id', $todays->pluck('done_by')->filter()->unique())->pluck('name', 'id');

        $items = [];
        foreach ($habits['customers'] ?? [] as $c) {
            if (!in_array($c['status'], self::STATUSES, true)) {
                continue;
            }
            $done = $todays[$c['customer_id']] ?? null;
            $last = $earlier[$c['customer_id']] ?? null;
            if (!$done && $last && $this->daysBetween($last, $date) < self::againAfter($c['avg_gap_days'])) {
                continue; // followed up a few days ago: give them time to order
            }
            $items[] = [
                'customer_id'        => $c['customer_id'],
                'customer_name'      => $c['customer_name'],
                'phone'              => $c['phone'],
                'address'            => $c['address'],
                'status'             => $c['status'],
                'days_late'          => $c['next_expected_date'] ? max(0, $this->daysBetween($c['next_expected_date'], $date)) : 0,
                'next_expected_date' => $c['next_expected_date'],
                'last_purchase_date' => $c['last_purchase_date'],
                'days_since_last'    => $c['days_since_last'],
                'avg_gap_days'       => $c['avg_gap_days'],
                'top_products'       => $c['top_products'],
                'total_value'        => $c['total_value'],
                'last_followed_up'   => $last,
                'done'               => (bool) $done,
                'done_at'            => $done?->done_at?->toIso8601String(),
                'done_by'            => $done ? ($names[$done->done_by] ?? null) : null,
            ];
        }
        // Most urgent first: overdue (latest first), then due
        usort($items, fn ($a, $b) => [array_search($a['status'], self::STATUSES, true), -$a['days_late']]
            <=> [array_search($b['status'], self::STATUSES, true), -$b['days_late']]);
        $eligible = count($items);

        if ($limit !== null) { // everyone ticked today, then the most urgent of the rest up to the cap
            $room = max(0, $limit - count(array_filter($items, fn ($i) => $i['done'])));
            $kept = [];
            foreach ($items as $i) {
                if ($i['done'] || $room-- > 0) {
                    $kept[] = $i;
                }
            }
            $items = $kept;
        }

        return [
            'date'     => $date,
            'items'    => $items,
            'total'    => count($items),
            'done'     => count(array_filter($items, fn ($i) => $i['done'])),
            'limit'    => $limit,
            'eligible' => $eligible,              // due or overdue today, ticked or not
            'waiting'  => $eligible - count($items), // not on today's list: the next days'
        ];
    }

    /**
     * Ticks (or unticks) customers as followed up today. Only the merchant's own customers that are
     * due or overdue today are recorded (the cap only limits what is shown); returns how many changed.
     *
     * @param  list<int>  $customerIds
     */
    public function mark(int $merchantId, CarbonImmutable $today, array $habits, array $customerIds, bool $done, User $user): int
    {
        $date = $today->toDateString();
        $onList = collect($this->today($merchantId, $today, $habits, null)['items'])->keyBy('customer_id');
        $ids = array_values(array_filter(array_unique(array_map('intval', $customerIds)), fn ($id) => isset($onList[$id])));
        if (!$ids) {
            return 0;
        }
        if (!$done) {
            return CrmFollowUp::withoutGlobalScopes()->where('merchant_id', $merchantId)->where('follow_up_date', $date)
                ->whereIn('customer_id', $ids)->delete();
        }
        $now = now();
        $existing = CrmFollowUp::withoutGlobalScopes()->where('merchant_id', $merchantId)->where('follow_up_date', $date)
            ->whereIn('customer_id', $ids)->pluck('customer_id')->flip();
        $rows = [];
        foreach ($ids as $id) {
            if (!isset($existing[$id])) {
                $rows[] = [
                    'merchant_id' => $merchantId, 'customer_id' => $id, 'follow_up_date' => $date, 'habit_status' => $onList[$id]['status'],
                    'done_at' => $now, 'done_by' => $user->id, 'created_at' => $now, 'updated_at' => $now,
                ];
            }
        }
        foreach (array_chunk($rows, 500) as $chunk) {
            CrmFollowUp::withoutGlobalScopes()->insertOrIgnore($chunk); // two people ticking at once: one row
        }
        return count($rows);
    }

    /** Days before a customer followed up comes back: half their usual gap, 3 to 7 days */
    public static function againAfter(?float $avgGap): int
    {
        return (int) min(self::AGAIN_MAX_DAYS, max(self::AGAIN_MIN_DAYS, round(($avgGap ?? self::AGAIN_MAX_DAYS * 2) / 2)));
    }

    private function daysBetween(string $from, string $to): int
    {
        return (int) round((strtotime($to) - strtotime($from)) / 86400);
    }
}
