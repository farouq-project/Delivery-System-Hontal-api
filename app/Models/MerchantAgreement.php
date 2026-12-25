<?php

namespace App\Models;

use App\Models\Scopes\MerchantScope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A merchant's commercial agreement with Hontal: revenue share (a commission on eligible orders) or a monthly
 * subscription. Billing only exists for a merchant that has one, set up and activated by Hontal; past agreements are
 * kept (ended or terminated), never overwritten. Revenue share also needs its customer baseline: the merchant's
 * customers when Hontal locks it at the end of onboarding, before customer acquisition (WA Ads) starts.
 */
class MerchantAgreement extends Model
{
    public const MODEL_REVENUE_SHARE = 'revenue_share';

    public const MODEL_SUBSCRIPTION = 'subscription';

    /** Revenue share on customers that are not in the baseline (the old rule; every agreement made before pricing v2) */
    public const BASIS_NEW_CUSTOMERS = 'new_customers';

    /** Revenue share on every delivery order (pricing v2; the default for new agreements) */
    public const BASIS_ALL_DELIVERY = 'all_delivery';

    public const SETUP_SINGLE = 'single';

    public const SETUP_INSTALMENTS = 'instalments';

    protected static function booted(): void
    {
        static::addGlobalScope(new MerchantScope());
    }

    protected $fillable = [
        'merchant_id', 'model', 'commission_rate', 'monthly_fee', 'implementation_fee', 'starts_on', 'ends_on', 'status',
        'onboarding_started_on', 'baseline_created_at', 'baseline_locked_at', 'baseline_locked_by', 'acquisition_launched_on',
        'baseline_inherited_from', 'implementation_deposit_paid_on', 'implementation_final_paid_on', 'reference', 'notes',
        'activated_at', 'activated_by', 'ended_at', 'ended_by', 'created_by', 'commission_basis', 'setup_plan',
    ];

    protected $casts = [
        'commission_rate'                => 'decimal:2',
        'monthly_fee'                    => 'integer',
        'implementation_fee'             => 'integer',
        'starts_on'                      => 'date:Y-m-d',
        'ends_on'                        => 'date:Y-m-d',
        'implementation_deposit_paid_on' => 'date:Y-m-d',
        'implementation_final_paid_on'   => 'date:Y-m-d',
        'onboarding_started_on'          => 'date:Y-m-d',
        'acquisition_launched_on'        => 'date:Y-m-d',
        'baseline_created_at'            => 'datetime',
        'baseline_locked_at'             => 'datetime',
        'activated_at'                   => 'datetime',
        'ended_at'                       => 'datetime',
    ];

    public function merchant(): BelongsTo
    {
        return $this->belongsTo(Merchant::class);
    }

    public function invoices(): HasMany
    {
        return $this->hasMany(BillingInvoice::class, 'agreement_id');
    }

    public function isRevenueShare(): bool
    {
        return $this->model === self::MODEL_REVENUE_SHARE;
    }

    /** Revenue share on every delivery order: no customer baseline */
    public function isAllDelivery(): bool
    {
        return $this->isRevenueShare() && $this->commission_basis === self::BASIS_ALL_DELIVERY;
    }

    /**
     * How the setup fee is invoiced: once (the whole fee in the first month) or in 3 instalments in the agreement's
     * first three months, 40% / 30% / 30% (Rp400.000 / 300.000 / 300.000 of Rp1.000.000), adding up to the fee exactly.
     *
     * @return list<array{installment: int|null, period: string, amount: int}>
     */
    public function setupSchedule(): array
    {
        $fee = (int) $this->implementation_fee;
        if (!$this->setup_plan || $fee <= 0 || !$this->starts_on) {
            return [];
        }
        $month = $this->starts_on->copy()->startOfMonth();
        if ($this->setup_plan === self::SETUP_SINGLE) {
            return [['installment' => null, 'period' => $month->format('Y-m'), 'amount' => $fee]];
        }
        $later = (int) round($fee * 0.3, 0, PHP_ROUND_HALF_UP);
        $amounts = [$fee - 2 * $later, $later, $later];

        return array_map(fn ($i) => ['installment' => $i + 1, 'period' => $month->copy()->addMonthsNoOverflow($i)->format('Y-m'), 'amount' => $amounts[$i]], [0, 1, 2]);
    }

    /** Has been active (so it can be billed for the months it covered), whether or not it has ended since */
    public function wasActivated(): bool
    {
        return in_array($this->status, ['active', 'ended', 'terminated'], true);
    }

    /** Revenue share bills nothing until the customer baseline is locked during onboarding */
    public function baselineLocked(): bool
    {
        return $this->baseline_locked_at !== null;
    }

    /** The last day it covers: the end date, or the day it was terminated; null while open-ended */
    public function lastDay(): ?string
    {
        return $this->ends_on?->toDateString();
    }
}
