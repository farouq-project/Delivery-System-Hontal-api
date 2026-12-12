<?php

namespace App\Models;

use App\Models\Scopes\MerchantScope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A merchant's commercial agreement with Hontal: revenue share (a commission on eligible orders) or a monthly
 * subscription. Billing only exists for a merchant that has one, set up and activated by Hontal; past agreements are
 * kept (ended or terminated), never overwritten.
 */
class MerchantAgreement extends Model
{
    public const MODEL_REVENUE_SHARE = 'revenue_share';

    public const MODEL_SUBSCRIPTION = 'subscription';

    public const SCOPE_ALL = 'all';

    public const SCOPE_NEW_ONLY = 'new_only';

    protected static function booted(): void
    {
        static::addGlobalScope(new MerchantScope());
    }

    protected $fillable = [
        'merchant_id', 'model', 'commission_rate', 'monthly_fee', 'implementation_fee', 'starts_on', 'ends_on', 'status',
        'customer_scope', 'implementation_deposit_paid_on', 'implementation_final_paid_on', 'reference', 'notes',
        'activated_at', 'activated_by', 'ended_at', 'ended_by', 'created_by',
    ];

    protected $casts = [
        'commission_rate'                => 'decimal:2',
        'monthly_fee'                    => 'integer',
        'implementation_fee'             => 'integer',
        'starts_on'                      => 'date:Y-m-d',
        'ends_on'                        => 'date:Y-m-d',
        'implementation_deposit_paid_on' => 'date:Y-m-d',
        'implementation_final_paid_on'   => 'date:Y-m-d',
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

    /** Has been active (so it can be billed for the months it covered), whether or not it has ended since */
    public function wasActivated(): bool
    {
        return in_array($this->status, ['active', 'ended', 'terminated'], true);
    }

    /** The last day it covers: the end date, or the day it was terminated; null while open-ended */
    public function lastDay(): ?string
    {
        return $this->ends_on?->toDateString();
    }
}
