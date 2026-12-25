<?php

namespace App\Services\Billing;

use App\Models\BillingInvoice;
use App\Models\MerchantAgreement;
use App\Models\User;
use App\Services\FeatureManager;
use App\Services\WhatsApp\PhoneNumber;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Hontal's agreements with a merchant, and the onboarding of a revenue-share agreement.
 *
 * An agreement starts as a draft and bills nothing until Hontal activates it (the contract is signed); two activated
 * agreements of one merchant never overlap. Revenue share then goes through onboarding: Hontal configures, trains and
 * imports the merchant's existing customers (the import button is shown to the merchant only while Hontal turns it on),
 * reviews them and locks the customer baseline, and records the customer-acquisition (WA Ads) launch. Customers in the
 * baseline are never commissionable under that agreement; customers first recorded after the lock are. A renewal that
 * starts the day after the previous revenue-share agreement ends keeps that baseline; one after a gap needs a new lock.
 * Every change is written to merchant_agreement_events; import visibility changes to merchant_admin_events.
 *
 * Pricing v2: a new revenue-share agreement counts every delivery order (commission_basis all_delivery, no baseline) and
 * its setup fee (Rp1.000.000 per location) is invoiced once or in 3 instalments (setup_plan). Agreements made before
 * keep the old basis (new_customers); the subscription model stays available for special deals.
 */
class AgreementService
{
    public const DEFAULT_RATE = 5.0;

    public const DEFAULT_MONTHLY_FEE = 2000000;

    public const DEFAULT_IMPLEMENTATION_FEE = 1000000;

    public const IMPORT_FEATURE = 'legacy_customer_import';

    /** Fields Hontal may still change once an agreement is active (dates that are already billed are protected) */
    private const EDITABLE_WHEN_ACTIVE = ['ends_on', 'reference', 'notes', 'implementation_deposit_paid_on', 'implementation_final_paid_on',
        'onboarding_started_on', 'acquisition_launched_on', 'setup_plan'];

    public function __construct(private readonly FeatureManager $features) {}

