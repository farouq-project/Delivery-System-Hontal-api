<?php

namespace App\Services\Billing;

use App\Models\BillingInvoice;
use App\Models\MerchantAgreement;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Hontal's agreements with a merchant. An agreement starts as a draft and bills nothing until Hontal activates it; two
 * activated agreements of one merchant never overlap (revenue share and subscription are never charged together); an
 * ended agreement is kept with its invoices. Every change is written to merchant_agreement_events.
 */
class AgreementService
{
    public const DEFAULT_RATE = 5.0;

    public const DEFAULT_MONTHLY_FEE = 2000000;

    public const DEFAULT_IMPLEMENTATION_FEE = 3000000;

    /** Fields Hontal may still change once an agreement is active (dates that are already billed are protected) */
    private const EDITABLE_WHEN_ACTIVE = ['ends_on', 'reference', 'notes', 'implementation_deposit_paid_on', 'implementation_final_paid_on'];

    public function create(int $merchantId, array $data, User $user): MerchantAgreement
    {
        $revenueShare = $data['model'] === MerchantAgreement::MODEL_REVENUE_SHARE;
        $agreement = MerchantAgreement::create([
            'merchant_id'        => $merchantId,
            'model'              => $data['model'],
            'commission_rate'    => $revenueShare ? ($data['commission_rate'] ?? self::DEFAULT_RATE) : null,
            'monthly_fee'        => $revenueShare ? null : ($data['monthly_fee'] ?? self::DEFAULT_MONTHLY_FEE),
            'implementation_fee' => $data['implementation_fee'] ?? self::DEFAULT_IMPLEMENTATION_FEE,
            'starts_on'          => $data['starts_on'],
            'ends_on'            => $data['ends_on'] ?? null,
            'status'             => 'draft',
            'implementation_deposit_paid_on' => $data['implementation_deposit_paid_on'] ?? null,
            'implementation_final_paid_on'   => $data['implementation_final_paid_on'] ?? null,
            'reference'          => $data['reference'] ?? null,
            'notes'              => $data['notes'] ?? null,
            'created_by'         => $user->id,
        ]);
        $this->log($agreement, 'created', $agreement->only(['model', 'commission_rate', 'monthly_fee', 'starts_on', 'ends_on']), $user);

        return $agreement;
    }

    public function update(MerchantAgreement $agreement, array $data, User $user): MerchantAgreement
    {
        if (in_array($agreement->status, ['ended', 'terminated'], true)) {
            throw ValidationException::withMessages(['agreement' => 'An ended agreement cannot be changed; create a new agreement instead.']);
        }
        if ($agreement->status === 'active') {
            $blocked = array_diff(array_keys($data), self::EDITABLE_WHEN_ACTIVE);
            if ($blocked) {
                throw ValidationException::withMessages(['agreement' => 'An active agreement only allows changing the end date, reference, notes and implementation payments; '
                    . 'end it and create a new one to change ' . implode(', ', $blocked) . '.']);
            }
            if (array_key_exists('ends_on', $data) && $data['ends_on']) {
                $this->assertNotBeforeInvoiced($agreement, $data['ends_on']);
            }
        }
        if (isset($data['model']) && $data['model'] !== $agreement->model) {
            $revenueShare = $data['model'] === MerchantAgreement::MODEL_REVENUE_SHARE;
            $data['commission_rate'] = $revenueShare ? ($data['commission_rate'] ?? self::DEFAULT_RATE) : null;
            $data['monthly_fee'] = $revenueShare ? null : ($data['monthly_fee'] ?? self::DEFAULT_MONTHLY_FEE);
        }
        $before = $agreement->only(array_keys($data));
        $agreement->fill($data);
        $changes = array_intersect_key($agreement->getDirty(), $data);
        if ($changes) {
            if ($agreement->status === 'active' && array_key_exists('ends_on', $changes)) {
                $this->assertNoOverlap($agreement);
            }
            $agreement->save();
            $this->log($agreement, 'updated', ['from' => array_intersect_key($before, $changes), 'to' => $changes], $user);
        }

        return $agreement->fresh();
    }

    /** Draft → active. A merchant's later revenue-share agreement only bills customers that are new since it started. */
    public function activate(MerchantAgreement $agreement, User $user): MerchantAgreement
    {
        return DB::transaction(function () use ($agreement, $user) {
            $agreement = MerchantAgreement::withoutGlobalScopes()->lockForUpdate()->findOrFail($agreement->id);
            if ($agreement->status !== 'draft') {
                throw ValidationException::withMessages(['agreement' => 'Only a draft agreement can be activated.']);
            }
            if ($agreement->isRevenueShare() && !((float) $agreement->commission_rate > 0)) {
                throw ValidationException::withMessages(['commission_rate' => 'Set the commission rate first.']);
            }
            if (!$agreement->isRevenueShare() && !($agreement->monthly_fee > 0)) {
                throw ValidationException::withMessages(['monthly_fee' => 'Set the monthly fee first.']);
            }
            $this->assertNoOverlap($agreement);

            $snapshot = 0;
            if ($agreement->isRevenueShare()) {
                $earlier = MerchantAgreement::withoutGlobalScopes()->where('merchant_id', $agreement->merchant_id)
                    ->where('id', '!=', $agreement->id)->where('model', MerchantAgreement::MODEL_REVENUE_SHARE)
                    ->whereIn('status', ['active', 'ended', 'terminated'])->exists();
                $agreement->customer_scope = $earlier ? MerchantAgreement::SCOPE_NEW_ONLY : MerchantAgreement::SCOPE_ALL;
                if ($earlier) {
                    $snapshot = $this->snapshotExistingCustomers($agreement);
                }
            }
            $agreement->status = 'active';
            $agreement->activated_at = now();
            $agreement->activated_by = $user->id;
            $agreement->save();
            $this->log($agreement, 'activated', ['customer_scope' => $agreement->customer_scope, 'existing_customers' => $snapshot], $user);

            return $agreement;
        });
    }

