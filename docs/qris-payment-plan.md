# QRIS payment plan (plan only, not built)

Status: plan, 26 Dec 2026. Nothing here is built. The provider (DOKU or Midtrans) is not chosen yet: both are waiting
for their answers, so the design keeps the provider behind one interface. The website does not mention QRIS or
automatic payment until this is live.

## 1. Principles

- **Each client uses its own payment gateway account.** The client registers with the provider (its own KYC, its own
  QRIS merchant name, for example "TelurKu"). Hontal stores the client's API keys, encrypted, and calls the provider on
  the client's behalf.
- **Customer money never passes through Hontal.** The provider settles directly to the client's bank account. Hontal
  never holds funds, so no payment licence is needed and Hontal's 5% stays a monthly invoice.
- **One dynamic QRIS per order, created only after the admin approves the order.** Amount = the final total, delivery
  fee included. A new amount means a new QR.
- **Paid only on an official notification**: valid signature, the expected order reference and the exact amount. A
  duplicate notification never counts twice. If no notification arrives, Hontal asks the provider for the status.
- **Cash and manual transfer stay**, for every client and as the only options for clients without a gateway account.
- **Off by default**, switched on per client by Hontal after a sandbox test and one real test payment.

## 2. Decisions still open

| Question | Who answers | Why it matters |
|---|---|---|
| Does the provider accept PT Perorangan (registration certificate instead of a notarial deed)? | DOKU, Midtrans sales | Several clients are PT Perorangan; Midtrans' public list only names Individu and PT/CV/PMA |
| Is the QRIS merchant name the client's brand, and can it say "TelurKu x Hontal"? | Provider | The name in the customer's app comes from the client's registration (max 25 characters); Hontal can always print "via Hontal" on the image around the QR |
| Dynamic QRIS API: expiry options, cancel/expire call, status check, refund API, notification retries | Provider docs / sandbox | Drives the special cases below |
| Fees on top of the QRIS MDR (0% up to Rp100.000 for every merchant since 1 Oct 2026) and settlement time | Provider | The client's cost and cash flow |

## 3. The flow

1. **Order confirmed** (chat bot, admin or POS), payment method "QRIS".
2. **Admin approves** the order (the existing approval step for chat orders; a "Kirim QRIS" button on the order for
   admin and POS orders). Only then is the QR created, for the final total including delivery fee.
3. **Hontal creates the dynamic QRIS** with the client's keys: reference = Hontal payment id (one per QR), amount,
   expiry (default 60 minutes, per client setting).
4. **WhatsApp message to the customer:**
   - QR image, framed with the business name, total, order number and "Bayar sebelum <jam>";
   - the same details as text (the image may not load);
   - paying from the same phone: "Simpan gambar QR, buka aplikasi bank atau e-wallet, pilih Bayar/Scan lalu unggah
     dari galeri";
   - optionally the provider's payment page link as a fallback.
   Inside the 24-hour customer window this is a normal image message. Outside it, it needs an approved utility
   template with an image header, which Meta charges for.
5. **Customer pays** from any QRIS app.
6. **Provider notification** to `POST /api/v1/webhooks/payments/{provider}/{merchant token}`, checked in this order:
   signature with that client's key → known reference → amount equals the QR amount → not already processed. Then the
   payment becomes paid, the order is marked paid, the admin is alerted, and the customer gets "Pembayaran diterima".
7. **No notification?** A delayed job asks the provider for the status at about 2, 10 and 30 minutes and at expiry.
   Note: the Laravel scheduler does not run in production, so this must use delayed queue jobs (the WhatsApp queue
   cron already runs every minute), not scheduled commands.

## 4. Special cases

