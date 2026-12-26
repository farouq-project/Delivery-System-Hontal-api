<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\V1\Admin\BillingController;
use App\Http\Controllers\Controller;
use App\Models\BillingInvoice;
use App\Models\MerchantAgreement;
use App\Services\Billing\CommissionCalculator;
use App\Services\Billing\InvoiceService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * A merchant's own sales summary and its billing with Hontal: the agreement, this month's commission so far and the
 * invoices. Sales: owner, admin (dispatcher) and ops. Agreement, commission and invoices: the owner only.
 */
class MerchantBillingController extends Controller
{
    private const BILLING_ROLES = ['merchant_owner', 'developer', 'super_admin'];

    public function __construct(private readonly CommissionCalculator $calculator, private readonly InvoiceService $invoices) {}

    public function summary(Request $request): JsonResponse
    {
        $mid = $this->merchantId($request);
        if (!$mid) {
            return response()->json(['message' => 'No merchant context.'], 403);
        }

        return response()->json(['data' => CommissionCalculator::salesSummary($mid, $this->period($request, $mid))]);
    }

    public function account(Request $request): JsonResponse
    {
        if ($denied = $this->denyBilling($request)) {
            return $denied;
        }
        $mid = $this->merchantId($request);
        $period = $this->period($request, $mid);
        $agreements = MerchantAgreement::withoutGlobalScopes()->where('merchant_id', $mid)->where('status', '!=', 'draft')
            ->orderByDesc('starts_on')->orderByDesc('id')->get();
        $month = $agreements->filter(fn ($a) => CommissionCalculator::window($a, $period))->sortBy('starts_on')->values()
            ->map(function ($a) use ($period) {
                $invoice = BillingInvoice::withoutGlobalScopes()->where('agreement_id', $a->id)->where('period', $period)->where('status', '!=', 'void')
                    ->where('type', '!=', BillingInvoice::TYPE_SETUP)->first();
                $calc = $this->calculator->calculate($a, $period);
                unset($calc['lines'], $calc['needs_check_had_driver']); // the latter is for Hontal only

                return ['agreement' => $this->publicAgreement($a), 'calculation' => $calc, 'invoiced' => (bool) $invoice,
                    'invoice' => $invoice ? BillingController::invoicePayload($invoice) : null];
            });

        return response()->json(['data' => [
            'period'     => $period,
            'agreements' => $agreements->map(fn ($a) => $this->publicAgreement($a)),
            'month'      => $month,
            'invoices'   => BillingInvoice::withoutGlobalScopes()->where('merchant_id', $mid)->orderByDesc('period')->orderByDesc('id')->get()
                ->map(fn ($i) => BillingController::invoicePayload($i)),
        ]]);
    }

    public function invoice(Request $request, int $invoice): JsonResponse
    {
        if ($denied = $this->denyBilling($request)) {
            return $denied;
        }
        $row = $this->ownInvoice($request, $invoice);
        $data = BillingController::invoicePayload($row, true);
        $data['events'] = array_values(array_map(fn ($e) => ['action' => $e['action'], 'at' => $e['at']], $data['events']));
        // "Perlu dicek" on pickups / cancelled orders that once had a driver is for Hontal only
        unset($data['needs_check_had_driver']);
        $data['lines'] = array_map(fn ($l) => $l['included'] ? $l : ['needs_check' => false] + $l, $data['lines']);

        return response()->json(['data' => $data]);
    }

    public function reportPayment(Request $request, int $invoice): JsonResponse
    {
        if ($denied = $this->denyBilling($request)) {
            return $denied;
        }
        $data = $request->validate(['reference' => 'required|string|min:3|max:191']);
        $row = $this->invoices->clientReported($this->ownInvoice($request, $invoice), $data['reference'], $request->user());

        return response()->json(['data' => BillingController::invoicePayload($row)]);
    }

    private function ownInvoice(Request $request, int $id): BillingInvoice
    {
        return BillingInvoice::withoutGlobalScopes()->where('merchant_id', $this->merchantId($request))->findOrFail($id);
    }

    private function publicAgreement(MerchantAgreement $a): array
    {
        $p = BillingController::agreementPayload($a);
        unset($p['notes']); // Hontal's internal notes

        return $p;
    }

    private function denyBilling(Request $request): ?JsonResponse
    {
        if (!in_array($request->user()->role, self::BILLING_ROLES, true)) {
            return response()->json(['message' => 'Billing is available to the business owner.'], 403);
        }

        return $this->merchantId($request) ? null : response()->json(['message' => 'No merchant context.'], 403);
    }

    private function merchantId(Request $request): ?int
    {
        $user = $request->user();
        if (in_array($user->role, ['super_admin', 'developer'], true) && $request->filled('merchant_id')) {
            return (int) $request->input('merchant_id');
        }

        return $user->merchant_id ? (int) $user->merchant_id : null;
    }

    private function period(Request $request, int $merchantId): string
    {
        $period = (string) $request->input('month', '');

        return preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $period) ? $period
            : CarbonImmutable::now(CommissionCalculator::timezone($merchantId))->format('Y-m');
    }
}