    public function create(int $merchantId, array $data, User $user): MerchantAgreement
    {
        $revenueShare = $data['model'] === MerchantAgreement::MODEL_REVENUE_SHARE;
        $agreement = MerchantAgreement::create([
            'merchant_id'        => $merchantId,
            'model'              => $data['model'],
            'commission_rate'    => $revenueShare ? ($data['commission_rate'] ?? self::DEFAULT_RATE) : null,
            'commission_basis'   => $revenueShare ? ($data['commission_basis'] ?? MerchantAgreement::BASIS_ALL_DELIVERY) : MerchantAgreement::BASIS_NEW_CUSTOMERS,
            'monthly_fee'        => $revenueShare ? null : ($data['monthly_fee'] ?? self::DEFAULT_MONTHLY_FEE),
            'implementation_fee' => $data['implementation_fee'] ?? self::DEFAULT_IMPLEMENTATION_FEE,
            'setup_plan'         => array_key_exists('setup_plan', $data) ? $data['setup_plan'] : MerchantAgreement::SETUP_INSTALMENTS,
            'starts_on'          => $data['starts_on'],
            'ends_on'            => $data['ends_on'] ?? null,
            'status'             => 'draft',
            'onboarding_started_on'          => $data['onboarding_started_on'] ?? null,
            'implementation_deposit_paid_on' => $data['implementation_deposit_paid_on'] ?? null,
            'implementation_final_paid_on'   => $data['implementation_final_paid_on'] ?? null,
            'reference'          => $data['reference'] ?? null,
            'notes'              => $data['notes'] ?? null,
            'created_by'         => $user->id,
        ]);
        $this->log($agreement, 'created', $agreement->only(['model', 'commission_rate', 'commission_basis', 'monthly_fee', 'implementation_fee', 'setup_plan', 'starts_on', 'ends_on']), $user);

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
                throw ValidationException::withMessages(['agreement' => 'An active agreement only allows changing the end date, onboarding dates, reference, notes and implementation payments; '
                    . 'end it and create a new one to change ' . implode(', ', $blocked) . '.']);
            }
            if (array_key_exists('ends_on', $data) && $data['ends_on']) {
                $this->assertNotBeforeInvoiced($agreement, $data['ends_on']);
            }
        }
        $current = ['setup_plan' => $agreement->setup_plan, 'implementation_fee' => $agreement->implementation_fee, 'starts_on' => $agreement->starts_on?->toDateString()];
        $setupChanged = collect($current)->contains(fn ($value, $key) => array_key_exists($key, $data) && (string) $data[$key] !== (string) $value);
        if ($setupChanged && BillingInvoice::withoutGlobalScopes()->where('agreement_id', $agreement->id)->where('type', BillingInvoice::TYPE_SETUP)->where('status', '!=', 'void')->exists()) {
            throw ValidationException::withMessages(['setup_plan' => 'A setup invoice has been issued; void it first to change the setup fee, plan or start date.']);
        }
        if (isset($data['model']) && $data['model'] !== $agreement->model) {
            $revenueShare = $data['model'] === MerchantAgreement::MODEL_REVENUE_SHARE;
            $data['commission_rate'] = $revenueShare ? ($data['commission_rate'] ?? self::DEFAULT_RATE) : null;
            $data['monthly_fee'] = $revenueShare ? null : ($data['monthly_fee'] ?? self::DEFAULT_MONTHLY_FEE);
            if (!$revenueShare) {
                $data['commission_basis'] = MerchantAgreement::BASIS_NEW_CUSTOMERS;
            }
        }
        $before = $agreement->only(array_keys($data));
        $agreement->fill($data);
        $changes = array_intersect_key($agreement->getDirty(), $data);
        if ($changes) {
            if ($agreement->status === 'active' && array_key_exists('ends_on', $changes)) {
                $this->assertNoOverlap($agreement); // an extension before expiry continues the same agreement
            }
            $agreement->save();
            CommissionableAmount::forgetCache($agreement->merchant_id);
            $this->log($agreement, 'updated', ['from' => array_intersect_key($before, $changes), 'to' => $changes], $user);
        }

        return $agreement->fresh();
    }

    /** Draft → active (signed). A revenue-share renewal without a gap keeps the previous agreement's baseline. */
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

            $inherited = null;
            if ($agreement->isRevenueShare() && !$agreement->isAllDelivery()) {
                $previous = MerchantAgreement::withoutGlobalScopes()->where('merchant_id', $agreement->merchant_id)
                    ->where('id', '!=', $agreement->id)->where('model', MerchantAgreement::MODEL_REVENUE_SHARE)
                    ->whereIn('status', ['active', 'ended', 'terminated'])->whereNotNull('baseline_locked_at')
                    ->where('ends_on', $agreement->starts_on->copy()->subDay()->toDateString())->first();
                if ($previous) {
                    DB::statement('INSERT INTO merchant_agreement_customers (agreement_id, customer_id, phone_wa, reason, created_at)
                        SELECT ?, customer_id, phone_wa, ?, ? FROM merchant_agreement_customers WHERE agreement_id = ?',
                        [$agreement->id, 'inherited', now(), $previous->id]);
                    $agreement->fill(['baseline_inherited_from' => $previous->id, 'baseline_created_at' => $previous->baseline_created_at,
                        'baseline_locked_at' => $previous->baseline_locked_at, 'baseline_locked_by' => $previous->baseline_locked_by,
                        'acquisition_launched_on' => $previous->acquisition_launched_on, 'onboarding_started_on' => $previous->onboarding_started_on]);
                    $inherited = $previous->id;
                }
            }
            $agreement->status = 'active';
            $agreement->activated_at = now();
            $agreement->activated_by = $user->id;
            $agreement->save();
            CommissionableAmount::forgetCache($agreement->merchant_id);
            $this->log($agreement, 'activated', ['baseline_inherited_from' => $inherited], $user);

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
        CommissionableAmount::forgetCache($agreement->merchant_id);
        $this->log($agreement, $agreement->status, ['last_day' => $lastDay, 'planned_end' => $planned, 'reason' => $reason], $user);

        return $agreement;
    }

    /** What the baseline would hold now: the merchant's customers, phones, duplicates (or what the locked baseline holds) */
    public function baselineReview(MerchantAgreement $agreement): array
    {
        $customers = DB::table('customers')->where('merchant_id', $agreement->merchant_id)->whereNull('deleted_at')->get(['id', 'phone', 'created_at']);
        $phones = $customers->map(fn ($c) => PhoneNumber::toWaId($c->phone));
        $dupes = $phones->filter()->countBy()->filter(fn ($n) => $n > 1);
        $onboardingFrom = $agreement->onboarding_started_on?->toDateString();

        return [
            'customers'           => $customers->count(),
            'with_phone'          => $phones->filter()->count(),
            'without_phone'       => $customers->filter(fn ($c) => trim((string) $c->phone) === '')->count(),
            'invalid_phone'       => $customers->filter(fn ($c, $i) => trim((string) $c->phone) !== '' && $phones[$i] === null)->count(),
            'duplicate_phones'    => $dupes->count(),
            'customers_in_duplicates' => (int) $dupes->sum(),
            'added_since_onboarding' => $onboardingFrom ? $customers->filter(fn ($c) => substr((string) $c->created_at, 0, 10) >= $onboardingFrom)->count() : null,
            'import_visible'      => $this->features->isEnabled($agreement->merchant_id, self::IMPORT_FEATURE),
            'locked'              => $agreement->baselineLocked(),
            'baseline_customers'  => DB::table('merchant_agreement_customers')->where('agreement_id', $agreement->id)->count(),
        ];
    }

    /** Onboarding: the baseline review starts (its creation date) */
    public function startBaseline(MerchantAgreement $agreement, User $user): MerchantAgreement
    {
        $this->assertOnboardable($agreement);
        if (!$agreement->baseline_created_at) {
            $agreement->update(['baseline_created_at' => now()]);
            $this->log($agreement, 'baseline_started', $this->baselineReview($agreement), $user);
        }

        return $agreement;
    }

    /**
     * Locks the baseline: every customer the merchant has now (deleted ones too, so a returning customer still matches by
     * phone) becomes an existing customer for this agreement; the merchant's import button is hidden again.
     */
    public function lockBaseline(MerchantAgreement $agreement, string $acquisitionLaunchOn, User $user): MerchantAgreement
    {
        return DB::transaction(function () use ($agreement, $acquisitionLaunchOn, $user) {
            $agreement = MerchantAgreement::withoutGlobalScopes()->lockForUpdate()->findOrFail($agreement->id);
            $this->assertOnboardable($agreement);
            $review = $this->baselineReview($agreement);
            $count = 0;
            DB::table('customers')->where('merchant_id', $agreement->merchant_id)->orderBy('id')->select(['id', 'phone'])
                ->chunk(1000, function ($chunk) use ($agreement, &$count) {
                    DB::table('merchant_agreement_customers')->insertOrIgnore($chunk->map(fn ($c) => [
                        'agreement_id' => $agreement->id, 'customer_id' => $c->id, 'phone_wa' => PhoneNumber::toWaId($c->phone),
                        'reason' => 'baseline', 'created_at' => now(),
                    ])->all());
                    $count += $chunk->count();
                });
            $agreement->update(['baseline_created_at' => $agreement->baseline_created_at ?? now(), 'baseline_locked_at' => now(),
                'baseline_locked_by' => $user->id, 'acquisition_launched_on' => $acquisitionLaunchOn]);
            $this->log($agreement, 'baseline_locked', ['customers' => $count, 'acquisition_launched_on' => $acquisitionLaunchOn] + $review, $user);
            if ($this->features->isEnabled($agreement->merchant_id, self::IMPORT_FEATURE)) {
                $this->setCustomerImport($agreement->merchant_id, false, 'Customer baseline locked', $user);
            }

            return $agreement;
        });
    }

    /** An exceptional correction of a locked baseline by Hontal, always with a reason */
    public function correctBaseline(MerchantAgreement $agreement, string $action, array $customerIds, string $reason, User $user): int
    {
        if (!$agreement->baselineLocked()) {
            throw ValidationException::withMessages(['baseline' => 'The baseline is not locked yet.']);
        }
        $customers = DB::table('customers')->where('merchant_id', $agreement->merchant_id)->whereIn('id', $customerIds)->get(['id', 'phone']);
        if ($action === 'add') {
            $changed = DB::table('merchant_agreement_customers')->insertOrIgnore($customers->map(fn ($c) => [
                'agreement_id' => $agreement->id, 'customer_id' => $c->id, 'phone_wa' => PhoneNumber::toWaId($c->phone), 'reason' => 'correction', 'created_at' => now(),
            ])->all());
        } else {
            $changed = DB::table('merchant_agreement_customers')->where('agreement_id', $agreement->id)->whereIn('customer_id', $customers->pluck('id'))->delete();
        }
        $this->log($agreement, 'baseline_corrected', ['action' => $action, 'customer_ids' => $customers->pluck('id')->all(), 'changed' => $changed, 'reason' => $reason], $user);

        return $changed;
    }

    /**
     * Shows or hides the customer import button for a merchant (Hontal only), recorded with who, when and why. Records
     * imported after a baseline is locked are not existing customers: they count as new unless they match by phone.
     */
    public function setCustomerImport(int $merchantId, bool $enabled, ?string $reason, User $user): array
    {
        $old = $this->features->isEnabled($merchantId, self::IMPORT_FEATURE);
        if ($old !== $enabled) {
            $enabled ? $this->features->enable($merchantId, self::IMPORT_FEATURE) : $this->features->disable($merchantId, self::IMPORT_FEATURE);
            DB::table('merchant_admin_events')->insert([
                'merchant_id' => $merchantId, 'setting' => self::IMPORT_FEATURE, 'old_value' => $old ? 'on' : 'off', 'new_value' => $enabled ? 'on' : 'off',
                'reason' => $reason, 'user_id' => $user->id, 'created_at' => now(),
            ]);
        }

        return ['enabled' => $enabled, 'changed' => $old !== $enabled, 'baseline_locked' => $this->hasLockedBaseline($merchantId)];
    }

    public function hasLockedBaseline(int $merchantId): bool
    {
        $today = CarbonImmutable::now(CommissionCalculator::timezone($merchantId))->toDateString();

        return MerchantAgreement::withoutGlobalScopes()->where('merchant_id', $merchantId)->where('status', 'active')
            ->where('model', MerchantAgreement::MODEL_REVENUE_SHARE)->whereNotNull('baseline_locked_at')
            ->where(fn ($q) => $q->whereNull('ends_on')->orWhere('ends_on', '>=', $today))->exists();
    }

    /**
     * Duplicate customers merged into one record: a baseline that held any of the duplicates also holds the record they
     * were merged into, so merging never turns an existing customer into a new one.
     */
    public static function customersMerged(int $merchantId, int $primaryId, array $duplicateIds): void
    {
        $agreements = DB::table('merchant_agreement_customers as s')
            ->join('merchant_agreements as a', 'a.id', '=', 's.agreement_id')
            ->where('a.merchant_id', $merchantId)->whereIn('s.customer_id', $duplicateIds)
            ->distinct()->pluck('s.agreement_id');
        $phone = PhoneNumber::toWaId(DB::table('customers')->where('id', $primaryId)->value('phone'));
        foreach ($agreements as $agreementId) {
            DB::table('merchant_agreement_customers')->insertOrIgnore([
                'agreement_id' => $agreementId, 'customer_id' => $primaryId, 'phone_wa' => $phone, 'reason' => 'merged', 'created_at' => now(),
            ]);
        }
    }

    private function assertOnboardable(MerchantAgreement $agreement): void
    {
        if (!$agreement->isRevenueShare() || $agreement->status !== 'active') {
            throw ValidationException::withMessages(['baseline' => 'Only an active revenue-share agreement has a customer baseline.']);
        }
        if ($agreement->isAllDelivery()) {
            throw ValidationException::withMessages(['baseline' => 'An agreement on every delivery order has no customer baseline.']);
        }
        if ($agreement->baselineLocked()) {
            throw ValidationException::withMessages(['baseline' => 'The baseline is already locked; use a correction instead.']);
        }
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
        $billedTo = BillingInvoice::withoutGlobalScopes()->where('agreement_id', $agreement->id)->where('status', '!=', 'void')
            ->where('type', '!=', BillingInvoice::TYPE_SETUP)->max('period_end'); // setup instalments are not monthly billing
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
