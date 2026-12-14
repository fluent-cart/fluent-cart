# Implementing System Auto-Charge (Invoice Engine) in a Payment Gateway

How to make a FluentCart gateway support **store-billed subscriptions**: `manual_subscription` (customer pays each renewal invoice via Pay Now) and `system_subscription` (FluentCart charges the saved payment method off-session on each invoice's due date).

Reference implementation: **Stripe** — `app/Modules/PaymentMethods/StripeGateway/Stripe.php` (`chargeRenewalInvoice`, `reconcileRenewalCharge`), consent capture in `resources/public/payment-methods/stripe-checkout.js`, token persistence in `StripeGateway/Confirmations.php:663-672`.

---

## The division of labor

**FluentCart owns** (you must NOT re-implement any of this):

- Invoice creation, due dates, `payment_scheduled` state, and the pay-now flow
- Scheduling the charge attempt on the due date (Action Scheduler)
- The retry ladder (grace-period-anchored offsets), exhaustion bookkeeping, and the charge-failed email
- Daily reconciliation of async charges, with a bounded check budget
- Dunning: `pending` → `past_due` → `expired`, reminders, Pay Now fallback
- Cancelling queued attempts when the invoice is paid, voided, or the subscription is paused/canceled
- Demoting the subscription to plain `manual` if your gateway loses the capability

**The gateway owns exactly four things:**

1. Declaring its capabilities
2. Taking the FIRST payment as a one-time charge and **saving the token** (with consent)
3. `chargeRenewalInvoice()` — one off-session charge attempt
4. `reconcileRenewalCharge()` — one status re-check for an async charge

---

## Step 1 — Declare capabilities

```php
public array $supportedFeatures = [
    'payment',
    'refund',
    // Customer can pay a store-billed subscription's invoice through this
    // gateway as a ONE-TIME charge (no vendor subscription, no conversion):
    'manual_subscription',
    // FluentCart may charge this gateway's saved token off-session:
    'system_subscription',
];
```

Rules:

- `system_subscription` **requires** `manual_subscription` semantics (the first payment and every Pay Now fallback are one-time charges).
- Never declare `system_subscription` unless the gateway can charge a stored token **server-side, without customer interaction** (merchant-initiated transaction / off-session support).
- `CheckoutProcessor` resolves new store-managed subscriptions to `system` only when the store setting `subscription_system_charge` is on **and** your gateway declares `system_subscription`; otherwise `manual`. `SubscriptionManagementMode::sanitizeCollectionMethod()` enforces this at the write boundary — you cannot get `system` stored against an incapable gateway.

Optionally, if your gateway can **save a payment method without charging** (SetupIntent-style), also override:

```php
public function supportsSetupWithoutCharge(): bool
{
    return true; // only for flows that actually implement it (see Step 2b)
}
```

This unlocks `system` subscriptions on carts with **nothing payable now** (free trials without a signup fee). Without it, zero-payable trial carts hide your gateway under store-managed mode — a $0 charge would be rejected, and a trial whose card was never saved could never bill.

## Step 2 — First payment: one-time charge + token save

In `makePaymentFromPaymentInstance()`, **before** any vendor-subscription / manual→automatic conversion branch:

```php
if ($this->shouldChargeSubscriptionAsOneTime($paymentInstance)) {
    return $this->handleSinglePayment($paymentInstance); // your one-time path
}
```

`shouldChargeSubscriptionAsOneTime()` (on `AbstractPaymentGateway`) is true for manual/system subscriptions under store-managed rules. This is the invariant the whole feature rests on: **no vendor subscription may ever be created for a store-billed subscription.**

Client-side render mode must match: consult `SubscriptionManagementMode::currentCheckoutChargesOneTime()` wherever you decide between one-time and subscription payment UI (Stripe: `shouldRenderAsSubscriptionMode()`; PayPal: SDK `intent` parameter).

For `system` subscriptions, during the one-time charge:

1. **Capture consent.** The checkout must show a save-payment-method consent (see `system_consent` in Stripe's `getOrderInfo()` + `stripe-checkout.js`). Never vault silently.
2. **Vault the method** with your gateway's future-usage flag (Stripe: `setup_future_usage = 'off_session'`).
3. **Persist on confirmation** (your webhook/confirmation path, once the charge is confirmed):
   - `$subscription->vendor_customer_id` — your gateway's customer id
   - subscription meta `active_payment_method`:

```php
$subscription->updateMeta('active_payment_method', [
    'vendor_method_id' => $vendorPaymentMethodId,   // REQUIRED — read at charge time
    'method'           => 'card',
    'details'          => [
        'brand' => $brand, 'last_4' => $last4,
        'exp_month' => $m, 'exp_year' => $y,
        'payment_method_id' => $vendorPaymentMethodId, // card-switch flow shape
    ],
]);
```

The charge engine reads this meta **at fire time** — never snapshot the token into the scheduled action, the order, or the transaction. A customer who updates their card mid-cycle must be charged on the new card with zero rescheduling.

## Step 2b — Standard: save-without-charge for zero-payable carts (the "setup flow")

Only if you declared `supportsSetupWithoutCharge()`. This is a STANDARD flow — every gateway that implements it follows the same contract, so checkout JS, gateway gating, and the invoice engine behave identically regardless of gateway.

Reference implementations:

- **Stripe** (SetupIntent): `Processor::handleSetupOnlyPayment()`, `Confirmations::confirmSetupIntent()` (system branch), setup-mode Elements in `stripe-checkout.js`
- **PayPal** (Vault v3 setup token): `Processor::handleSetupOnlyPayment()`, `Processor::confirmVaultSetup()`, `PayPal::confirmPayPalVaultSetup()`, setup-mode buttons in `paypal-checkout.js`; full walkthrough in `paypal-zero-payment-setup.md`

The contract:

1. **Route** — in your one-time branch, when the subscription is `system` **and** `$paymentInstance->transaction->total <= 0`, route to a setup-only flow instead of creating a zero-amount charge.
2. **The buyer must agree to save the payment method.** Two valid patterns, by gateway UI:
   - **Gateway approval popup carries the agreement** (PayPal Vault) — the buyer approves saving their account inside PayPal's own popup, so the checkout shows only an informational disclosure (`system_consent`) beside the button; no separate form checkbox.
   - **No such popup** (Stripe Elements) — the checkout must render a required consent checkbox (`_fct_system_consent`) and the server rejects the checkout when `App::request()->get('_fct_system_consent') !== 'yes'`. Never vault silently.
3. **Predict the total consistently** — `getOrderInfo()` returns `intent.mode = 'setup'`. The transaction does not exist yet at render time, so every frontend zero-payable decision (mode selection, SDK parameters) must predict `transaction->total` with the SAME full payable-now computation: items + shipping + additive taxes. An items-only check diverges on carts whose items are free but whose shipping/fee/tax is not (see `PayPal::getPayableNowTotal()`).
4. **Create + bind the vault object** — create it with off-session/merchant usage, store its id on the pending transaction, and make the confirm endpoint verify the id it receives matches the stored one, so a forged or stale approval can never attach to the wrong transaction.
5. **Confirm under a transaction-scoped lock** — serialize confirmations on the TRANSACTION (uuid), not on the vault object id: a checkout resubmission mints a new vault object for the same transaction, and object-keyed locks let old- and new-object confirmations run concurrently. Re-check the binding under the lock and reject stale approvals. The binding WRITE (replacing the stored vault object id on resubmission) must take the same lock — an unlocked writer lets replacement interleave with an in-flight confirmation, defeating the re-check.
6. **Persist + complete idempotently** — persist `vendor_customer_id` + `active_payment_method` (same shapes as Step 2), mark the $0 transaction succeeded, and complete the order through your normal status-sync path — `syncOrderStatuses()` then activates the trial via `maybeActivateManualSubscription()`. Do not activate the subscription yourself. An already-succeeded transaction must still re-run the idempotent sync (repairs a confirmation that died between the transaction write and the sync). Key the vault exchange on the vault object id where the gateway supports request ids.
7. **Surface setup unavailability** — if a prerequisite fails at page render (e.g. PayPal's SDK id token), flag it through to the checkout JS so it shows an actionable error and restores the payment-method selector instead of rendering a dead button.
8. The trial-end invoice is then charged by the engine through your `chargeRenewalInvoice()` like any other system renewal — nothing else to build.

## Step 3 — `chargeRenewalInvoice(PaymentInstance $paymentInstance, $args = [])`

Called by `SystemChargeService::executeCharge()` on the invoice due date (and on each retry). Contract:

| Return | Meaning | Your obligations before returning |
|---|---|---|
| `true` | Payment **confirmed** | You already ran your normal charge-confirmation path (see below) |
| `'processing'` | Charge accepted, not settled (bank debits etc.) | You stored the vendor charge/intent id on the transaction |
| `WP_Error` | Definitive failure | Human-readable, gateway-supplied reason in the message |

Never throw. Never change `payment_status` yourself. Never schedule your own retry.

```php
public function chargeRenewalInvoice(PaymentInstance $paymentInstance, $args = [])
{
    $order        = $paymentInstance->order;
    $transaction  = $paymentInstance->transaction;   // the invoice's pending transaction
    $subscription = $paymentInstance->subscription;

    if (!$order || !$transaction || !$subscription) {
        return new \WP_Error('invalid_instance', __('…', 'my-textdomain'));
    }

    // 1. Token — fire-time read, both meta shapes:
    $meta  = $subscription->getMeta('active_payment_method', []) ?: [];
    $token = Arr::get($meta, 'vendor_method_id') ?: Arr::get($meta, 'details.payment_method_id');
    if (!$subscription->vendor_customer_id || !$token) {
        return new \WP_Error('missing_token', __('No saved payment method…', 'my-textdomain'));
    }

    // 2. Amount/currency come from the LOCAL transaction — never recompute,
    //    never trust anything client-sent. Normalize to your gateway's unit
    //    (FluentCart stores cents; convert for zero-decimal currencies etc.).
    $amount   = (int) $transaction->total;
    $currency = $transaction->currency;

    // 3. Idempotency — key on order + attempt so a double-fired scheduler
    //    action can never create two charges, but a genuine retry (new
    //    attempt number) creates a fresh one:
    $attempt        = max(1, (int) Arr::get($args, 'attempt', 1));
    $idempotencyKey = 'fct_system_charge_' . $order->id . '_' . $attempt;

    $charge = $this->api()->createOffSessionCharge(/* … */);
    if (is_wp_error($charge)) {
        return $charge;
    }

    // 4. ALWAYS record the vendor charge id on the transaction first — the
    //    reconciliation loop and duplicate-webhook dedup key on it:
    $transaction->update(['vendor_charge_id' => $charge['id']]);

    if ($charge['status'] === 'succeeded') {
        // 5. Success MUST flow through your normal charge-confirmation path —
        //    the same one your webhook uses. That path marks the transaction
        //    succeeded and calls StatusHelper::syncOrderStatuses(), which
        //    atomically claims pending→paid and fires
        //    fluent_cart/renewal_invoice_paid → the invoice engine advances
        //    next_billing_date, bill_count, EOT, and dispatches
        //    SubscriptionRenewed. Do NOT set payment_status or fire renewal
        //    events yourself.
        (new MyConfirmations())->confirmPaymentSuccessByCharge($transaction, $charge);
        return true;
    }

    if ($charge['status'] === 'processing') {
        return 'processing';
    }

    return new \WP_Error('charge_failed',
        Arr::get($charge, 'failure_message') ?: __('Automatic charge failed.', 'my-textdomain'));
}
```

What the engine does with each return:

- `true` → logs success, fires `fluent_cart/subscriptions/system_charge_succeeded`.
- `'processing'` → writes a `processing` marker (scoped to this order), schedules a daily reconciliation check (max 7), holds the invoice in `payment_scheduled`, and shields it from dunning. Success is announced only when the payment actually confirms (via `renewal_invoice_paid`).
- `WP_Error` → invoice flips to `pending`, charge-failed email, next retry scheduled at the grace-anchored offset (or exhaustion recorded); dunning takes over.

## Step 4 — `reconcileRenewalCharge(PaymentInstance $paymentInstance)`

Called daily while a charge is `processing` (recovers lost webhooks). Contract:

| Return | Meaning |
|---|---|
| `true` | Settled — and you already confirmed it through the normal path |
| `'processing'` | Still settling — check again tomorrow |
| `WP_Error` | Definitively failed |

Critical rule: **a transient API error is `'processing'`, never `WP_Error`** — failing a payment that may have settled risks double collection (the engine deliberately never auto-retries after a processing timeout for the same reason).

```php
public function reconcileRenewalCharge(PaymentInstance $paymentInstance)
{
    $transaction = $paymentInstance->transaction;
    if (!$transaction || !$transaction->vendor_charge_id) {
        return new \WP_Error('missing_intent', __('…', 'my-textdomain'));
    }

    $charge = $this->api()->getCharge($transaction->vendor_charge_id);
    if (is_wp_error($charge)) {
        return 'processing'; // transient — retry tomorrow, never fail
    }

    if ($charge['status'] === 'succeeded') {
        (new MyConfirmations())->confirmPaymentSuccessByCharge($transaction, $charge);
        return true;
    }
    if ($charge['status'] === 'processing') {
        return 'processing';
    }
    return new \WP_Error('charge_failed', Arr::get($charge, 'failure_message', ''));
}
```

## Step 5 — Webhooks

Your charge-succeeded webhook will often arrive for a renewal transaction you already confirmed synchronously, or for a `processing` charge the reconciler is watching. Requirements:

- Look the transaction up by `vendor_charge_id` and route to the **same** confirmation path. `syncOrderStatuses()`'s atomic pending→paid claim makes double confirmation safe.
- `SubscriptionService::recordRenewalPayment()` (used by vendor-subscription webhooks) already dedupes on `vendor_charge_id` under an advisory lock — renewal invoices paid through the invoice engine never go through it, but if your gateway shares webhook handlers, keep the paths distinct by order `type`.

## Step 6 — Payment method updates

When the customer saves a new payment method for a system subscription (your card-update flow):

1. Write the new token to `active_payment_method` (same shape as Step 2) — nothing needs rescheduling; the next attempt reads the new token.
2. Call `SystemChargeService::clearFailureState($subscription)` — drops the stale decline message shown in the portal/admin **without** touching retry bookkeeping or idempotency counters.

See `StripeGateway/UpdateCustomerPaymentMethod.php` for the reference flow.

## Hooks you may care about

| Hook | Fires when |
|---|---|
| `fluent_cart/subscriptions/system_invoice_scheduled` | Invoice created ahead of an automatic charge (payload: subscription, order, parent_order, customer, transaction) |
| `fluent_cart/subscriptions/system_charge_succeeded` | Charge confirmed (sync or deferred) |
| `fluent_cart/subscriptions/system_charge_failed` | An attempt failed (payload includes attempt, error, next_retry_at) |
| `fluent_cart/subscriptions/system_charge_failed_notification` | Customer notification dispatch (gated by `…/system_charge_failure_notify`, default first failure only) |
| `fluent_cart/subscriptions/system_charge_disabled` | Subscription demoted to manual |
| `fluent_cart/subscriptions/system_charge_retry_offsets` (filter) | Tune retry offsets (days after due date; sorted, capped at 9 retries) |

## Pitfalls (each of these has bitten a real implementation)

- **Don't snapshot the token** into the scheduled action or order — fire-time meta read only.
- **Don't set `payment_status`/`total_paid` yourself** — the confirmation path derives them from transactions and claims the paid transition atomically; pre-setting suppresses `renewal_invoice_paid` and the subscription is re-invoiced forever.
- **Don't fire `SubscriptionRenewed` or advance `next_billing_date` yourself** — `handleInvoicePaid()` owns both for store-billed subscriptions.
- **Don't retry inside the gateway** — return `WP_Error` and let the engine's ladder run; your own retry breaks the idempotency-per-attempt scheme.
- **Don't convert store-billed subscriptions to vendor subscriptions** — check `shouldChargeSubscriptionAsOneTime()` before every conversion branch.
- **Zero-decimal / minor-unit currencies** — FluentCart amounts are cents; convert per your gateway's convention (see `CurrenciesHelper::isZeroDecimal`).
- **PHP 7.4** — no spread with string keys, no null-safe operator, no match.

## Test checklist before declaring `system_subscription`

Integration-test harness: `tests/codeception/Support/FakeSystemGateway.php` is the scriptable reference double for the engine's contract, and `SystemChargeNowTest` / `UpcomingChargeEmailTest` / `TrialSetupAdmissionTest` show the fixture patterns (system subscription + open invoice, settings flips with the StoreSettings static flush, `pre_wp_mail` capture). Model your gateway's engine-facing tests on them.

- [ ] Store-managed checkout with consent → one-time charge, no vendor subscription, `collection_method = system`, token in `active_payment_method`
- [ ] Due-date charge succeeds → invoice paid, `next_billing_date` +1 interval from due date, `bill_count` +1, `system_charge_succeeded` fired once
- [ ] Declined charge → invoice `pending`, charge-failed email once, retry queued at the grace-fraction offset, retries stop at exhaustion
- [ ] `'processing'` charge → invoice stays scheduled, no dunning; webhook confirms → deferred success; webhook lost → reconciler confirms; reconciler times out → pending, **no auto-retry**
- [ ] Duplicate scheduler fire (same order + attempt) → exactly one vendor charge (idempotency key)
- [ ] Customer pays manually while a charge is queued → queued attempt unscheduled, no double charge
- [ ] Pause → charge skipped/unscheduled; resume → re-queued; void → charge never fires
- [ ] Payment method updated mid-cycle → next attempt uses the new token; stale decline message cleared
- [ ] Gateway deactivated → next attempt demotes to manual, invoice released with pay-now email
