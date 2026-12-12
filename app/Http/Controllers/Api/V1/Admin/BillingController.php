<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\BillingInvoice;
use App\Models\Merchant;
use App\Models\MerchantAgreement;
use App\Models\PlatformSetting;
use App\Services\Billing\AgreementService;
use App\Services\Billing\CommissionCalculator;
use App\Services\Billing\InvoiceService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Hontal's billing view across merchants (super admin only): agreements, each merchant's monthly orders, eligible sales
 * and commission, and the monthly invoices with manual payment verification.
 */
class BillingController extends Controller
{
    public function __construct(
        private readonly AgreementService $agreements,
        private readonly InvoiceService $invoices,
        private readonly CommissionCalculator $calculator,
    ) {}

    public function overview(Request $request): JsonResponse
    {
        $period = $this->period($request);
        [$first, $last] = CommissionCalculator::monthBounds($period);
        $orders = DB::table('delivery_orders')->whereNull('deleted_at')->whereBetween('requested_delivery_date', [$first, $last])
            ->groupBy('merchant_id')->selectRaw('merchant_id, COUNT(*) n')->pluck('n', 'merchant_id');
        $agreements = MerchantAgreement::withoutGlobalScopes()->whereIn('status', ['active', 'ended', 'terminated'])
            ->where('starts_on', '<=', $last)->where(fn ($q) => $q->whereNull('ends_on')->orWhere('ends_on', '>=', $first))
            ->orderBy('starts_on')->get()->groupBy('merchant_id');
        $invoices = BillingInvoice::withoutGlobalScopes()->where('period', $period)->where('status', '!=', 'void')->get()->keyBy('agreement_id');

        $rows = Merchant::withoutGlobalScopes()->orderBy('company_name')->get(['id', 'company_name', 'merchant_type'])
            ->map(function ($m) use ($orders, $agreements, $invoices, $period) {
                $agreement = ($agreements[$m->id] ?? collect())->last(); // the latest that covers the month
                $row = ['merchant_id' => $m->id, 'merchant_name' => $m->company_name, 'merchant_type' => $m->merchant_type,
                    'orders' => (int) ($orders[$m->id] ?? 0), 'model' => $agreement?->model, 'agreement_id' => $agreement?->id,
                    'eligible_amount' => null, 'amount_due' => null, 'invoice' => null, 'estimate' => false];
                if (!$agreement) {
                    return $row;
                }
                $invoice = $invoices[$agreement->id] ?? null;
                if ($invoice) {
                    $row['eligible_amount'] = $agreement->isRevenueShare() ? (float) $invoice->eligible_amount : null;
                    $row['amount_due'] = $invoice->amount_due;
                    $row['invoice'] = ['id' => $invoice->id, 'number' => $invoice->number, 'status' => $invoice->status];
                } else {
                    $calc = $this->calculator->calculate($agreement, $period);
                    $row['eligible_amount'] = $agreement->isRevenueShare() ? $calc['eligible_amount'] : null;
                    $row['amount_due'] = $calc['amount_due'];
                    $row['estimate'] = true;
                }

                return $row;
            });

        return response()->json(['data' => ['period' => $period, 'merchants' => $rows]]);
    }