    /** Ends an active agreement on a date (its last billed day); "terminated" when it stops before its planned end. */
    public function end(MerchantAgreement $agreement, string $lastDay, ?string $reason, User $user): MerchantAgreement
    {
        if ($agreement->status !== 'active') {
            throw ValidationException::withMessages(['agreement' => 'Only an active agreement can be ended.']);
        }
        if ($lastDay < $agreement->starts_on->toDateString()) {
            throw ValidationException::withMessages(['ends_on' => 'The last day cannot be before the agreement started.']);
        }
        $this->assertNotBeforeInvoiced($agreement, $lastDay);
        $planned = $agreement->lastDay();
        $agreement->update([
            'ends_on'  => $lastDay,
            'status'   => $planned !== null && $lastDay >= $planned ? 'ended' : 'terminated',
            'ended_at' => now(),
            'ended_by' => $user->id,
        ]);
        $this->log($agreement, $agreement->status, ['last_day' => $lastDay, 'planned_end' => $planned, 'reason' => $reason], $user);

        return $agreement;
    }

    /**
     * Duplicate customers merged into one record: a later revenue-share agreement that counted any of the duplicates as
     * existing also counts the record they were merged into, so merging never turns an existing customer into a new one.
     */
    public static function customersMerged(int $merchantId, int $primaryId, array $duplicateIds): void
    {
        $agreements = DB::table('merchant_agreement_customers as s')
            ->join('merchant_agreements as a', 'a.id', '=', 's.agreement_id')
            ->where('a.merchant_id', $merchantId)->whereIn('s.customer_id', $duplicateIds)
            ->distinct()->pluck('s.agreement_id');
        foreach ($agreements as $agreementId) {
            DB::table('merchant_agreement_customers')->insertOrIgnore([
                'agreement_id' => $agreementId, 'customer_id' => $primaryId, 'reason' => 'merged', 'created_at' => now(),
            ]);
        }
    }

    /** The merchant's customers created before the agreement's first day (in the merchant's time zone), deleted ones included */
    private function snapshotExistingCustomers(MerchantAgreement $agreement): int
    {
        $tz = CommissionCalculator::timezone($agreement->merchant_id);
        $before = CarbonImmutable::parse($agreement->starts_on->toDateString(), $tz)->startOfDay()
            ->setTimezone(config('app.timezone'))->toDateTimeString();
        $count = 0;
        DB::table('customers')->where('merchant_id', $agreement->merchant_id)->where('created_at', '<', $before)
            ->orderBy('id')->select('id')->chunk(1000, function ($chunk) use ($agreement, &$count) {
                DB::table('merchant_agreement_customers')->insertOrIgnore($chunk->map(fn ($c) => [
                    'agreement_id' => $agreement->id, 'customer_id' => $c->id, 'reason' => 'existing', 'created_at' => now(),
                ])->all());
                $count += $chunk->count();
            });

        return $count;
    }

    private function assertNoOverlap(MerchantAgreement $agreement): void
    {
        $start = $agreement->starts_on->toDateString();
        $end = $agreement->ends_on?->toDateString();
        $overlap = MerchantAgreement::withoutGlobalScopes()->where('merchant_id', $agreement->merchant_id)
            ->where('id', '!=', $agreement->id)->whereIn('status', ['active', 'ended', 'terminated'])
            ->where(fn ($q) => $q->whereNull('ends_on')->orWhere('ends_on', '>=', $start))
            ->when($end, fn ($q) => $q->where('starts_on', '<=', $end))
            ->first();
        if ($overlap) {
            throw ValidationException::withMessages(['agreement' => "It overlaps agreement #{$overlap->id} ({$overlap->model}, from "
                . $overlap->starts_on->toDateString() . ($overlap->ends_on ? ' to ' . $overlap->ends_on->toDateString() : '') . '). End that one first.']);
        }
    }

    private function assertNotBeforeInvoiced(MerchantAgreement $agreement, string $lastDay): void
    {
        $billedTo = BillingInvoice::withoutGlobalScopes()->where('agreement_id', $agreement->id)->where('status', '!=', 'void')->max('period_end');
        if ($billedTo && $lastDay < substr((string) $billedTo, 0, 10)) {
            throw ValidationException::withMessages(['ends_on' => 'Invoices already cover up to ' . substr((string) $billedTo, 0, 10) . '; void them first to end earlier.']);
        }
    }

    private function log(MerchantAgreement $agreement, string $action, array $changes, ?User $user): void
    {
        DB::table('merchant_agreement_events')->insert([
            'agreement_id' => $agreement->id, 'merchant_id' => $agreement->merchant_id, 'action' => $action,
            'changes' => json_encode($changes), 'user_id' => $user?->id, 'created_at' => now(),
        ]);
    }
}
