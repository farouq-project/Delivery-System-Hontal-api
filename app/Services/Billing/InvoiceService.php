<?php

namespace App\Services\Billing;

use App\Models\BillingInvoice;
use App\Models\Merchant;
use App\Models\MerchantAgreement;
use App\Models\PlatformSetting;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Monthly invoices. Issuing is idempotent: one live invoice per agreement, type and month (a second click returns the
 * same invoice; the database's unique key backs this up). An issued invoice keeps the figures and order lines it was
 * issued with; a correction is a void (unpaid invoices only) followed by a new invoice that records what it replaces.
 * Payment is manual: the client may report a payment reference, and Hontal confirms the payment.
 *
 * Setup invoices (pricing v2): the setup fee once, or each of its 3 instalments (MerchantAgreement::setupSchedule), one
 * live invoice per instalment, by the same rules (idempotent, void and reissue, manual payment).
 */
class InvoiceService
{
    /** Hontal's bank account and payment note: one central setting each (Delivery Billing → Payment details) */
    public const SETTINGS = [
        'bank_name'           => 'billing_bank_name',
        'bank_account_holder' => 'billing_bank_account_holder',
        'bank_account_number' => 'billing_bank_account_number',
        'payment_note'        => 'billing_payment_instructions',
    ];

    /** No bank details are invented: until Hontal sets them, invoices point to Hontal's contacts */
    public const PAYMENT_FALLBACK = 'Hubungi Hontal untuk instruksi pembayaran: WhatsApp +62 851-7958-4244 · dhani@hontal.id';

    public function __construct(private readonly CommissionCalculator $calculator) {}

    /** @return array{bank_name: string, bank_account_holder: string, bank_account_number: string, payment_note: string} */
    public static function paymentDetails(): array
    {
        return array_map(fn ($key) => trim((string) PlatformSetting::get($key, '')), self::SETTINGS);
    }

    /** The payment text printed on an invoice (kept on the invoice when it is issued) */
    public static function paymentInstructions(): string
    {
        $d = self::paymentDetails();
        if ($d['bank_name'] === '' || $d['bank_account_number'] === '') {
            return $d['payment_note'] !== '' ? $d['payment_note'] : self::PAYMENT_FALLBACK;
        }

        return implode("
", array_filter([
            "Transfer ke rekening {$d['bank_name']} {$d['bank_account_number']} a.n. {$d['bank_account_holder']}.",
            'Cantumkan nomor tagihan pada berita transfer, lalu laporkan referensi pembayaran di menu Penjualan & Tagihan. Hontal memverifikasi pembayaran secara manual.',
            $d['payment_note'],
        ]));
    }

    /** Whether the month can be invoiced now, and why not */
    public function issuable(MerchantAgreement $agreement, string $period): ?string
    {
        if (!$agreement->wasActivated()) {
            return 'The agreement is not active.';
        }
        $window = CommissionCalculator::window($agreement, $period);
        if (!$window) {
            return 'The agreement does not cover this month.';
        }
        $today = CarbonImmutable::now(CommissionCalculator::timezone($agreement->merchant_id))->toDateString();
        if ($window[1] >= $today) {
            return 'The billing period ends on ' . $window[1] . '; it can be invoiced from the next day.';
        }

        return null;
    }

    /** @return array{0: BillingInvoice, 1: bool} the invoice, and whether it was created now */
    public function issue(MerchantAgreement $agreement, string $period, User $user): array
    {
        if ($why = $this->issuable($agreement, $period)) {
            throw ValidationException::withMessages(['period' => $why]);
        }
        $type = $agreement->isRevenueShare() ? BillingInvoice::TYPE_COMMISSION : BillingInvoice::TYPE_SUBSCRIPTION;

        for ($attempt = 1; ; $attempt++) {
            try {
                return DB::transaction(function () use ($agreement, $period, $type, $user) {
                    MerchantAgreement::withoutGlobalScopes()->whereKey($agreement->id)->lockForUpdate()->first();
                    $live = BillingInvoice::withoutGlobalScopes()->where('agreement_id', $agreement->id)->where('type', $type)
                        ->where('period', $period)->where('status', '!=', 'void')->first();
                    if ($live) {
                        return [$live, false];
                    }
                    $calc = $this->calculator->calculate($agreement, $period);
                    $bank = self::paymentDetails();
                    $replaces = BillingInvoice::withoutGlobalScopes()->where('agreement_id', $agreement->id)->where('type', $type)
                        ->where('period', $period)->where('status', 'void')->latest('id')->value('id');
                    $invoice = BillingInvoice::create([
                        'number'               => $this->nextNumber($period),
                        'merchant_id'          => $agreement->merchant_id,
                        'agreement_id'         => $agreement->id,
                        'type'                 => $type,
                        'period'               => $period,
                        'period_start'         => $calc['period_start'],
                        'period_end'           => $calc['period_end'],
                        'status'               => 'issued',
                        'active_slot'          => 1,
                        'merchant_name'        => Merchant::withoutGlobalScopes()->whereKey($agreement->merchant_id)->value('company_name'),
                        'commission_rate'      => $calc['commission_rate'],
                        'eligible_orders'      => $calc['eligible_orders'],
                        'eligible_amount'      => $calc['eligible_amount'],
                        'cancelled_orders'     => $calc['cancelled_orders'],
                        'excluded_orders'      => $calc['excluded_orders'],
                        'amount_due'           => $calc['amount_due'],
                        'bank_name'            => $bank['bank_name'] ?: null,
                        'bank_account_holder'  => $bank['bank_account_holder'] ?: null,
                        'bank_account_number'  => $bank['bank_account_number'] ?: null,
                        'payment_instructions' => self::paymentInstructions(),
                        'issued_at'            => now(),
                        'issued_by'            => $user->id,
                        'replaces_invoice_id'  => $replaces,
                    ]);
                    foreach (array_chunk($calc['lines'], 500) as $chunk) {
                        DB::table('billing_invoice_lines')->insert(array_map(fn ($l) => $l + ['invoice_id' => $invoice->id], $chunk));
                    }
                    $this->log($invoice, 'issued', ['amount_due' => $invoice->amount_due, 'eligible_orders' => $invoice->eligible_orders,
                        'eligible_amount' => $calc['eligible_amount'], 'replaces' => $replaces], $user);

                    return [$invoice, true];
                });
            } catch (UniqueConstraintViolationException $e) {
                if ($attempt >= 5) {
                    throw $e;
                }
                // Another request issued it, or took the number, at the same moment: look again
            }
        }
    }

    /** The agreement's setup invoices: each scheduled one with its live invoice (or why it cannot be issued yet) */
    public function setupStatus(MerchantAgreement $agreement): array
    {
        $live = BillingInvoice::withoutGlobalScopes()->where('agreement_id', $agreement->id)->where('type', BillingInvoice::TYPE_SETUP)
            ->where('status', '!=', 'void')->get()->keyBy('period');

        return array_map(fn ($s) => $s + ['invoice' => $live[$s['period']] ?? null, 'issuable' => isset($live[$s['period']]) ? null : $this->setupIssuable($agreement, $s)],
            $agreement->setupSchedule());
    }

    /** Whether a setup instalment can be invoiced now: the first (or the single invoice) at any time, the others from their month */
    public function setupIssuable(MerchantAgreement $agreement, array $entry): ?string
    {
        $first = ($entry['installment'] ?? 1) === 1;
        if ($agreement->status === 'draft' && !$first) {
            return 'Activate the agreement first; only the first instalment can be invoiced before that.';
        }
        $month = CarbonImmutable::now(CommissionCalculator::timezone($agreement->merchant_id))->format('Y-m');
        if (!$first && $entry['period'] > $month) {
            return 'Instalment ' . $entry['installment'] . ' can be invoiced from ' . $entry['period'] . '-01.';
        }

        return null;
    }

    /** @return array{0: BillingInvoice, 1: bool} the setup invoice (installment null = the single invoice), and whether it was created now */
    public function issueSetup(MerchantAgreement $agreement, ?int $installment, User $user): array
    {
        $entry = collect($agreement->setupSchedule())->firstWhere('installment', $installment);
        if (!$entry) {
            throw ValidationException::withMessages(['installment' => $agreement->setup_plan
                ? 'This agreement has no such setup instalment.' : 'Choose how the setup fee is invoiced first (once or in 3 instalments).']);
        }
        if ($why = $this->setupIssuable($agreement, $entry)) {
            throw ValidationException::withMessages(['installment' => $why]);
        }
        $type = BillingInvoice::TYPE_SETUP;
        [$first, $last] = CommissionCalculator::monthBounds($entry['period']);

        for ($attempt = 1; ; $attempt++) {
            try {
                return DB::transaction(function () use ($agreement, $entry, $type, $first, $last, $user) {
                    MerchantAgreement::withoutGlobalScopes()->whereKey($agreement->id)->lockForUpdate()->first();
                    $live = BillingInvoice::withoutGlobalScopes()->where('agreement_id', $agreement->id)->where('type', $type)
                        ->where('period', $entry['period'])->where('status', '!=', 'void')->first();
                    if ($live) {
                        return [$live, false];
                    }
                    $bank = self::paymentDetails();
                    $replaces = BillingInvoice::withoutGlobalScopes()->where('agreement_id', $agreement->id)->where('type', $type)
                        ->where('period', $entry['period'])->where('status', 'void')->latest('id')->value('id');
                    $invoice = BillingInvoice::create([
                        'number'               => $this->nextNumber($entry['period']),
                        'merchant_id'          => $agreement->merchant_id,
                        'agreement_id'         => $agreement->id,
                        'type'                 => $type,
                        'installment'          => $entry['installment'],
                        'period'               => $entry['period'],
                        'period_start'         => $first,
                        'period_end'           => $last,
                        'status'               => 'issued',
                        'active_slot'          => 1,
                        'merchant_name'        => Merchant::withoutGlobalScopes()->whereKey($agreement->merchant_id)->value('company_name'),
                        'amount_due'           => $entry['amount'],
                        'bank_name'            => $bank['bank_name'] ?: null,
                        'bank_account_holder'  => $bank['bank_account_holder'] ?: null,
                        'bank_account_number'  => $bank['bank_account_number'] ?: null,
                        'payment_instructions' => self::paymentInstructions(),
                        'issued_at'            => now(),
                        'issued_by'            => $user->id,
                        'replaces_invoice_id'  => $replaces,
                    ]);
                    $this->log($invoice, 'issued', ['amount_due' => $invoice->amount_due, 'setup_plan' => $agreement->setup_plan,
                        'installment' => $entry['installment'], 'setup_fee' => (int) $agreement->implementation_fee, 'replaces' => $replaces], $user);

                    return [$invoice, true];
                });
            } catch (UniqueConstraintViolationException $e) {
                if ($attempt >= 5) {
                    throw $e;
                }
            }
        }
    }

    public function markPaid(BillingInvoice $invoice, string $paidOn, ?string $reference, User $user): BillingInvoice
    {
        if ($invoice->status !== 'issued') {
            throw ValidationException::withMessages(['invoice' => "This invoice is {$invoice->status}."]);
        }
        $invoice->update(['status' => 'paid', 'paid_on' => $paidOn, 'paid_reference' => $reference, 'verified_at' => now(), 'verified_by' => $user->id]);
        $this->log($invoice, 'paid', ['paid_on' => $paidOn, 'reference' => $reference], $user);

        return $invoice;
    }

    public function void(BillingInvoice $invoice, string $reason, User $user): BillingInvoice
    {
        if ($invoice->status !== 'issued') {
            throw ValidationException::withMessages(['invoice' => $invoice->status === 'paid'
                ? 'A paid invoice cannot be voided.' : 'This invoice is already void.']);
        }
        $invoice->update(['status' => 'void', 'active_slot' => null, 'voided_at' => now(), 'voided_by' => $user->id, 'void_reason' => $reason]);
        $this->log($invoice, 'voided', ['reason' => $reason], $user);

        return $invoice;
    }

    /** The client says it has paid (a bank reference or note); Hontal still verifies the payment */
    public function clientReported(BillingInvoice $invoice, string $reference, User $user): BillingInvoice
    {
        if ($invoice->status !== 'issued') {
            throw ValidationException::withMessages(['invoice' => "This invoice is {$invoice->status}."]);
        }
        $invoice->update(['client_reference' => $reference, 'client_reported_at' => now()]);
        $this->log($invoice, 'client_reported', ['reference' => $reference], $user);

        return $invoice;
    }

    public static function events(int $invoiceId): array
    {
        return DB::table('billing_invoice_events as e')->leftJoin('users as u', 'u.id', '=', 'e.user_id')
            ->where('e.invoice_id', $invoiceId)->orderBy('e.id')
            ->get(['e.action', 'e.data', 'e.created_at', 'u.name as user'])
            ->map(fn ($e) => ['action' => $e->action, 'data' => json_decode((string) $e->data, true), 'at' => $e->created_at, 'user' => $e->user])->all();
    }

    /** HDL-202612-0001: per billing month, in order of issue */
    private function nextNumber(string $period): string
    {
        $prefix = 'HDL-' . str_replace('-', '', $period) . '-';
        $last = BillingInvoice::withoutGlobalScopes()->where('number', 'like', $prefix . '%')->orderByDesc('number')->value('number');

        return $prefix . str_pad((string) ((int) substr((string) $last, -4) + 1), 4, '0', STR_PAD_LEFT);
    }

    private function log(BillingInvoice $invoice, string $action, array $data, ?User $user): void
    {
        DB::table('billing_invoice_events')->insert([
            'invoice_id' => $invoice->id, 'action' => $action, 'data' => json_encode($data), 'user_id' => $user?->id, 'created_at' => now(),
        ]);
    }
}