| Case | Handling |
|---|---|
| Order changed after the QR was sent (items, ongkir) | The old QR is cancelled at the provider (or left to expire) and marked "replaced"; a new QR is sent with the new total. The order keeps the history of all its QRs. |
| The old QR is paid anyway | The payment is recorded against that QR. If its amount differs from the new total, the order is flagged for the admin ("dibayar dengan QR lama: Rp X, total sekarang Rp Y") and is not marked fully paid automatically. The admin settles the difference or refunds. |
| Payment after the order was cancelled | Recorded as "paid after cancellation", admin alerted, refund needed. Never reopens the order on its own. |
| QR expired | Marked expired. The customer can ask for a new one; the admin (or the bot inside the 24-hour window) sends a fresh QR. A late notification for an expired QR is still recorded and flagged, never ignored. |
| Duplicate or out-of-order notifications | One row per provider transaction id; status only moves forward (pending → paid → refunded); repeats are logged but change nothing. |
| Amount in the notification differs from the QR | Not marked paid. Flagged "nominal tidak cocok" for the admin, with the raw notification kept. |
| Refund | Phase 1: done in the provider's dashboard, then recorded in Hontal ("refunded", by whom, amount). Later: the refund API, if the provider offers it. Refunds never change Hontal's 5% (same rule as today). |
| Client's keys wrong or provider down | QR creation fails: the admin sees the error and the order falls back to transfer or cash. No customer message promises a QR that does not exist. |
| Two QRs paid for one order | The second is flagged as overpaid, for refund. |

## 5. Data (new tables, nothing existing changes)

- `payment_accounts`: merchant, provider, environment (sandbox/live), encrypted keys, merchant webhook token, status,
  last test result.
- `payments`: merchant, order (or chat intake), provider, reference, amount, status (pending, paid, expired,
  cancelled, replaced, refunded, flagged), QR string, expires_at, paid_at, provider transaction id, flag reason.
- `payment_events`: every notification and status check as received (raw payload, signature result, outcome), for
  disputes and support.

## 6. Code from the current Midtrans integration that can be reused

Built on 7 Dec for chat orders, sandbox only:

- `app/Services/Payments/PaymentGateway.php`: the provider interface. It grows to: create dynamic QRIS, verify
  notification, check status, cancel.
- `app/Services/Payments/MidtransGateway.php`: request signing, Snap payment page creation, notification signature
  check. The Snap part becomes the fallback link; a Core API QRIS charge is added.
- `app/Services/Payments/PaymentGateways.php`: the provider registry (DOKU is added next to Midtrans).
- `app/Http/Controllers/Api/Webhooks/PaymentWebhookController.php`: the notification endpoint. It becomes
  per-provider and per-merchant, and is written against `payments`, not only chat intakes.
- `IntakeEngine::gatewayPaid()`: idempotent "paid then complete the order" for chat orders. Reused, but the order now
  exists before payment (QR after approval), so it marks an existing order paid instead of creating it.
- `TenantWaSetting` gateway fields: the server key is already stored encrypted. These move to `payment_accounts` so
  POS and admin orders can use them too.
- Chatbot texts (`ChatbotTexts`): the payment texts the owner can edit, extended with the QR message and "payment
  received".

## 7. Size of the work (rough)

| Phase | Work | Estimate |
|---|---|---|
| 0 | Provider answers, sandbox accounts, one real test account (TelurKu) | outside our control, about 1–2 weeks |
| 1 | Tables, provider interface, Midtrans and/or DOKU dynamic QRIS, webhook, status-check jobs, idempotency, tests | 5–7 days |
| 2 | QR image with frame, WhatsApp message (and template), QR only after approval with the final total | 3–4 days |
| 3 | Admin: payment status on the order, resend / new QR, record refund, flags; Hontal: per-client keys and test button | 3–4 days |
| 4 | Special cases end to end in sandbox, pilot with one client, then switch on per client | 3–5 days |

Total: about 3 to 4 weeks of build and test, plus the provider's onboarding time.

## 8. Risks

- **Provider onboarding**: PT Perorangan acceptance and the QRIS name are decided by the provider, not by us.
- **Fake or replayed notifications**: mitigated by the per-client signature check, exact amount and reference match,
  and the status check against the provider before anything irreversible.
- **No scheduler in production**: status checks must run as delayed queue jobs. If the WhatsApp queue cron stops,
  payments wait for the next notification.
- **WhatsApp 24-hour window**: QRs sent later need a paid template, and Meta must approve the image template first.
- **Money disputes**: the customer paid but the order shows unpaid (late notification, expired QR). Mitigated by
  never ignoring a notification, by flags, and by the raw event log.
- **Key leakage**: keys stay encrypted at rest, are never shown back in full, can be rotated, and are used only on
  the server.
- **Refunds stay manual at first** (provider dashboard), so they depend on the client doing them.
- **Settlement timing and fees** are the provider's; the client's cash arrives on the provider's schedule.
- **Scope creep**: payment links for other channels, split payments and Hontal taking its 5% at source would change
  the licensing picture. Out of scope for this plan.
