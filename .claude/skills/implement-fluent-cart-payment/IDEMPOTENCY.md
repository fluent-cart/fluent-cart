# Payment Idempotency Rules — Duplicate-Charge Prevention Standard

Every gateway integration MUST implement this standard. It exists because a checkout
can be submitted more than once for the same cart (double-click, double-tab, impatient
retry, lost response, network replay) and the customer must NEVER be charged twice —
while a retry after an observed failure must NEVER be blocked.

## The three layers

**Layer 1 — Order-level serialization (core, already implemented — do not duplicate).**
`CheckoutApi::placeOrder` acquires a MySQL named lock keyed on `cart_hash` BEFORE the
`prevOrder` read, so concurrent submissions of one cart resolve to ONE draft order and
ONE charge transaction uuid. Gateways get this for free. Never add your own checkout-attempt
lock inside a gateway (row-scoped locks are fine, see NEVER). Never move the core lock later in the flow — locking after the prevOrder
read reopens the two-orders/two-uuids race that no gateway-side key can close.

**Layer 2 — Gateway-native idempotency (every gateway implements).**
Layer 1 cannot cover a request that REACHED the gateway but whose response was lost
(timeout, closed tab, fatal after POST). Only the gateway's own dedupe can. Every
POST that MOVES MONEY MUST carry the gateway's native idempotency mechanism, keyed as
specified below. Key the charge, not the intent — see "Which calls get a key".

**Layer 3 — Webhook reconciliation (safety net).**
In the gateway's success webhook: if the order already has a succeeded charge
transaction with a DIFFERENT vendor id, do not record a second payment silently —
log it for the admin. No auto-refund (DECISIONS D-15).

## Which calls get a key

A key belongs on a call ONLY when both hold:

1. **The call moves money or completes an irreversible action** — charge, capture,
   refund, payment intent confirm, subscription create. A call that merely *reserves
   intent* (PayPal `POST /v2/checkout/orders`, which the buyer must still approve and
   the client must still capture) creates nothing that can double-charge. Keying it
   buys no protection.
2. **The object the key replays outlives the key's window** — the seed is stable for
   the whole life of a PENDING transaction (days). If the gateway object expires sooner,
   a later attempt replays a DEAD id at the buyer. PayPal orders die after 3h while
   Orders V2 stores request ids for 6h by default (extendable to 72h); a keyed
   order-create therefore bricks abandoned-then-resumed carts.

