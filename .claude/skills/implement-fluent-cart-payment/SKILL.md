---
name: implement-fluent-cart-payment
description: Build, audit or security-scan a FluentCart payment gateway (core, pro or addon). Use when adding a new gateway, adding subscriptions/refunds/webhooks to one, fixing a reviewer finding on gateway code, or scanning Paddle/Mollie/Authorize.Net (or any gateway) for critical and high security findings.
---

# FluentCart Payment Gateway

One skill for every payment-gateway task. Pick the mode, then read only what it names.

| Mode | When | Read |
|---|---|---|
| **Build** | New gateway, or missing features (subscriptions, refunds, webhooks) on one | This file's wizard (Steps 1–10), then `REFERENCE.md`, `TEMPLATES.md`, `HARDENING.md`, `IDEMPOTENCY.md` |
| **Audit** | Review a gateway, or fix a reviewer's finding | `AUDIT.md` against `HARDENING.md`; skip the wizard |
| **Security scan** | Report critical/high security findings for one or more gateways | `SECURITY-SCAN.md` |

`DECISIONS.md` is settled and wins on conflict in every mode. `scan-gateway.sh` is the mechanical
gate before hand-over in every mode.

All paths below are relative to `.claude/skills/implement-fluent-cart-payment/` unless they start
with `.claude/` or a plugin folder.

---

## Build mode

Implement a complete payment gateway for FluentCart — from initial scaffold to production-ready code — including one-time payments, optional subscriptions, webhooks, refunds, and settings.

### Use Cases

- Adding a brand-new payment gateway (core, pro, or separate addon)
- Extending an existing gateway that's missing features (subscriptions, refunds, webhooks)
- Migrating a gateway from another platform into FluentCart's architecture

### Execution Flow

Follow **every step below in order**. Do not skip steps. Do not start writing code until Step 5 is complete.

---

### Step 1: Gather Primary Decisions

Call `AskUserQuestion` with these two questions together in a single call:

**Q1 — Deployment location:**
- `core` — Lives in `fluent-cart/app/Modules/PaymentMethods/` (free plugin, merged via PR)
- `pro` — Lives in `fluent-cart-pro/app/Modules/PaymentMethods/` (premium plugin)
- `addon` — Separate WordPress plugin (like `square-for-fluent-cart`), registers via `fluent_cart/register_payment_methods` hook

**Q2 — Payment types:**
- `onetime` — One-time payments only (no recurring)
- `subscriptions` — Subscriptions only (unlikely, but possible)
- `both` — One-time AND subscriptions (most common)

---

### Step 2: Gather Gateway Identity & Docs

Call `AskUserQuestion` with these questions together:

**Q3 — Gateway name:**
What is the payment gateway called? (e.g., Razorpay, Braintree, Klarna, Adyen)
This determines: namespace, class names, method slug, text domain.

**Q4 — Checkout mechanism (how the gateway collects card data):**
- `sdk_embedded` — Gateway provides a JS web SDK; card tokenized on your page (like Stripe Elements, Square Web Payments SDK). Most FluentCart-friendly: two-phase flow (server returns intent → JS tokenizes → AJAX confirms).
- `hosted_redirect` — Customer redirected to gateway-hosted page; return URL / webhook confirms payment (like PayPal standard, Klarna). No JS SDK needed.
- `api_direct` — Raw card fields sent to your server then to gateway API (rare, requires PCI SAQ-D; avoid unless necessary).
- `hybrid` — Gateway supports both; will recommend best after reading SDK docs.
- `unsure` — Will determine from SDK docs in Step 4.

**Q5 — Web SDK / Frontend SDK link (highest priority):**
Paste the URL to the gateway's **frontend/web SDK documentation**. Most important link — determines which checkout options are available.

Examples:
- Stripe: `https://docs.stripe.com/js` and `https://docs.stripe.com/elements`
- Square: `https://developer.squareup.com/docs/web-payments/overview`
- Braintree: `https://developer.paypal.com/braintree/docs/guides/drop-in/overview/javascript/v3`

If no web SDK exists (API-only gateway), say so.

**Q5b — Additional API / webhook docs (optional):**
Paste any extra links: REST API reference, webhook events reference, subscription API. If none, will web-search.

---

### Step 3: Subscription Strategy Decision (only if Q2 includes subscriptions)

Skip this step entirely if Q2 = `onetime`.

Read `DECISIONS.md` (settled; do not re-ask what it answers) and `REFERENCE.md` section
"Subscription Approach Decision Matrix" first.

**Model chooser.** Pick from what the gateway can put on the first invoice (D-01):

