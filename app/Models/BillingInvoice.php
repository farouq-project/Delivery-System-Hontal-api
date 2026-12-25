<?php

namespace App\Models;

use App\Models\Scopes\MerchantScope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A monthly invoice from Hontal to a merchant: the commission on that month's eligible orders, or the subscription fee.
 * Its figures and order lines are frozen when it is issued; a correction voids it and issues a replacement.
 */
class BillingInvoice extends Model
{
    public const TYPE_COMMISSION = 'commission';

    public const TYPE_SUBSCRIPTION = 'subscription';

    /** The setup fee, once or one of its instalments (installment 1-3); not a monthly invoice */
    public const TYPE_SETUP = 'setup';

    protected static function booted(): void
    {
        static::addGlobalScope(new MerchantScope());
    }

    protected $fillable = [
        'number', 'merchant_id', 'agreement_id', 'type', 'period', 'period_start', 'period_end', 'status', 'active_slot',
        'merchant_name', 'commission_rate', 'eligible_orders', 'eligible_amount', 'cancelled_orders', 'excluded_orders',
        'amount_due', 'bank_name', 'bank_account_holder', 'bank_account_number', 'payment_instructions', 'issued_at', 'issued_by', 'client_reference', 'client_reported_at',
        'paid_on', 'paid_reference', 'verified_at', 'verified_by', 'voided_at', 'voided_by', 'void_reason',
        'replaces_invoice_id', 'installment',
    ];

    protected $casts = [
        'period_start'       => 'date:Y-m-d',
        'period_end'         => 'date:Y-m-d',
        'commission_rate'    => 'decimal:2',
        'eligible_amount'    => 'decimal:2',
        'amount_due'         => 'integer',
        'installment'        => 'integer',
        'issued_at'          => 'datetime',
        'client_reported_at' => 'datetime',
        'paid_on'            => 'date:Y-m-d',
        'verified_at'        => 'datetime',
        'voided_at'          => 'datetime',
    ];

    public function agreement(): BelongsTo
    {
        return $this->belongsTo(MerchantAgreement::class, 'agreement_id')->withoutGlobalScopes();
    }

    public function lines(): HasMany
    {
        return $this->hasMany(BillingInvoiceLine::class, 'invoice_id');
    }
}
