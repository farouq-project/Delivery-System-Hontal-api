# WhatsApp Embedded Signup (Hontal as Tech Provider)

How clients connect their WhatsApp number to Hontal through Meta's Embedded Signup, what Hontal does with it, and what
has to be set up in Meta. Code: `app/Services/WhatsApp/EmbeddedSignup.php`, `MetaPlatform.php`, `MetaGraph.php`,
`HontalTemplates.php`; admin page `hontal-web/app/(platform)/admin/whatsapp`; button `hontal-web/components/settings/whatsapp-signup-button.tsx`.

## Decision: self-hosted Embedded Signup, not the Meta-hosted link

| | Meta-hosted link ("Zero integration onboarding") | Self-hosted (JS SDK, what Hontal uses) |
|---|---|---|
| WhatsApp Business app numbers (coexistence) | No: Meta: "Hosted ES can only be used to onboard business customers to Cloud API"; no feature options | Yes: v4 with `featureType: whatsapp_business_app_onboarding`, v5 by default |
| What Hontal receives | Only the `account_update` webhook (PARTNER_ADDED: WABA + client portfolio) | Session event (WABA, number, portfolio) + a code (5 minutes) exchanged for the client's business token |
| Token | Must be fetched with Hontal's system user token + app secret | From the code; the system user is only a fallback |
| Work | None in code | Facebook Login for Business configuration, allowed domain, button (done) |

Both need the same Meta approval: until the app has advanced access for `whatsapp_business_management` and
`whatsapp_business_messaging` (App Review) only people with a role on the Hontal app (admin, developer, tester) can
finish the flow. So during review only Hontal admins can use it; merchant owners see a note on the button.
Hontal still records PARTNER_ADDED webhooks and can list shared accounts, so an account found either way can be attached.

## Which token acts on a client's account

- **The client's business token** (business integration system user token): returned by the code exchange, scoped to
  that client's own WhatsApp assets, does not expire unless the client removes access. Stored encrypted in
  `wa_onboardings.business_token` and, once attached, in `wa_accounts.access_token`. Every call on the client's account
  uses it: subscribed_apps, register, messages, templates, coexistence sync.
- **Hontal's system user token** (Hontal portfolio): only lists the accounts shared with Hontal and fetches a business
  token when no code reached us (`/{client-portfolio}/system_user_access_tokens` with `appsecret_proof`). Never sends messages.
- **App secret**: code exchange, `appsecret_proof`, and checking webhook signatures of accounts that have no own secret.

All three live encrypted in `platform_settings` (not .env). Set them on Admin → WhatsApp Onboarding, or from a local file:

```
# C:\Users\Faru\hontal-secrets\meta-es.txt  (one KEY=VALUE per line, no quotes needed)
META_APP_ID=<App ID, digits>
META_APP_SECRET=<App secret>
META_CONFIG_ID=<Facebook Login for Business configuration ID, digits>
META_BUSINESS_ID=<Hontal business portfolio ID, digits>
META_SYSTEM_USER_TOKEN=<system user token>
ES_VERSION=v4
```

```
ssh -i ~/.ssh/id_ed25519_hontinger -p 65002 u377056002@153.92.11.181 \
  "cd ~/hontal-api && /opt/alt/php83/usr/bin/php artisan whatsapp:meta-credentials --stdin --check" < C:\Users\Faru\hontal-secrets\meta-es.txt
```

The command prints key names and OK/rejected only, never values.

## Meta dashboard steps

1. **App settings → Basic** (app "Hontal"):
   - Privacy Policy URL: `https://hontal.id/privacy`
   - Terms of Service URL: `https://hontal.id/platform-terms`
   - User data deletion: "Data deletion instructions URL" → `https://hontal.id/data-deletion`
   - App domains: `hontal.id`, `app.hontal.id`
   - Copy the App ID (top of the page) and the App secret (Show) into the secrets file.
2. **Add product → Facebook Login for Business → Settings → Client OAuth settings**: Client OAuth login, Web OAuth
   login, Enforce HTTPS, Embedded Browser OAuth Login, Use Strict Mode for redirect URIs, Login with the JavaScript SDK
   = **Yes**. Allowed Domains for the JavaScript SDK: `https://app.hontal.id`. Valid OAuth Redirect URIs: `https://app.hontal.id/`.
3. **Facebook Login for Business → Configurations → Create configuration**: name "Hontal WhatsApp signup", login
   variation **WhatsApp Embedded Signup**, access token expiration **Never**, assets **WhatsApp accounts** only,
   permissions `whatsapp_business_management` and `whatsapp_business_messaging`. Copy the **Configuration ID**.
