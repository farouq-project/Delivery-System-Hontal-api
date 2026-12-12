# Hontal Delivery commission billing

Hontal's commercial agreement with each merchant, the monthly commission or subscription invoice, and manual payment
verification. Branch `feat/commission-billing`, migration `2026_12_15_100001_create_commission_billing_tables`.

## Safety for existing merchants

- The migration only **creates** six new tables. It alters no existing table and inserts no rows, so after deploying,
  every merchant has no agreement: no commission, no invoice, nothing changes in their workflow.
- Billing for a merchant starts only when Hontal's admin creates an agreement **and** activates it.
- Nothing runs on a timer: invoices are issued by hand per merchant and month.
- An agreement never bills orders recorded before its first day, and never bills days outside its period.

## Tables

| Table | Holds |
|---|---|
| `merchant_agreements` | One row per agreement: model (`revenue_share` / `subscription`), rate (default 5), monthly fee (default 2,000,000), implementation fee (3,000,000) and its two 50% payment dates, start / end, status (`draft` → `active` → `ended` / `terminated`), `customer_scope` (`all` / `new_only`), reference, notes. Never overwritten; a merchant keeps all past agreements. |
| `merchant_agreement_customers` | For a later revenue-share agreement: the customer IDs that already existed on its first day (excluded from it). |
| `merchant_agreement_events` | Every create / update / activate / end, with the changes and who made them. |
| `billing_invoices` | Monthly invoices with frozen totals, payment instructions, client-reported reference, verification, void. Unique key `(agreement_id, type, period, active_slot)`: one live invoice per agreement and month. |
| `billing_invoice_lines` | Every order of the invoice's period as it stood at issue: amount, status, included or excluded and why. |
| `billing_invoice_events` | issued / client_reported / paid / voided, with who and when. |

## The calculation (`App\Services\Billing\CommissionCalculator`)

- **Month of an order:** its delivery date `delivery_orders.requested_delivery_date` (the date all sales reports use),
  in the merchant's time zone (`merchants.timezone`, default Asia/Jakarta).
- **Days billed:** the month clipped to the agreement (start date to end date).
- **Amount:** `delivery_orders.order_value` as recorded. There is no separate discount or delivery-fee column on orders:
  - POS orders store subtotal − discount + delivery fee;
  - chat orders store the product total;
  - manual orders store what the admin typed.
  So the base is "the order value recorded in Hontal", which **includes a delivery fee where one was charged through
  POS**. This needs owner approval.
- **An order counts when** it is delivered (`status = delivered`), was recorded (`order_created_at`) on or after the
  agreement's first day, and, for a `new_only` agreement, its customer is not in the agreement's snapshot.
- **Excluded, with a reason on the line:**
  - `cancelled`;
  - `not_completed` (pending, assigned, on the way, failed);
  - `before_agreement`;
  - `existing_customer`;
  - `no_customer` (new_only agreements only).
- **Commission:** `round(eligible amount × rate / 100)` in whole rupiah, half up.
- **Subscription:** the full monthly fee for any month the agreement covers. Proration of partial months is not
  decided; see open decisions.

## Customer eligibility for a later agreement (`AgreementService::activate`)

- A merchant's **first** revenue-share agreement bills every eligible order (`customer_scope = all`).
- Activating a revenue-share agreement when the merchant **already had one** sets `new_only` and snapshots, by customer
  ID, every customer created before the new agreement's first day (merchant time zone, deleted customers included).
- Customer de-duplication (`CustomerController::deduplicate`) moves orders to the record with the most orders. When a
  merged duplicate was in a snapshot, the surviving record is added to that snapshot too (`reason = merged`), so merging
  never turns an existing customer into a new one.

## Invoices (`App\Services\Billing\InvoiceService`)

- **Issuing:** a month can be issued only after its last billed day. Issuing is idempotent: it locks the agreement row,
  returns the live invoice if one exists, and the unique key backs this up.
- **Numbering:** `HDL-YYYYMM-NNNN`, per billing month.
- **Frozen at issue:** figures, lines and payment instructions. Later order edits (a value change, a cancellation after
  a refund) do not change an issued invoice.
- **Correction:** void the invoice (unpaid only, with a reason), then issue again from current data. The new invoice
  records `replaces_invoice_id`.
- **Payment:** manual. The client may report a payment reference, and Hontal marks the invoice paid with the date and
  reference.
- **Payment instructions:** an admin setting (`billing_payment_instructions`). While empty, invoices point to Hontal's
  WhatsApp and email; no bank details are invented.
- **PDF:** the invoice page prints cleanly; "Save as PDF" in the browser produces the PDF. No PDF library was added.

## Who sees what

| | Super admin | Owner | Admin (dispatcher) | Ops | Driver / kasir |
|---|---|---|---|---|---|
| `/admin/billing` (all merchants) | ✓ | – | – | – | – |
| Sales summary (own merchant) | with merchant context | ✓ | ✓ | ✓ | – |
| Agreement, commission estimate, invoices (own merchant) | with merchant context | ✓ | – | – | – |

Merchant users are tenant-scoped (`MerchantScope`, plus explicit `merchant_id` filters); another merchant's invoice
returns 404.

## Open decisions for the owner

1. **Amount base:** `order_value` includes delivery fees charged through POS. Exclude them? That would need a
   separate fee on orders.
2. **Order cancelled after delivery:** today it is excluded if it is cancelled before the invoice is issued. Should an
   order that was delivered and later cancelled for a refund still count? The brief says refunds don't reduce
   commission. Recommendation: record refunds outside Hontal and keep the order delivered, or add a "refunded" flag
   later.
3. **Subscription proration:** for a partial first or last month, is the fee full or prorated?
4. **Renewal:** extending an active agreement's end date keeps the same customer scope. A new agreement after one has
   ended uses `new_only`. Is a renewal signed right after expiry an extension or a new agreement?
5. **Imported customers:** customers imported from Excel after a later agreement starts count as new (their record is
   created then). Should imports after the start date be treated as existing?
6. **Payment terms:** due dates are not set by the system; the agreement decides.