| Gateway can express on the first invoice | Model |
|---|---|
| Signup fee, trial + fee, first-order coupon, shipping, tax | `native` (Stripe, PayPal, Paddle) |
| Any of the above missing, but it has a recurring object with a future start date | `charge_first` (Square, Mollie, Authorize.Net ARB, Airwallex) |
| No recurring object | `none`: no automatic billing; store-managed only |

Automatic vs store-managed billing is the merchant's choice (store-managed setting), not the
gateway's. The gateway only declares what it can do:

- `native` / `charge_first`: declare `subscriptions`. Store-managed support is opt-in: add
  `manual_subscription` (invoice + pay link) and, with a reusable saved mandate,
  `system_subscription` (FluentCart auto-charge). Stripe and PayPal declare both; Mollie, Paddle
  and Authorize.Net declare `manual_subscription`.
- `none`: no `subscriptions` feature. Store-managed `manual` works by default
  (`SubscriptionGatewayGate::storeBilledOnly()` admits any gateway without `subscriptions`).
  Add `system_subscription` only with a reusable saved mandate.

What each model gives the merchant:

| Feature | native | charge_first | store-managed `system` | store-managed `manual` |
|---|---|---|---|---|
| Retries / dunning | gateway; `renewal_failed` email | gateway; create failure = 5-try cron (D-06) | FluentCart; `charge_failed` + Pay Now | reminders + pay link |
| Payment-method switch | automatic only (D-24) | no | no | no |
| Payment-method update | gateway method, default no (D-23) | gateway method, default no | Stripe card swap | no |
| Admin edit billing date / renew now | no | no | yes | yes |
| Pause | no | no | yes | yes |
| EOT remote cancel | core | core | n/a | n/a |

Then call `AskUserQuestion`:

**Q6 — Automatic subscription approach? (rows of the model chooser above)**
- `native` — Gateway manages the recurring schedule itself (like Stripe Subscriptions, PayPal Subscriptions). FluentCart syncs via webhooks.
- `charge_first` — Gateway has a recurring object but cannot express FluentCart's full first invoice (trial days, signup fees, bill_times limits). FluentCart charges the first payment immediately, then creates a subscription object for future billing.
- `none` — No recurring object. Store-managed only; `manual` works by default.
- `unsure` — Will check gateway docs in Step 4 and recommend.

**Q6b — Store-managed support?** Ask for `native` / `charge_first` (opt-in) and `none` (`system` only):
- `manual` — declare `manual_subscription` (not needed for `none`).
- `system` — also declare `system_subscription`; needs a reusable saved mandate.
- `no` — automatic only (not offered for `none`).

---

### Step 4: Research Gateway APIs

Research the gateway before writing any code. Do not skip this step.

**4a — Load the web SDK docs first (Q5 link):**
Fetch the web SDK URL. Extract:
- Does the SDK tokenize cards client-side and return a nonce/token? (→ `sdk_embedded` supported)
- Does it render a hosted iframe/form or redirect to a gateway-hosted page? (→ `hosted_redirect`)
- What JS object/method produces the payment token? (`card.tokenize()`, `hostedFields.tokenize()`, etc.)
- What is the token field name sent to the server?
- Are there CSP / iframe domain requirements?
- Does it support Apple Pay / Google Pay via the same SDK?
- Is there a separate SDK for subscriptions / recurring, or is it the same SDK?