    public function merchant(Request $request, int $merchant): JsonResponse
    {
        $m = Merchant::withoutGlobalScopes()->findOrFail($merchant, ['id', 'company_name', 'merchant_type', 'timezone']);
        $period = $this->period($request);
        $all = MerchantAgreement::withoutGlobalScopes()->where('merchant_id', $m->id)->orderByDesc('starts_on')->orderByDesc('id')->get();
        $events = DB::table('merchant_agreement_events as e')->leftJoin('users as u', 'u.id', '=', 'e.user_id')
            ->whereIn('e.agreement_id', $all->pluck('id'))->orderByDesc('e.id')
            ->get(['e.agreement_id', 'e.action', 'e.changes', 'e.created_at', 'u.name as user'])->groupBy('agreement_id');
        $snapshots = DB::table('merchant_agreement_customers')->whereIn('agreement_id', $all->pluck('id'))
            ->groupBy('agreement_id')->selectRaw('agreement_id, COUNT(*) n')->pluck('n', 'agreement_id');

        $month = $all->filter(fn ($a) => CommissionCalculator::window($a, $period))->sortBy('starts_on')->values()
            ->map(function ($a) use ($period) {
                $calc = $this->calculator->calculate($a, $period);
                unset($calc['lines']);
                $invoice = BillingInvoice::withoutGlobalScopes()->where('agreement_id', $a->id)->where('period', $period)->where('status', '!=', 'void')->first();

                return ['agreement_id' => $a->id, 'model' => $a->model, 'calculation' => $calc,
                    'invoice' => $invoice ? $this->invoicePayload($invoice) : null, 'issuable' => $invoice ? null : $this->invoices->issuable($a, $period)];
            });

        return response()->json(['data' => [
            'merchant'   => $m,
            'period'     => $period,
            'sales'      => CommissionCalculator::salesSummary($m->id, $period),
            'month'      => $month,
            'agreements' => $all->map(fn ($a) => $this->agreementPayload($a) + [
                'existing_customers' => (int) ($snapshots[$a->id] ?? 0),
                'events' => ($events[$a->id] ?? collect())->map(fn ($e) => ['action' => $e->action, 'changes' => json_decode((string) $e->changes, true), 'at' => $e->created_at, 'user' => $e->user])->values(),
            ]),
            'invoices'   => BillingInvoice::withoutGlobalScopes()->where('merchant_id', $m->id)->orderByDesc('period')->orderByDesc('id')->get()
                ->map(fn ($i) => $this->invoicePayload($i)),
        ]]);
    }

    /** The month's calculation order by order (nothing is stored) */
    public function preview(Request $request, MerchantAgreement $agreement): JsonResponse
    {
        $period = $this->period($request);
        $calc = $this->calculator->calculate($agreement, $period);

        return response()->json(['data' => $calc + ['issuable' => $this->invoices->issuable($agreement, $period), 'reasons' => CommissionCalculator::REASONS]]);
    }

    public function storeAgreement(Request $request, int $merchant): JsonResponse
    {
        $m = Merchant::withoutGlobalScopes()->findOrFail($merchant);
        $agreement = $this->agreements->create($m->id, $this->validateAgreement($request, true), $request->user());

        return response()->json(['data' => $this->agreementPayload($agreement)], 201);
    }

    public function updateAgreement(Request $request, MerchantAgreement $agreement): JsonResponse
    {
        return response()->json(['data' => $this->agreementPayload($this->agreements->update($agreement, $this->validateAgreement($request, false), $request->user()))]);
    }

    public function activate(Request $request, MerchantAgreement $agreement): JsonResponse
    {
        return response()->json(['data' => $this->agreementPayload($this->agreements->activate($agreement, $request->user()))]);
    }

    public function end(Request $request, MerchantAgreement $agreement): JsonResponse
    {
        $data = $request->validate(['last_day' => 'required|date_format:Y-m-d', 'reason' => 'nullable|string|max:500']);

        return response()->json(['data' => $this->agreementPayload($this->agreements->end($agreement, $data['last_day'], $data['reason'] ?? null, $request->user()))]);
    }

    public function issue(Request $request, MerchantAgreement $agreement): JsonResponse
    {
        [$invoice, $created] = $this->invoices->issue($agreement, $this->period($request), $request->user());

        return response()->json(['data' => $this->invoicePayload($invoice), 'created' => $created], $created ? 201 : 200);
    }

    public function invoice(BillingInvoice $invoice): JsonResponse
    {
        return response()->json(['data' => $this->invoicePayload($invoice, true)]);
    }

    public function markPaid(Request $request, BillingInvoice $invoice): JsonResponse
    {
        $data = $request->validate(['paid_on' => 'required|date_format:Y-m-d', 'reference' => 'nullable|string|max:191']);

        return response()->json(['data' => $this->invoicePayload($this->invoices->markPaid($invoice, $data['paid_on'], $data['reference'] ?? null, $request->user()))]);
    }

    public function void(Request $request, BillingInvoice $invoice): JsonResponse
    {
        $data = $request->validate(['reason' => 'required|string|min:5|max:500']);

        return response()->json(['data' => $this->invoicePayload($this->invoices->void($invoice, $data['reason'], $request->user()))]);
    }

