# Hontal Delivery commission billing

Hontal's commercial agreement with each merchant, the customer baseline locked during onboarding, the monthly
commission or subscription invoice, and manual payment verification. Migration
`2026_12_15_100001_create_commission_billing_tables` (new tables only).

## Safety for existing merchants

- The migration only **creates** eight tables. It alters no existing table and inserts no rows. After deploying, no
  merchant has an agreement: no commission, no invoice, no change to their workflow.
- Billing starts only when Hontal's admin creates **and** activates an agreement. A revenue-share agreement then bills
  nothing until its customer baseline is locked.
- Nothing runs on a timer: invoices are issued by hand per merchant and month, and the scheduler is not used.
- The delivery-time amount snapshot (`commission_order_snapshots`) is written only for merchants with a revenue-share
  agreement in force. Other merchants' orders are untouched.
- The customer import button is hidden for every merchant by default (`legacy_customer_import`). Hontal shows it per
  merchant from Delivery Billing; the API refuses imports while it is hidden.

## Onboarding and the customer baseline (revenue share)

The steps, in order:
1. Agreement signed and activated.
2. First 50% paid.
3. Installation and configuration.
4. Admin training.
5. Hontal shows the import button and the merchant's existing customers are imported.
6. Hontal reviews them: count, phones, duplicates.
7. Hontal **locks the baseline** and records the WA Ads launch date.

Each milestone is stored separately: `starts_on`, `onboarding_started_on`, `baseline_created_at`,
`baseline_locked_at`, `acquisition_launched_on`.

- **Locking** snapshots every customer the merchant has at that moment, deleted ones included, into
  `merchant_agreement_customers`: customer ID plus phone normalised with `PhoneNumber::toWaId` (62812…). It also hides
  the import button again.
- **Existing customers** are those in the baseline. **New customers** are first recorded after the lock, by any
  channel (admin, order, WhatsApp integration, import), unless their phone matches a baseline customer.
- **Merging duplicates** (`CustomerController::deduplicate`) adds the surviving record to every baseline that held a
  merged duplicate (`reason = merged`).
- **Corrections** after the lock: only Hontal, with a mandatory reason, logged (`baseline_corrected`).
- **Renewal without a gap** (a new agreement starting the day after the previous revenue-share agreement ended)
  inherits that baseline (`baseline_inherited_from`), so customers won during the previous agreement stay new. An
  extension before expiry is an edit of `ends_on` on the same agreement.
- **New agreement after a gap:** no baseline until a new one is locked, so nothing counts until then.

## The calculation (`CommissionCalculator`)

**Revenue share.** An order belongs to the month, and to the agreement's days, in which it was **first delivered**:
`commission_order_snapshots.delivered_at`, else `delivery_orders.delivered_at`, in the merchant's time zone. It counts
when all of these hold:
- it was delivered. `delivered_at` is never cleared, so an order cancelled or refunded **after** delivery keeps
  counting;
- it was recorded (`order_created_at`) on or after the agreement's first day;
- the baseline is locked, and the customer is not in it by ID or by phone;
- its commissionable amount is above 0.

Orders cancelled **before** delivery are listed as excluded (`cancelled`). Commission is
`round(eligible amount × rate / 100)` in whole rupiah.

**Commissionable amount** (`CommissionableAmount`): net product sales after discount, **without delivery fees**.
- POS: `pos_transactions.subtotal − discount`; the delivery fee is shown but left out.
- WhatsApp chat order: sum of its priced `order_line_items` (source `chat`). Chat orders carry no discount or fee.
- Order entered by the admin: `order_value`. The order form has no fee or discount field, so the admin must enter the
  products' value.

The amount is stored when an order is first delivered under an active revenue-share agreement. Later edits do not
change it. Each invoice line keeps products, discount, delivery fee, commissionable amount and basis.

**Subscription:** `round(monthly fee × agreement days in the month ÷ days in the month)`, for example 16 of 31 days, or
February with 28 or 29 days.

## Invoices (`InvoiceService`)

- **Issuing:** a month can be issued only after its last billed day. Issuing is idempotent: the agreement row is locked
  and a unique key backs it up.
- **Numbering:** `HDL-YYYYMM-NNNN`.
- **Frozen at issue:** figures and lines.
- **Corrections:** void (unpaid only), then re-issue (`replaces_invoice_id`). A paid invoice cannot be voided.
- **Bank details:** central settings `billing_bank_name`, `billing_bank_account_holder`,
  `billing_bank_account_number`, plus an optional note (`billing_payment_instructions`). They are copied onto each
  invoice when it is issued.
- **Payment:** manual. The client reports a reference; Hontal marks the invoice paid and verified.

## Who sees what

| | Super admin | Owner | Admin (dispatcher) | Ops | Driver / kasir |
|---|---|---|---|---|---|
| Delivery Billing, baseline, import switch | ✓ | – | – | – | – |
| Sales summary (own merchant) | with merchant context | ✓ | ✓ | ✓ | – |
| Agreement, estimate, invoices (own merchant) | with merchant context | ✓ | – | – | – |

## Remaining notes

- Admin-entered orders: the system cannot tell whether the typed order value includes a delivery fee. Train admins to
  enter the products' value.
- The billing month is the delivery month, while the sales summary groups by requested delivery date. The two can
  differ by a day around month ends.