**4b — Load API / webhook docs (Q5b links or web search):**
Fetch additional docs. Extract:
- Authentication method (API key, OAuth, HMAC header)
- Payment/charge creation endpoint + required params
- Webhook signature verification method
- Does the payment/charge creation call support a native idempotency mechanism (a request-id
  header/field like Stripe `Idempotency-Key`, PayPal `PayPal-Request-Id`, Mollie/Square
  idempotency fields)? If not documented, assume no — the processor must implement its own
  vendor-session-reuse fallback (see REFERENCE.md § "Idempotency — preventing duplicate vendor
  charge sessions").
- If `hosted_redirect` (Q4): does the gateway send a TRUE signed server-to-server webhook
  independent of the browser redirect, or is the browser being redirected back to the return
  URL the ONLY payment notification that exists? This is not always documented plainly —
  check specifically for a "webhooks" / "IPN" / "server notifications" doc page separate from
  the checkout/redirect flow page. If none exists, the redirect-back IS the only channel. This
  single fact decides the whole confirmation architecture (see 4c below and REFERENCE.md §
  "Hosted-redirect confirmation") — get it right before Step 6's plan is presented.
- If subscriptions: plan creation endpoint, subscription creation endpoint, subscription webhook events list

If no links provided, web-search: `{gateway_name} web payments SDK documentation` and `{gateway_name} REST API documentation webhooks`

**4c — Determine the notification/confirmation architecture (required when Q4 = `hosted_redirect`):**

- **True webhook exists** → dedicated `Webhook/{Gateway}Webhook.php` listener (Chunk 5) is the
  primary confirmation path; the return-URL page render is UX-only (optional secondary confirm,
  guarded by the same atomic check so it never races the webhook).
- **Redirect-back is the only channel** → there is no dashboard webhook URL to configure at
  all. The vendor's callback/return URL must point directly at the receipt page (via
  `$this->getSuccessUrl($transaction)` / `$paymentArgs['success_url']`, never a bare
  `getReceiptPageUrl()` — the latter omits `method`, which the receipt page needs to route the
  confirmation hook). Confirmation happens on `fluent_cart/before_render_redirect_page`
  (Confirmations class), NOT a dedicated non-page IPN route as primary. Full worked pattern —
  callback URL construction, defensive raw-URI param parsing (don't trust `$_GET` if the vendor
  doesn't document `?` vs `&` append behavior against a callback URL that already has a query
  string), and handling an undocumented/unverifiable `signature`-style param — is in
  REFERENCE.md § "Hosted-redirect confirmation (return URL pattern)". Say this plainly to the
  user in the 4e research summary; do not silently build a dedicated IPN listener as the
  primary path for a gateway that has none.

**4d — Map gateway concepts to FluentCart concepts:**

| FluentCart Concept | Gateway Equivalent |
|---|---|
| `transaction->total` (cents) | gateway amount field + currency |
| `subscription->recurring_total` | plan/price amount |
| `subscription->billing_interval` | plan cadence (map: daily/weekly/monthly/quarterly/half_yearly/yearly) |
| `subscription->trial_days` | trial period parameter |
| `subscription->bill_times` | total cycles / occurrences |
| `vendor_charge_id` | gateway payment/charge ID |
| `vendor_subscription_id` | gateway subscription/recurring ID |

**4e — Resolve any `unsure` answers:**

If Q4 was `unsure` or `hybrid`: determine the best checkout mechanism based on the SDK docs. Prefer `sdk_embedded` when the gateway offers a JS tokenization SDK — it gives FluentCart full control over the checkout UI and avoids redirect latency.

If Q6 was `unsure`: pick the first row of the Step 3 model chooser the docs support:
- Native recurring API AND supports trial days + bill_times limits → `native`
- Recurring object with a future start date → `charge_first`
- Neither → `none`

Record for Q6b whether the gateway has a reusable off-session mandate (needed for `system`).

**4f — Post-research confirmation:**

Call `AskUserQuestion` with a research summary:

```
Research findings for {gateway_name}:

Checkout mechanism: {sdk_embedded | hosted_redirect | hybrid → recommended: X}
  Reason: {e.g., "SDK provides card.tokenize() — embedded checkout available"}

Notification channel (hosted_redirect only): {true server-to-server webhook exists | redirect-back to return URL is the ONLY channel}
  Reason: {e.g., "No webhooks/IPN doc page found; only a callbackURL param on Create Payment"}

Idempotency: {native mechanism: {header/field name} | none — vendor-session-reuse fallback required}

Subscription approach: {native | charge_first | none | N/A}; store-managed: {manual | system | no}
  Reason: {e.g., "Gateway has native subscription API but no bill_times limit → charge_first safer"}

Gateway-specific notes:
  - {e.g., "Amount in paise, not cents (×100 factor differs)"}
  - {e.g., "Webhook uses HMAC-SHA256 on raw body"}
  - {e.g., "Requires customer object before charge"}

Does this match your understanding of the gateway? Any corrections?
```

Wait for confirmation before proceeding. Apply any corrections the user provides.

---

### Step 5: Read REFERENCE.md, TEMPLATES.md and HARDENING.md

Before writing any code, read:
- `.claude/skills/implement-fluent-cart-payment/REFERENCE.md` — exact code patterns for every component.
- `.claude/skills/implement-fluent-cart-payment/TEMPLATES.md` — registration per location, auth
  headers, error shapes, settings fields, signature checks, common webhook events.
- `.claude/skills/implement-fluent-cart-payment/HARDENING.md` — rules from real gateway incidents
  (idempotency, webhook dedup and ownership, refund contract, subscription cycles, currency, mode).
  It wins wherever the two disagree. Apply it while writing each chunk, not after.

---

### Step 6: Confirm Implementation Plan

Present a concise plan, then call `AskUserQuestion`:

```
Gateway: {name}
Location: {core | pro | addon}
Namespace: {e.g., FluentCart\App\Modules\PaymentMethods\{Gateway}Gateway\ or YourVendor\FluentCart\}
Method slug: {snake_case, e.g., 'razorpay'}
Payment types: {onetime | subscriptions | both}
Subscription approach: {native | charge_first | none | N/A}; store-managed: {manual | system | no}
Checkout: {sdk_embedded | hosted_redirect}

Files to create:
  {list all files with paths}

Subscription webhook events to handle:
  {list events from gateway docs, or N/A}

Gateway-specific gotchas:
  {e.g., "amount in paise", "requires shipping address", etc.}
```

Ask: "Does this look right? Any corrections before I start writing code?"

Do not proceed until user confirms.

---

### Step 7: Implementation — Chunked with Review Gates

**RULE: Never implement more than one chunk without stopping.** After each chunk, call `AskUserQuestion` to present what was written and get explicit approval before continuing. Do not assume "continue" — wait for the user to say so. Apply any corrections before moving to the next chunk.

---

#### Chunk 1 — Scaffold & API client
Files:
- Main plugin bootstrap file (addon only: `{gateway}-for-fluent-cart.php`)
- `API/{Gateway}API.php` — HTTP client: `get()`, `post()`, `delete()`, `verifyWebhookSignature()`
- `Settings/{Gateway}SettingsBase.php` — `getApiKey()`, `getSecretKey()`, `isTestMode()`, `getApiBaseUrl()`

After writing, call `AskUserQuestion`:
> "Chunk 1 done — scaffold and API client created. Key decisions: base URL `{url}`, auth via `{header}`, mode detection via `{field}`. Review these files. Any credential fields or API version to change before I continue?"

---

#### Chunk 2 — Gateway class + settings UI
Files:
- `{Gateway}Gateway.php` (or `{Gateway}.php` for core) — `meta()`, `boot()`, `fields()`, `validateSettings()`, `beforeSettingsUpdate()`, `register()` (addon only)
- No processor or confirmations yet.

After writing, call `AskUserQuestion`:
> "Chunk 2 done — gateway class created. Method slug: `{slug}`. Settings fields: `{list field keys}`. Check that field names match your gateway dashboard credential names. Any settings fields to add or rename?"

---