Failure mode when (2) is violated: the replay is HTTP 200, so
`makePaymentFromPaymentInstance` returns success, `finalizeOrder` never marks the
transaction FAILED, `payment_attempt` never bumps — the seed never rolls and the buyer
is locked out for the id's entire retention window. This is exactly why PayPal
order-create carries no `PayPal-Request-Id` (regression shipped in #2182, reverted).

When a call fails test (1), protect it the way the gateway intends instead: reuse the
existing vendor object (`transaction->meta['paypal_order_id']`) when its charge-material
state still matches, and rely on the gateway's own per-object capture dedupe plus
Layer 3.

## Key construction — the contract

```php
$seed = $paymentInstance->getIdempotencySeed();   // NEVER build your own seed
$fingerprint = [ /* every charge-material request param — see below */ ];
$key = $seed ? 'fct_<gateway>_<object>_' . md5($seed . '|' . wp_json_encode($fingerprint)) : null;
```

- `PaymentInstance::getIdempotencySeed()` is the ONLY seed source. It is stable across
  duplicate submissions (transaction uuid survives draft-order re-submission) and fresh
  after an observed failure (`payment_attempt` is bumped in
  `CheckoutProcessor::getAdjustedOrder` when a FAILED transaction is re-submitted).
  This is what guarantees "duplicates dedupe, retries never block."
- Fingerprint MUST include every parameter that changes what the customer is charged:
  amount/total, currency, customer/payer id, line items/plan/price ids, trial end,
  mode. Rule of thumb: if changing the param should produce a DIFFERENT charge, it
  belongs in the fingerprint; a param left out + changed body = gateway 400
  (same-key/changed-parameters) that bricks checkout for the key's lifetime.
- Fingerprint MUST exclude volatile decoration (metadata filters, timestamps,
  request-scoped urls) — a volatile param in the fingerprint changes the key on a
  genuine duplicate and silently reopens the double-charge window.
- Build the fingerprint AFTER the last `apply_filters` that can mutate the request
  body, from the FILTERED array — never from pre-filter values.
- Time-derived params (e.g. trial_end) on a keyed native create MUST be anchored to a stable
  point (`transaction->created_at`), never `time()`/`now`; volatile bodies break replay. Fall
  back to now only when the anchored value is already past (Stripe `Processor.php`).
  Charge-first creates anchor on local `next_billing_date` (HARDENING §5).
- `$seed === ''` (no charge transaction) ⇒ send NO idempotency key. Never fall back
  to a shared constant.

## Native mechanism per gateway

| Gateway | Mechanism |
|---|---|
| Stripe | `Idempotency-Key` request header (24h window). Reused key + changed body = 400 `idempotency_error` — fingerprint must cover every charge-material param or checkout bricks |
| PayPal | `PayPal-Request-Id` request header (Orders V2 keys retained 6h by default, extendable to 72h). Reused id + identical body replays the cached response; reused id + changed body = 422 `DUPLICATE_REQUEST_ID`. Use ONLY on supported money-moving calls (capture, refund) — NEVER on two-step `POST /v2/checkout/orders`, whose order expires in 3h and would be replayed dead |
| Square | `idempotency_key` body field |
| Mollie | `Idempotency-Key` request header |
| Others | Consult the API docs; if the gateway has NO native mechanism, implement vendor-object reuse: before create, check `transaction->vendor_charge_id` / `subscription->vendor_subscription_id`; if set, retrieve the object and reuse it when its charge-material state still matches — create only when absent or mismatched. This cannot recover a create whose response was lost (no id was stamped): look the object up by our uuid in its metadata, or say the gap in the PR |

## ALWAYS

- Pass the key on EVERY money-moving POST: charges, payment intents, subscriptions,
  checkout sessions. Exception: a create that charges nothing (the $0 trial Stripe switch
  create) is guarded by lock + re-read instead (Gateway notes). Auditing one path and missing another (e.g. hosted checkout while
  fixing onsite) leaves a live double-charge path. Order/intent-reservation calls are
  excluded — see "Which calls get a key".
- Return `WP_Error` from `makePaymentFromPaymentInstance` on a definite create failure
  (4xx, explicit decline) — never swallow it into a success-shaped response. An unresolved
  outcome (no status, 5xx, timeout) replays the same key first (HARDENING §2, D-14). Core relies on it:
  `finalizeOrder` marks the charge transaction FAILED on `WP_Error`, which is what
  bumps `payment_attempt` and gives the next resubmit a fresh key. (A client-side
  result leaves the transaction pending only while the gateway object is still retryable
  (requires action, processing): the same key resolves to it for re-confirmation. A
  terminal client-side decline is marked failed by the AJAX confirmation, like Stripe
  `Confirmations.php`, so the next submit gets a new key — see REFERENCE §7.)
- Use distinct key prefixes per object type (`fct_stripe_pi_`, `fct_stripe_sub_`,
  `fct_stripe_cs_`) so different objects for one transaction never collide.
- Persist returned vendor ids immediately (`vendor_charge_id`,
  `vendor_subscription_id`) — they are Layer 3's input and the no-native-support
  fallback's input.

## NEVER

- Never key on raw `transaction->uuid` directly — bypasses the retry-attempt rule and
  can replay a failed attempt's cached error at a retrying customer.
- Never include the full request body in the fingerprint — volatile metadata makes
  every duplicate a "new" request.
- Never decide which local order payment statuses may retry inside a gateway. That is
  core's decision (`Status::getPaymentRetryableStatuses()` in `placeOrder`). Blocking on the
  remote object's own succeeded or in-flight state is required (see below).
- Never re-serialize `placeOrder` inside a gateway module (Layer 1 owns it).
  Gateway locks are fine for their own rows: the transaction around its own keyed create
  (Square `fct_sq_txn_{id}`, HARDENING §2), vendor-id writes, webhook events, the
  subscription row. Scope each lock to the row it mutates.
- Never treat a gateway "already exists / duplicate request" response as a fatal
  error — resolve it to the original object and continue the success path.
- Never return `WP_Error` with a "please refresh to see your order status" message
  for a guard branch that already confirmed success locally (e.g. remote status
  `succeeded` synced via `confirmPaymentSuccessByCharge`/`syncOrderStatuses`
  before the return). Checkout's GET render has no order/cart-stage check — refresh
  reloads the same payment form, not a receipt. If local state is already
  success, return a success-shaped response with `redirect_to` from
  `makePaymentFromPaymentInstance()` (`FluentCartCheckoutHandler.js` reads `redirect_to`), or
  `redirect_url` from a gateway's own confirm AJAX (`stripe-checkout.js`), with
  `$transaction->getReceiptPageUrl()`, so the frontend navigates the user
  there — don't rely on a manual refresh to do work the page doesn't do.
  Genuine in-flight blocks (`processing`/`requires_capture`, no local success
  yet) are correctly stopped, but "refresh and try again" is still misleading
  there too — say wait/do-not-resubmit, not refresh.

## Gateway notes

- A card token minted per submit means Layer 1 does not cover the charge; the charge key must.
- Square has no PaymentIntent; the payment key is the only replay guard.
- No Idempotency-Key on the Stripe switch create (one request; lock + re-read guard it).
- `isRecoveryRetryable` = no status, >= 500, 408/409/429, KEY_REUSED.
- KEY_REUSED is unresolved only on the same attempt, not a blanket "already done" (refuted).
- WeChat has no idempotency header: reuse the vendor object (`out_trade_no`).

## VERIFY (all six, per gateway, before claiming done)

1. Double submission of same attempt → exactly ONE gateway object, ONE charge.
2. Retry after FAILED attempt → NEW gateway object; retry is not blocked, no cached
   error replayed.
3. Cart edited between attempts (price/coupon/trial/customer email) → fresh key, no
   same-key/changed-parameters 400.
4. Response lost after POST reached gateway, user resubmits → gateway returns the
   ORIGINAL object, no second charge.
5. Every create path audited — onsite AND hosted AND subscription AND one-time.
6. Attempt abandoned, gateway object left to EXPIRE, buyer resumes the same cart → a
   fresh, payable object. If the key replays an expired id, the key does not belong on
   that call. Compare the gateway's object lifetime against its key-retention window
   before adding any key.