4. **WhatsApp → Configuration → Webhook**: callback `https://api.hontal.id/api/webhooks/whatsapp` (already set; keep the
   verify token). Subscribe the fields `messages`, `smb_message_echoes`, `account_update`, `history`, `smb_app_state_sync`.
5. **Business settings (Hontal portfolio) → Users → System users → Add**: name "Hontal Onboarding", role Admin. **Assign
   assets** → Apps → Hontal → full control. **Generate new token** → app Hontal, expiration **Never**, permissions
   `whatsapp_business_management`, `whatsapp_business_messaging`, `business_management`. Copy it into the secrets file.
   (A token like this should also replace the personal user token now stored for Hontal's own number.)
6. **Business settings → Business info**: copy the Business portfolio ID into the secrets file.
7. After Meta approves advanced access: Admin → WhatsApp Onboarding → tick "Merchant owners can use Hubungkan WhatsApp".

The Meta-hosted link (WhatsApp → Quickstart → View onboarding) is not needed.

## Test script: TelurKu's number into its own new portfolio

Hontal changes nothing on the TelurKu merchant until step 7. Prerequisites: secrets loaded (all chips ✓ on the admin
page), you are an admin of the Hontal app, TelurKu's phone is at hand and online with the WhatsApp Business app (2.26).

1. app.hontal.id as super admin → **WhatsApp Onboarding** → **Start Embedded Signup**.
2. Log in to Facebook with your own account. **Business portfolio: create a new one** ("TelurKu"; country Indonesia).
3. Enter TelurKu's number. When Meta offers it, choose **connect the existing WhatsApp Business app** account. Display name: TelurKu.
4. On the phone: the WhatsApp Business app shows a message from Facebook Business → **Connect** → **Connect to the Business
   Platform** → choose whether to share chat history → copy the code → paste it in the popup.
5. Finish the flow with **Finish** (closing with ✕ gives no code; Hontal then needs the system user token).
6. Hontal shows "Diterima: …". The account appears as **detected**, "WhatsApp Business app (coexistence)".
   If Meta shows an error instead, note its text/code (e.g. 3441069, 3441077) — Hontal shows Meta's message under the button.
7. Same day (the optional sync works only within 24 hours): Merchant **TelurKu**, the number → **Attach to merchant**.
   No PIN (coexistence). The checklist should show token, attached, subscribed and "Number works with Cloud API" ✓.
8. Optional: **Sync contacts and chats** (once; keep the WhatsApp Business app open on the phone).
9. **Copy Hontal templates** → six templates "PENDING" → **Refresh status** later → APPROVED.
10. From 085157099964, send "halo" to TelurKu's number; the checklist's "Webhook receiving" turns ✓. Reply from the
    phone's WhatsApp Business app: it shows in Hontal as an app reply.
11. In the new TelurKu portfolio: WhatsApp Manager → Overview → **Add payment method** (needed for template messages).
12. TelurKu's notifications stay off until its owner switches them on in Settings → WhatsApp.

Undo: WhatsApp Business app → Settings → Account → Business Platform → Disconnect. Hontal receives PARTNER_REMOVED, marks
the account removed and the TelurKu number as not working.

## App Review videos

**(a) whatsapp_business_messaging — a message sent from Hontal arrives in WhatsApp.**
Record the screen (Win+Alt+R, or OBS) with the phone mirrored (Phone Link or scrcpy): app.hontal.id → Settings →
WhatsApp → **Send a test**: recipient 085157099964, template `hontal_pesanan_dikirim` (or hello_world) → Send →
the phone shows the message. Optionally reply from the phone and show it arriving in Hontal (Chat orders).

**(b) whatsapp_business_management — a template created through the API, visible in WhatsApp Manager.**
- Best, once TelurKu is onboarded: Admin → WhatsApp Onboarding → **Copy Hontal templates** on the TelurKu account → six
  templates created → WhatsApp Manager of the TelurKu portfolio → Message templates shows them. This shows the Tech
  Provider use case (managing a client's account through the API).
- Works today on Hontal's own account: Settings → WhatsApp → Templates → **Add** (e.g. `hontal_review_demo`, Utility,
  "Halo {{1}}, pesanan Anda sedang disiapkan.", {{1}} = customer name) → **Submit to Meta** → status PENDING in Hontal →
  WhatsApp Manager → Message templates shows it → back in Hontal → **Sync from Meta**.
  ("Copy Hontal templates" on Hontal's own account only reports "already there": the six exist.)

Use only test numbers in recordings, keep tokens and secrets off screen, and add short English captions.