#### Chunk 3 — One-time payment (server side)
Files:
- `Onetime/{Gateway}Processor.php` — returns intent data / redirect URL to FluentCart checkout.
  Apply the 4b/4c idempotency decision here: pass `$paymentInstance->getIdempotencySeed()` as
  the gateway's native idempotency key/header if one exists, otherwise implement the
  vendor-object reuse fallback (REFERENCE.md § "Idempotency — preventing duplicate vendor
  charge sessions"; IDEMPOTENCY.md "Others" row names what it cannot recover). Do not skip this for a `hosted_redirect` gateway — a double-submitted
  Create-Payment/Create-Order call mints a second live vendor session either way.
- `Confirmations/{Gateway}Confirmations.php` — for `sdk_embedded`: `processOnetime()` AJAX path
  (subscription code added in Chunk 8). For `hosted_redirect` with no true webhook (per 4c):
  this class instead hooks `fluent_cart/before_render_redirect_page` as the PRIMARY
  confirmation trigger — see REFERENCE.md § "Hosted-redirect confirmation (return URL pattern)"
  for the full pattern (callback URL via `success_url`, defensive raw-URI param parsing,
  signature-param caution, shared static confirm methods with the webhook class).
- `Refund/{Gateway}Refund.php` — `processRemoteRefund()`

After writing, call `AskUserQuestion`:
> "Chunk 3 done — one-time payment server side complete. Charge flow: {describe: what data goes to JS / what confirmation AJAX action is / what finalizePayment does}. Idempotency: {native key/header used | vendor-session-reuse fallback implemented}. Does the gateway's charge API match these params? Any field name differences?"

---

#### Chunk 4 — Frontend JS + enqueue
Files:
- `assets/{gateway}-checkout.js` (or Vite entry for core) — SDK init, tokenization, AJAX submit
- `getEnqueueScriptSrc()` + `getLocalizeData()` wired into gateway class
- CSP extension if gateway requires specific iframe/script domains

After writing, call `AskUserQuestion`:
> "Chunk 4 done — frontend JS complete. SDK CDN: `{url}`. AJAX action: `{action}`. Localized data keys: `{list}`. Please test a one-time payment end-to-end in test mode now. Any JS errors or missing data in `fct_{slug}_data`?"

---

#### Chunk 5 — Webhook handler (payment events)

**If Step 4c found a true server-to-server webhook:** build it as normal — this is the
primary confirmation path.
Files:
- `Webhook/{Gateway}Webhook.php` — `init()`, `verifyAndProcess()`, signature verification, `handlePaymentCompleted()`, `handlePaymentFailed()`, `handleRefundUpdated()`

After writing, call `AskUserQuestion`:
> "Chunk 5 done — webhook handler complete. Webhook URL: `?fluent-cart=fct_payment_listener_ipn&method={slug}`. Events handled: `{list}`. Deduplication via `{add_option claim | GET_LOCK + done-row}` key `{key}`. Configure this webhook URL in your gateway dashboard, then trigger a test event. Does it reach WordPress and pass signature verification?"

**If Step 4c found redirect-back is the ONLY notification channel** (no dashboard webhook to
configure): the Confirmations page-hook built in Chunk 3 is already the primary path. This
chunk instead extracts the shared Execute/Query + finalize logic into `public static` methods
on `Webhook/{Gateway}Webhook.php` (`confirmSuccess()`, `confirmFailureOrCancel()`) so both the
Confirmations page-hook and the `?fluent-cart=fct_payment_listener_ipn&method={slug}` route —
kept registered as a documented fallback entry point only, not the primary trigger — funnel
through identical, atomically-guarded logic instead of two independent update paths. Update the
settings `webhook_info` field to say plainly that no dashboard webhook exists for this gateway,
instead of showing a URL to paste into a field that isn't there.

After writing, call `AskUserQuestion`:
> "Chunk 5 done — {gateway} has no true webhook, so this extracted shared confirmSuccess()/confirmFailureOrCancel() statics used by both the Chunk 3 page-hook and the fallback IPN route. Does this match the gateway's actual notification model?"

---

#### Chunk 6 — Helper class
Files:
- `{Gateway}Helper.php` — `mapPaymentStatus()`, `mapSubscriptionStatus()` (placeholder if no subs), `toGatewayAmount()`, `buildSubscriptionUpdateData()`, `createOrGetCustomer()`

After writing, show the full status map table, then call `AskUserQuestion`:

> "Chunk 6 done — helper class complete. Status map:
>
> | Gateway status | FluentCart status |
> |---|---|
> | {gateway status} | {fc status} |
> | ... | ... |
>
> Do these status strings match what your gateway actually returns in API responses and webhooks?
>
> {If Q2 = onetime}: One-time payment implementation is complete. Ready to move to Step 8 post-implementation checklist? Or do you want to add anything first?"

If Q2 = `onetime`: wait for user confirmation, then skip to Step 8.
If Q2 includes subscriptions: wait for user confirmation, then continue to Chunk 7.

---

*Chunks 7–10 only apply if subscriptions are required.*

**Store-managed support (Q6b).** Approach `none`: do this in place of Chunks 7–9, and do not
declare `subscriptions`; `manual` already works through the Chunk 3 one-time path. `native` /
`charge_first`: do this after Chunk 9. A store-managed subscription has no remote subscription
object.
- Add `manual_subscription` to `$supportedFeatures` (`native` / `charge_first` only), plus
  `system_subscription` for `system`.
- Every subscription branch in `makePaymentFromPaymentInstance()` calls
  `shouldChargeSubscriptionAsOneTime($paymentInstance)` first and takes the Chunk 3 one-time
  path when true.
- `system` only: the first payment saves a reusable mandate (Stripe:
  `setup_future_usage = off_session`) into subscription meta `active_payment_method`. Override
  `chargeRenewal($paymentInstance, $args)`: read the mandate at fire time, charge off-session
  with an idempotency key built from the renewal order uuid + `$args['attempt']`, confirm through the normal
  confirmation path, return `true`, `'processing'` or `WP_Error`. Override
  `reconcileRenewalCharge()` for `'processing'` charges, and `supportsSetupWithoutCharge()` when
  the gateway can save a mandate with no charge (free trials). Pattern: `Stripe.php`, `PayPal.php`.

After writing, call `AskUserQuestion`:
> "Store-managed support done. Features: `{list}`. Mandate saved as `{field}` (system only). Turn on store-managed billing, buy a subscription, then run a renewal from admin. Does the renewal charge (system) or send the pay link (manual)?"

---

#### Chunk 7 — Subscription processor + plan

**charge-first approach:**
Files:
- `Subscription/{Gateway}Plan.php` — `getOrCreatePlan()` with a product-meta cache keyed by `{mode}_{variation}_{interval}_{amount}_{currency}`, cached id checked on the gateway before reuse (this dedupes PLAN objects, not the charge itself — the initial charge's own idempotency is handled in Chunk 8, same as Chunk 3)
- `Subscription/{Gateway}SubscriptionProcessor.php` — returns intent data to JS (no charge here; charge happens in Confirmations)

**native approach:**
Files:
- `Subscription/{Gateway}SubscriptionProcessor.php` — creates gateway subscription object, returns redirect or intent.
  This is a Create-Subscription call with the same duplicate-mint risk as Create-Payment in
  Chunk 3 — apply the same idempotency decision from 4b/4c here (native key/header on the
  Create-Subscription call, or vendor-object-reuse fallback keyed off
  `$paymentInstance->getIdempotencySeed()`). Do not assume a resubmitted checkout is harmless
  just because it's a subscription flow, not a one-time charge.
- No Plan class needed

After writing, show the billing interval map, then call `AskUserQuestion`:
> "Chunk 7 done — subscription processor complete. Idempotency: {native key/header used | vendor-object-reuse fallback implemented}. Billing interval map:
>
> | FluentCart interval | Gateway cadence |
> |---|---|
> | daily | {value} |
> | weekly | {value} |
> | monthly | {value} |
> | quarterly | {value} |
> | half_yearly | {value} |
> | yearly | {value} |
>
> Does the gateway support all 6 intervals? Any minimum interval restriction or unsupported cadence?"

---

#### Chunk 8 — Subscription confirmations
Files:
- Extend `Confirmations/{Gateway}Confirmations.php` — add `processSubscription()`, `resolveIntent()`, `resolveCustomer()`, `handleSubscriptionFailure()` (charge-first: keep the payment, mark the order paid, log, schedule a cron retry that searches and adopts before creating — never refund; see DECISIONS D-05/D-06).
  Charge-first step (1) "charge card" is the same kind of vendor charge call as Chunk 3's
  one-time payment — apply the same idempotency handling (native key/header or
  `getIdempotencySeed()`-keyed session reuse) so a double-submitted subscription checkout
  doesn't charge the card twice.

After writing, call `AskUserQuestion`:

**charge-first:** "Chunk 8 done — subscription confirmations complete. Charge-first sequence: (1) charge card → (2) save payment method → (3) create subscription → (4) persist `vendor_subscription_id` → (5) `finalizePayment()`. If subscription creation fails after charge, the order stays paid and a cron retry (5 attempts, search-then-create) finishes the subscription. Test a subscription checkout now. Does the subscription object get created on the gateway side?"

**native:** "Chunk 8 done — subscription confirmations complete. Gateway creates and manages the subscription; FluentCart syncs via webhooks. Test a subscription checkout. Does the subscription object appear in your gateway dashboard?"

---

#### Chunk 9 — Subscription webhook events
Files:
- Extend `Webhook/{Gateway}Webhook.php` — add `handleInvoicePaid()`, `handleSubCancelled()`, `handleSubPaused()`, `handleSubResumed()`, `handleSubFailed()`
- `Subscription/{Gateway}Subscriptions.php` — `cancel()`, `reSyncSubscriptionFromRemote()`

After writing, show the webhook event → FluentCart side effect table, then call `AskUserQuestion`:
> "Chunk 9 done — subscription webhooks complete. Event map:
>
> | Gateway event | FluentCart action |
> |---|---|
> | {event} | {action} |
> | ... | ... |
>
> Trigger each subscription webhook event manually from your gateway dashboard. Verify `bill_count`, `next_billing_date`, and subscription status update correctly in FluentCart. Any events missing or mishandled?"

---

#### Chunk 10 — Polish + hardening
Changes:
- `isCurrencySupported()` — restrict to gateway's supported currencies if limited
- `getTransactionUrl()` / `getSubscriptionUrl()` — dashboard deep links. The core filter seeds
  `$url` with `''` (`OrderTransaction::getUrlAttribute()`), not an admin URL — `return $url;`
  on the no-match branch silently ships an empty link. If the gateway publishes a
  per-transaction deep-link URL structure, build it from `vendor_charge_id`. If it does not
  (confirm via WebSearch/docs — do not guess a path), fall back to a mode-aware merchant
  portal BASE url instead (SSLCommerz/bKash precedent) — never leave the empty-string
  passthrough as the final behavior. See REFERENCE.md § 3 for both variants.
- Final pass: every user-facing string in `__()`, every meaningful operation in `fluent_cart_add_log()`
- Remove every debug artifact before shipping: `ds(`, `var_dump(`, `error_log(`, and any
  hardcoded test-override URL/value left over from live-testing against a webhook capture tool
  (e.g. webhook.site/RequestBin-style URLs) that would shadow the real callback/return URL.
- Verify `Helper::encryptKey()` on all secrets in `beforeSettingsUpdate()`
- Walk the "Audit checklist" in `AUDIT.md` against the finished gateway
- Record verified provider facts (statuses, limits, idempotency behaviour, event list, date
  verified) in the gateway's `dev-docs/<slug>-api-facts.md`

After writing, call `AskUserQuestion`:
> "Chunk 10 done — implementation complete. Moving to Step 8 post-implementation checklist. Ready?"

---

### Step 8: Post-Implementation Checklist

Present this checklist to the user, then call `AskUserQuestion`:
> "Go through this checklist. Reply with any items that are NOT passing so I can fix them."

**Security**
- [ ] Webhook authenticated before any event is processed: signature check, or fetch-back + ownership gate + state match (TEMPLATES §5)
- [ ] Nonce verified on AJAX confirmation handlers (addon pattern)
- [ ] Transaction ownership verified (transaction belongs to this payment method)
- [ ] Secrets encrypted via `Helper::encryptKey()` in `beforeSettingsUpdate()`
- [ ] All user input via `sanitize_text_field()` / `wp_unslash()`

**Correctness**
- [ ] Amounts stored in cents (`Helper::toCent()`), converted correctly for gateway
- [ ] Zero-decimal currencies handled (JPY, KRW, etc.)
- [ ] `recurring_total` used for plan price, NOT `transaction->total`
- [ ] `order->type === Status::ORDER_TYPE_RENEWAL` checked before subscription vs initial flow
- [ ] `bill_count` from `Subscription::calculateBillCount()` (core), never a hand `+1`
- [ ] Atomic guard on the confirmation update: excludes every status it must not overwrite (succeeded, refunded, dispute_lost); `authorized` stays open so capture can finish it
- [ ] Webhook dedup atomic: `add_option` constant claim, or named lock + done-row with 409/200/500 (DECISIONS D-16); never a transient
- [ ] Idempotency on payment creation: native key/header passed, OR vendor-session-reuse
      fallback implemented (`PaymentInstance::getIdempotencySeed()` — see
      `.claude/skills/implement-fluent-cart-payment/IDEMPOTENCY.md`). This is a different concern from
      the atomic confirmation guard above — it prevents a duplicate Create-Payment call from
      minting a second live vendor session in the first place.
- [ ] Notification model confirmed and matches architecture: `hosted_redirect` gateways with no
      true server-to-server webhook use `fluent_cart/before_render_redirect_page` as the
      PRIMARY confirmation trigger (not a dedicated IPN listener); callback/return URL built
      from `success_url` (carries `method`), never a bare `getReceiptPageUrl()`
- [ ] `getTransactionUrl()` (and `getSubscriptionUrl()` if applicable) returns a real link, not
      an unchanged empty-string passthrough of the seeded `$url` argument
- [ ] No debug artifacts shipped: no `ds(`/`var_dump(`/`error_log(` calls, no hardcoded
      test-capture URLs (webhook.site, RequestBin, etc.) left overriding the real callback URL

**Subscriptions (charge-first)**
- [ ] Create fails after charge ⇒ order paid, retry marker + cron retry, search-and-adopt first; no refund (D-06)
- [ ] Status guards use `[pending, intended]`, never `=== 'pending'` (D-09)
- [ ] `vendor_subscription_id` written last, after the remote create, under a lock (D-08)
- [ ] `SubscriptionService::recordManualRenewal()` for confirmation-path renewals
- [ ] `SubscriptionService::recordRenewalPayment()` for webhook-path renewals
- [ ] `reSyncSubscriptionFromRemote()` implemented
- [ ] Initial charge (Chunk 8 step 1) has idempotency handling — same native key/header or
      `getIdempotencySeed()` session-reuse fallback as Chunk 3, not skipped because it's inside a subscription flow

**Subscriptions (store-managed `system` / `manual`)**
- [ ] Approach `none`: no `subscriptions` feature; `manual_subscription` not needed
- [ ] `native` / `charge_first`: `shouldChargeSubscriptionAsOneTime()` checked before any vendor-subscription logic
- [ ] No remote subscription created for a `manual` or `system` subscription
- [ ] `chargeRenewal()` reads the mandate at fire time and keys idempotency on `$args['attempt']` (system)
- [ ] `reconcileRenewalCharge()` overridden when `chargeRenewal()` can return `'processing'` (system)

**Subscriptions (native)**
- [ ] Invoice list filtered by `subscription` param (not all invoices)
- [ ] No EOT cancel listener: core `SubscriptionEOT::beforeDispatch()` already cancels the remote
- [ ] `SubscriptionService::syncSubscriptionStates()` called when no new payment
- [ ] Create-Subscription call (Chunk 7) has idempotency handling — native key/header or
      vendor-object-reuse fallback, so a resubmitted checkout can't mint a second live subscription

Fix any failing items before moving to Step 9.

---

### Step 9: Testing Guidance

Present this QA checklist, then call `AskUserQuestion`:
> "Run through these test cases in test/sandbox mode. Report any failures."

**One-time payments**
- [ ] Test mode payment succeeds and order status updates
- [ ] If true webhook exists: webhook confirms the payment (test without the confirmation return URL — webhook alone should work)
- [ ] If redirect-back is the only channel: success, failure, AND cancel redirects each land on the receipt page and confirm/mark-failed correctly; a stale reload of the receipt page (no vendor params in URL) does not wrongly mark a pending transaction as failed
- [ ] Double-click / resubmit the same checkout attempt does not create a second vendor payment session (idempotency)
- [ ] Refund from admin triggers remote refund and updates transaction
- [ ] Failed payment handled gracefully (no orphan transactions)
- [ ] Transaction detail page's dashboard link (`getTransactionUrl()`) opens a real vendor page, not `admin.php?page=fluent-cart`

**Subscriptions (if applicable)**
- [ ] Initial subscription — no trial, no signup fee
- [ ] Subscription with trial days ($0 first charge or no charge)
- [ ] Subscription with signup fee (charged immediately)
- [ ] Subscription with 100% coupon ($0 first payment, subscription still created)
- [ ] Renewal via webhook increments `bill_count` and updates `next_billing_date`
- [ ] No duplicate transactions on fast webhook + confirmation race condition
- [ ] Cancel from FluentCart admin cancels remote subscription
- [ ] Reactivation creates a new remote subscription

After user reports results, call `AskUserQuestion`:
> "Any test cases failing? If all pass, the gateway implementation is complete."

### Step 10: Learn from every run

Before hand-over, record in `.claude/skills/implement-fluent-cart-payment/DECISIONS.md`
(next number) every user correction, refuted claim, or choice between two designs made in
this run. A pattern a grep can catch goes into `scan-gateway.sh`. If it overturns text in
this wizard or `REFERENCE.md`, fix that text in the same edit.

---

## Key Reference Files

| Purpose | Path |
|---|---|
| Full code patterns & examples | `.claude/skills/implement-fluent-cart-payment/REFERENCE.md` |
| Settled decisions — do not re-decide (wins on conflict) | `.claude/skills/implement-fluent-cart-payment/DECISIONS.md` |
| Rules from real gateway incidents | `.claude/skills/implement-fluent-cart-payment/HARDENING.md` |
| Mechanical gate (run before hand-over) | `.claude/skills/implement-fluent-cart-payment/scan-gateway.sh` |
| Audit / reviewer-finding workflow + checklist | `.claude/skills/implement-fluent-cart-payment/AUDIT.md` |
| Idempotency rule (why/how, native vs fallback) | `.claude/skills/implement-fluent-cart-payment/IDEMPOTENCY.md` |
| Registration, auth headers, error shapes, settings fields, signatures | `.claude/skills/implement-fluent-cart-payment/TEMPLATES.md` |
| Security scan (critical/high findings report) | `.claude/skills/implement-fluent-cart-payment/SECURITY-SCAN.md` |
| Subscription lifecycle | `.claude/skills/workflow-subscriptions.md` |
| Order & transaction flow | `.claude/skills/workflow-orders.md` |
| Checkout flow | `.claude/skills/workflow-checkout.md` |
| AbstractPaymentGateway | `fluent-cart/app/Modules/PaymentMethods/Core/AbstractPaymentGateway.php` |
| AbstractSubscriptionModule | `fluent-cart/app/Modules/PaymentMethods/Core/AbstractSubscriptionModule.php` |
| SubscriptionService | `fluent-cart/app/Modules/Subscriptions/Services/SubscriptionService.php` |
| Status constants | `fluent-cart/app/Helpers/Status.php` |
| Stripe (native sub + embedded SDK) | `fluent-cart/app/Modules/PaymentMethods/StripeGateway/` |
| PayPal (native sub + hosted redirect) | `fluent-cart/app/Modules/PaymentMethods/PayPalGateway/` |
| Square (charge-first + JS SDK, addon) | `square-for-fluent-cart/includes/` |
| AuthorizeDotNet (charge-first + hosted) | `fluent-cart-pro/app/Modules/PaymentMethods/AuthorizeDotNetGateway/` |
| Mollie (charge-first + hosted redirect) | `fluent-cart-pro/app/Modules/PaymentMethods/MollieGateway/` |