    public function settings(): JsonResponse
    {
        return response()->json(['data' => ['payment_instructions' => (string) PlatformSetting::get(InvoiceService::PAYMENT_SETTING, ''), 'fallback' => InvoiceService::PAYMENT_FALLBACK]]);
    }

    public function updateSettings(Request $request): JsonResponse
    {
        $data = $request->validate(['payment_instructions' => 'nullable|string|max:2000']);
        PlatformSetting::set(InvoiceService::PAYMENT_SETTING, trim((string) ($data['payment_instructions'] ?? '')), 'string', 'Payment instructions printed on Hontal Delivery invoices');

        return $this->settings();
    }

    private function validateAgreement(Request $request, bool $creating): array
    {
        $req = $creating ? 'required' : 'sometimes';

        return $request->validate([
            'model'              => "{$req}|in:revenue_share,subscription",
            'commission_rate'    => 'nullable|numeric|min:0.01|max:100',
            'monthly_fee'        => 'nullable|integer|min:1',
            'implementation_fee' => 'nullable|integer|min:0',
            'starts_on'          => "{$req}|date_format:Y-m-d",
            'ends_on'            => 'nullable|date_format:Y-m-d|after_or_equal:starts_on',
            'implementation_deposit_paid_on' => 'nullable|date_format:Y-m-d',
            'implementation_final_paid_on'   => 'nullable|date_format:Y-m-d',
            'reference'          => 'nullable|string|max:120',
            'notes'              => 'nullable|string|max:2000',
        ]);
    }

    private function period(Request $request): string
    {
        $period = (string) $request->input('month', '');

        return preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $period) ? $period : CarbonImmutable::now(config('app.timezone'))->format('Y-m');
    }

    public static function agreementPayload(MerchantAgreement $a): array
    {
        $today = CarbonImmutable::now(CommissionCalculator::timezone($a->merchant_id))->toDateString();

        return $a->only(['id', 'merchant_id', 'model', 'monthly_fee', 'implementation_fee', 'status', 'customer_scope', 'reference', 'notes']) + [
            'commission_rate' => $a->commission_rate !== null ? (float) $a->commission_rate : null,
            'starts_on' => $a->starts_on?->toDateString(), 'ends_on' => $a->ends_on?->toDateString(),
            'implementation_deposit_paid_on' => $a->implementation_deposit_paid_on?->toDateString(),
            'implementation_final_paid_on' => $a->implementation_final_paid_on?->toDateString(),
            'activated_at' => $a->activated_at?->toIso8601String(),
            // "active" on paper but past its end date: no longer billable for new days
            'effective_status' => $a->status === 'active' && $a->ends_on && $a->ends_on->toDateString() < $today ? 'expired'
                : ($a->status === 'active' && $a->starts_on->toDateString() > $today ? 'scheduled' : $a->status),
        ];
    }

    public static function invoicePayload(BillingInvoice $i, bool $full = false): array
    {
        $data = $i->only(['id', 'number', 'merchant_id', 'agreement_id', 'type', 'period', 'status', 'merchant_name', 'eligible_orders',
            'cancelled_orders', 'excluded_orders', 'amount_due', 'payment_instructions', 'client_reference', 'paid_reference', 'void_reason', 'replaces_invoice_id']) + [
            'period_start' => $i->period_start?->toDateString(), 'period_end' => $i->period_end?->toDateString(),
            'commission_rate' => $i->commission_rate !== null ? (float) $i->commission_rate : null,
            'eligible_amount' => (float) $i->eligible_amount,
            'issued_at' => $i->issued_at?->toIso8601String(), 'client_reported_at' => $i->client_reported_at?->toIso8601String(),
            'paid_on' => $i->paid_on?->toDateString(), 'verified_at' => $i->verified_at?->toIso8601String(), 'voided_at' => $i->voided_at?->toIso8601String(),
        ];
        if ($full) {
            $data['lines'] = $i->lines()->orderBy('delivery_date')->orderBy('order_id')->get()
                ->map(fn ($l) => $l->only(['order_id', 'order_number', 'customer_id', 'order_status', 'included', 'reason']) + [
                    'delivery_date' => $l->delivery_date?->toDateString(), 'amount' => (float) $l->amount])->all();
            $data['events'] = InvoiceService::events($i->id);
            $data['reasons'] = CommissionCalculator::REASONS;
        }

        return $data;
    }
}
