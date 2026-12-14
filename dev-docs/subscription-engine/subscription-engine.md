# The Subscription Engine

How FluentCart bills recurring products — the two competing models (gateway-managed and store-managed), the machinery each one uses, and the shared spine they both write through.

> **Supersedes** `manual-subscriptions.md` and `manual-subscription-billing-flow.md`, both of which predate Subscription Management Mode and describe a `collection_method` rule that no longer holds.

---

## 1. The one idea

Every subscription answers a single question: **who owns the billing schedule — the payment gateway, or FluentCart?**

That answer is the `fct_subscriptions.collection_method` column, and it decides everything downstream: whether a renewal is a webhook you receive or a renewal you generate, whether dunning is Stripe's retry ladder or FluentCart's grace period, whether an admin can edit the recurring amount.

| `collection_method` | Who bills | Renewal arrives as | Dunning owned by |
|---|---|---|---|
| `automatic` | The **gateway**, via a vendor subscription object (Stripe `sub_…`, PayPal `I-…`) | An inbound **webhook** | The gateway |
| `manual` | **FluentCart**, via the renewal engine; the customer pays each renewal by hand | A **renewal** you generate on a cron | FluentCart (reminders → past_due → expired) |
| `system` | **FluentCart**, via the renewal engine; a saved token is charged automatically | A **renewal** you generate, then charge off-session | FluentCart (retries → past_due → expired) |

`manual` and `system` are the same engine. `system` just adds a saved payment method and an automatic charge attempt per renewal. The predicate that groups them is `Subscription::usesRenewalEngine()` (`app/Models/Subscription.php:445`) — **that method, not `collection_method` itself, is the real store-managed test**, and it appears as a guard throughout the codebase.

```
                        collection_method
                               │
              ┌────────────────┴────────────────┐
              │                                 │
        'automatic'                    usesRenewalEngine()
       gateway-managed                        │
              │                    ┌──────────┴──────────┐
     vendor subscription       'manual'              'system'
     gateway bills it       customer pays       token charged
     webhook tells us       each renewal        automatically
```

**Reading by type:** `automatic` → §3. `manual` → §4 (it's the base of the renewal engine — no separate "manual" heading). `system` → §4 **plus** §5 (the auto-charge delta). §7 compares all three side by side.

---

## 2. How the method is decided

Exactly one place, exactly once — at checkout. `CheckoutProcessor::determineCollectionMethod()` (`app/Helpers/CheckoutProcessor.php:975`):

```
store_managed?  → SubscriptionManagementMode::resolveCollectionMethodFor($gateway)
                    → 'system'  if subscription_system_charge = yes AND gateway has 'system_subscription'
                    → 'manual'  otherwise
gateway_managed → 'automatic'  if gateway has 'subscriptions'
                → 'manual'     otherwise
```

Two inputs: a **store setting** and a **gateway capability**.

### The setting

`app/Modules/Subscriptions/Services/SubscriptionManagementMode.php`, stored in the `fluent_cart_store_settings` option blob, rendered on the Subscriptions settings tab (`api/StoreSettings.php:1301`), sanitized by whitelist in `FluentMetaRequest.php:119`.

| Key | Values | Default |
|---|---|---|
| `subscription_management_mode` | `gateway_managed` \| `store_managed` | `gateway_managed` |
| `subscription_system_charge` | `yes` \| `no` | `no` |

`subscription_system_charge` is inert under `gateway_managed` — `isSystemChargeEnabled()` returns `false` outright unless the mode is store-managed (`:77`).

### The full decision matrix

| Mode | System charge | Gateway | Result |
|---|---|---|---|
| gateway_managed | (ignored) | has `subscriptions` | `automatic` |
| gateway_managed | (ignored) | no `subscriptions` (COD, bank transfer) | `manual` |
| store_managed | off | any (`manual_subscription` or no `subscriptions`) | `manual` |
| store_managed | on | has `system_subscription` (Stripe, PayPal) | `system` |
| store_managed | on | no `system_subscription` (`manual_subscription` gateways, COD…) | `manual` |

A per-gateway filter gets the last word: `fluent_cart/subscription_collection_method_{gateway}` (`CheckoutProcessor.php:953`).

### The durable stamp — why flipping the setting is safe

A store-managed subscription also gets `config['management_mode'] = 'store_managed'` written onto its row (`CheckoutProcessor.php:935`).

This exists because **payment paths must consult the stamp, not the live setting**. Gateways contain legacy logic that converts a `manual` subscription to `automatic` when it is paid through a subscription-capable gateway (`Stripe.php:122` → `convertManualSubscription()` at `:154`; `PayPal.php:132` → `:165`). Without the stamp, a merchant who flipped back to `gateway_managed` would silently convert every store-managed subscription into a vendor subscription the next time a customer paid a renewal.

`AbstractPaymentGateway::shouldChargeSubscriptionAsOneTime()` (`:278`) is the enforcement point:

- `automatic` subscription → `false` (keeps billing at the vendor, untouched by a flip to store-managed)
- **stamped** store-managed subscription → `true` **regardless of the current setting** — it can never be converted
- unstamped `manual` (pre-feature legacy) → follows the live setting

**Net effect: flipping the mode affects new checkouts only.** No existing subscription ever changes billing model. This is the single most important invariant in the feature.

### Gateway capability flags

Declared as `$supportedFeatures` on each gateway; tested with `AbstractPaymentGateway::has()` (`:52`).

| Gateway | `subscriptions` | `manual_subscription` | `system_subscription` | `offline` | `switch_payment_method` | `card_update` |
|---|---|---|---|---|---|---|
| **Stripe** | ✅ | ✅ | ✅ | — | ✅ | ✅ |
| **PayPal** | ✅ | ✅ | ✅ | — | ✅ | ✅ |
| COD / offline | — | — | — | ✅ | — | — |
| Authorize.net, Mollie, Paddle (pro) | ✅ | ✅ | — | — | — | Paddle only |
| Square, Paystack, Flutterwave, Razorpay (addons) | ✅ | — | — | — | — | — |
| MercadoPago, SSLCommerz (addons) | — | — | — | — | — | — |

`manual_subscription` says nothing about `system_subscription` — it only claims a gateway has a working one-time-charge path for a store-managed subscription's first payment. See [manual_subscription](#manual_subscription-adding-store-managed-support-to-a-third-party-gateway) below for what a gateway must actually implement to claim it, and the [rendering guide](./payment-rendering-and-conversion-guide.md) for how it's consumed at checkout.

Two traps worth knowing:

1. **`has('subscriptions')` is auto-appended** by the constructor whenever a subscription module is injected (`AbstractPaymentGateway.php:38`) — so the literal `$supportedFeatures` array under-reports it. Razorpay, for example, declares `'subscription'` (a typo, a dead string) but still reports `subscriptions` because it injects a module. This is why `has('subscriptions')` is the only reliable "can create a vendor subscription" test — never read `$supportedFeatures` directly.
2. **`has('switch_payment_method')` always returns `false`.** It is an *associative* entry (`'switch_payment_method' => ['supported_gateways' => [...]]`), and `has()` does `in_array` over values. Every call site correctly reads it with `Arr::get($gateway->supportedFeatures, 'switch_payment_method')` instead (`Subscription.php:587`).
3. **`manual_subscription` and `system_subscription` are independent flags.** A gateway can have one without the other (Authorize.net/Mollie/Paddle have `manual_subscription` only), both (Stripe/PayPal), or neither (COD, plain one-time addons — they don't need either since `!has('subscriptions')` already admits them). Declaring `manual_subscription` without actually consulting `shouldChargeSubscriptionAsOneTime()` in `makePaymentFromPaymentInstance()` is a lie the gate can't detect — it would create a vendor subscription anyway.

### `manual_subscription` — adding store-managed support to a third-party gateway

A gateway earns `manual_subscription` by proving it can take a subscription's first payment as a **plain one-time charge**, with no vendor subscription object created. No new infrastructure is needed — every subscription-capable gateway already has a single-payment code path for non-subscription carts; `manual_subscription` just means that path also gets called for store-managed subscriptions.

Two changes, both in the gateway class:

1. Add `'manual_subscription'` to `$supportedFeatures`.
2. In `makePaymentFromPaymentInstance()`, consult `shouldChargeSubscriptionAsOneTime()` **before** any vendor-subscription / conversion logic, and route to the existing single-payment method when it returns `true`:

```php
// AuthorizeDotNet.php — makePaymentFromPaymentInstance()
if ($this->shouldChargeSubscriptionAsOneTime($paymentInstance)) {
    return (new AuthorizeDotNetProcessor($this->authorizeSettings))->handleSinglePayment($paymentInstance);
}
```

That's the whole pattern — mirrored identically in Mollie and Paddle, each calling into their own existing `handleSinglePayment()`. Don't claim `system_subscription` alongside it unless the gateway also overrides `chargeRenewal()` and `reconcileRenewalCharge()` (§5) — `manual_subscription` alone only unlocks the non-zero-payable case; a gateway with no auto-charge implementation stays correctly hidden on \$0-due carts (`SubscriptionGatewayGate::storeBilledOnly()`'s zero-payable branch still requires `system_subscription` + `supportsSetupWithoutCharge()`).

### Which gateways appear at checkout

One class, `SubscriptionGatewayGate` (`app/Modules/Subscriptions/Services/SubscriptionGatewayGate.php`), renders the gateway list for all three cart shapes — new subscription, renewal (Pay Now), and reactivation. It is the *only* filter on that list; `RenewalModule` no longer registers one of its own.

**Both store modes gate, in opposite directions.** Under `store_managed` the engine owns the schedule, so no gateway may run one of its own — a gateway is admitted only when it *cannot* create a vendor subscription, or when FluentCart charges it itself. Under `gateway_managed` a subscription product needs a gateway that *can* own a schedule, so gateways without `subscriptions` are hidden — unless the Manual Fallback setting (`subscription_manual_fallback`, default **off**) is on, which restores the legacy "non-subscription gateway falls back to manual billing" behaviour.

Full walkthrough, decision tables, and the `manual → automatic` conversion path (when a renewal paid via a subscription-capable gateway actually flips `collection_method`): **[Payment Method Rendering & Collection-Method Conversion Guide](./payment-rendering-and-conversion-guide.md)**.

Short version: a new-subscription cart is gated by store mode + payable-now + auto-charge; a renewal/reactivation cart is gated by the existing subscription's `collection_method` **and how it was born** (the `management_mode` stamp) — not directly by the store's *current* setting for an already-stamped subscription. Timing enters the decision for exactly one case: an unstamped `manual` subscription on a gateway-managed store paying **before** its invoice `due_date` is offered one-time gateways only, so the conversion cannot burn its remaining advance days (see §4).

**All three are enforced server-side.** `PaymentHelper.php:116` re-runs the same filter against the single POSTed gateway at placement time and 423s on a mismatch, so hiding in the UI is not the security boundary.

---

## 3. Gateway-managed (`automatic`)

FluentCart hands the schedule to the gateway and becomes a mirror.

### Creation

```
Checkout → CheckoutProcessor creates Subscription (status=pending)
         → CheckoutApi:456 flips it to `intended`
         → $gateway->makePaymentFromPaymentInstance()
              ├── Stripe:  create customer → create price → create SUBSCRIPTION
              │            (payment_behavior: default_incomplete)
              │            writes vendor_subscription_id, vendor_customer_id
              │            → client confirms → Confirmations → status=active
              │
              ├── PayPal:  create product + billing PLAN → return plan_id
              │            writes vendor_plan_id only
              │            → PayPal JS SDK creates the subscription CLIENT-SIDE
              │            → AJAX confirm → writes vendor_subscription_id
              │
              └── Paddle:  create product + price + customer
                           writes vendor_plan_id, vendor_customer_id
                           → Paddle.js creates the subscription
                           → vendor_subscription_id arrives via WEBHOOK only
```

Note how differently the three behave. Stripe creates the subscription server-side; PayPal and Paddle create it in the browser, so their `vendor_subscription_id` lands later, asynchronously. Any code that assumes the id exists right after checkout is wrong for two of the three gateways.

### Renewal — the gateway tells you

All webhooks enter at `?fluent-cart=fct_payment_listener_ipn&method={slug}` → `GlobalPaymentHandler.php:41` → `$gateway->handleIPN()`.

| Gateway | Renewal event | Handler |
|---|---|---|
| Stripe | `invoice.paid` with `billing_reason = subscription_cycle` | `Webhook::processSubscriptionRenewal()` (`Webhook.php:190`) |
| PayPal | `PAYMENT.SALE.COMPLETED` **with** `billing_agreement_id` | `IPN::processRecurringPaymentReceived()` (`IPN.php:422`) |
| Paddle | `subscription.payment_received` | Re-syncs from remote, which then records the payment (`PaddleSubscriptions.php:163`) |

All three converge on **`SubscriptionService::recordRenewalPayment()`** (`SubscriptionService.php:30`):

1. Takes a MySQL lock on `fc_webhook_{vendor_charge_id}` and checks for an existing transaction — **idempotency**, because gateways retry webhooks.
2. **If a pending renewal already exists for the parent order, it settles that renewal** instead of creating a new order (`:63`). This is the seam where a converted subscription's renewal gets closed out by a gateway webhook.
3. Otherwise creates a child renewal `Order` (`type = renewal`, `parent_id` = the parent order) + `OrderItem` + a succeeded `OrderTransaction`.
4. Calls `syncSubscriptionStates()` with the gateway's own data.
5. Dispatches `SubscriptionRenewed`.

**`next_billing_date` is copied from the gateway** (`current_period_end`, `billing_info.next_billing_time`, `next_billed_at`) — never computed locally. `guessNextBillingDate()` is only a fallback for when the gateway supplies nothing.

### Status sync

Gateway-side changes (canceled, past_due, paused) reach the local row two ways:

- **Webhooks:** `customer.subscription.updated` / `.deleted` (Stripe), `BILLING.SUBSCRIPTION.*` (PayPal), `subscription.updated|past_due|paused|resumed` (Paddle).
- **`Subscription::reSyncFromRemote()`** (`Subscription.php:850`) — pull, not push. Called by the webhook handlers, and by the admin **Fetch** button (`SubscriptionController::fetchSubscription()`), which is gated on `canFetch` = not renewal-engine + has a vendor id.

Status mapping is per-gateway. Stripe's (`StripeHelper::transformSubscriptionStatus()`, `:57`) is worth reading closely, because it is not one-to-one:

| Stripe | FluentCart | Note |
|---|---|---|
| `active` | `active` | |
| `trialing` | `trialing` | |
| `incomplete`, `incomplete_expired` | `intended` | |
| **`past_due`** | **`expiring`** | not `past_due`! That local status is store-managed-only |
| `unpaid` | `expired` | |
| `canceled` | `canceled` | → `expired` if `cancellation_details.reason = payment_failed` |
| `paused` | `paused` | |

### What gateway-managed does **not** do locally

This is the cleanest way to understand the split:

1. **The renewal cron never touches it.** Every query in `RenewalService` is `whereIn('collection_method', ['manual','system'])` — `processDueSubscriptions` (`:338`), `processOverdueRenewals` (`:567`), `handleRenewalPaid` (`:484`). No renewal order is pre-created; it appears reactively when the webhook lands.
2. **No local dunning or retries.** Retry ladders are the gateway's. FluentCart mirrors the resulting status.
3. **The recurring amount is not editable** — `canUpdateDetails()` is renewal-engine-only, and `recurring_total` gets overwritten from the gateway's plan amount on every sync.
4. **The one local cron that does touch it** is a safety net: `Subscription::checkAndExpireSubscriptions()` (queried `whereNotIn('collection_method', ['manual','system'])`, `Subscription.php:1297`) expires a subscription whose `next_billing_date` is past the grace period — i.e. the webhook never arrived or the gateway silently stopped billing. It charges nothing; it only marks the row expired.

---

## 4. Store-managed: the renewal engine (`manual` + `system`)

FluentCart owns the schedule. One hourly cron drives everything.

### The cron

`fluent_cart/scheduler/hourly_tasks` (Action Scheduler, 3600s) → `RenewalScheduler::handle()` (`RenewalScheduler.php:18`), which does exactly two things:

```
processDueSubscriptions(20)   → generate renewals that are coming due
processOverdueRenewals(20)    → escalate renewals that were not paid
```

Batch size 20 each, per hour.

### Generating the renewal

`RenewalService::processDueSubscriptions()` (`:338`) selects renewal-engine subscriptions whose `next_billing_date` falls inside an **advance window** — the renewal is created *before* it is due:

| Interval | Advance days | Grace days |
|---|---|---|
| daily | 0 | 1 |
| weekly | 3 | 3 |
| monthly | 7 | 7 |
| quarterly / half-yearly / yearly | 15 | 15 |

(Advance: `getAdvanceCreationDaysMap()`, `:868`. Grace: `SubscriptionHelper::getSubscriptionsGracePeriodDays()`, `:188`. Both filterable.)

`createRenewalOrders()` (`:29`) takes a MySQL advisory lock (`GET_LOCK('fc_renewal_{sub_id}')`), re-checks that no open renewal exists, and creates a child `Order` inside a transaction:

- `type = renewal`, `parent_id` = parent order, `status = pending`
- **`payment_status` = `payment_scheduled` if the subscription `isSystem()`, else `pending`** (`:119`) — this single line is the fork between the two store-managed modes
- order meta **`due_date` = the subscription's `next_billing_date`** — the anchor for every downstream dunning calculation
- a pending `OrderTransaction`

Then:

- **`manual`** → fires `fluent_cart/renewal_created` → the customer gets a renewal email with a Pay Now link.
- **`system`** → fires `fluent_cart/subscriptions/system_renewal_scheduled` and calls `SystemChargeService::scheduleCharge()`. **No email.** The customer is not asked to pay something that is about to be charged.

### Reminders

A separate subsystem (`app/Services/Reminders/RenewalReminderService.php`), **off by default** (`reminders_enabled` / `renewal_reminders_enabled` both default `no`).

Anchored on `due_date`: one reminder at the due date, then overdue reminders at **1, 3, 7 days** past it (filterable). It deliberately skips system renewals that are still waiting on their scheduled charge (`isEligible()`, `:330`).

### Dunning — past_due, then expired

`processOverdueRenewals()` (`:567`) walks unpaid renewals (`pending` or `payment_scheduled`) and computes `renewalAge = now - due_date` in days:

```
renewalAge >= 0          and status ∈ [active, trialing]  →  past_due
renewalAge >= graceDays  and status == past_due           →  expired
```

**It takes two cron passes to expire** — active → past_due, then (grace elapsed) past_due → expired. Expiry calls `syncSubscriptionStates(['status' => expired, 'next_billing_date' => null])`.

The scanner stands down for a system subscription whose charge engine still owns the renewal — either an async charge is settling, or an attempt is still queued (`hasQueuedCharge()`). A queued retry also **suppresses expiry**, so a subscription can never die out from under an armed charge.

### Paying — the Pay Now path

```
Pay Now link  → /?fluent-cart=custom_checkout&order_hash={uuid}
              → CustomCheckout builds a cart bound to the renewal order
              → customer pays with ANY enabled gateway
              → StatusHelper::syncOrderStatuses()
```

`StatusHelper::syncOrderStatuses()` (`:129`) is the order-side chokepoint. It derives payment status from transaction rows, and **atomically claims** the `→ paid` transition with a conditional UPDATE (`:176`). If another process (webhook vs. browser confirmation) already claimed it, this one returns early. That claim is what makes the next line fire exactly once:

```php
// StatusHelper.php:204-209 — the ONLY fire site
if ($this->order->type === Status::ORDER_TYPE_RENEWAL
    && $oldPaymentStatus !== $this->order->payment_status
    && $this->order->payment_status === Status::PAYMENT_PAID) {
    do_action('fluent_cart/renewal_paid', ['order' => $this->order]);
}
```

Edge-triggered: `renewal && (pending|payment_scheduled|failed) → paid`. Two listeners:

- `RenewalService::handleRenewalPaid()` (priority 10)
- `SystemChargeService::cancelPendingCharge()` (priority 20) — paying early cancels the queued charge

**`handleRenewalPaid()`** (`:484`) is where a store-managed renewal completes:

- Idempotent via a `renewal_processed` order meta flag.
- **Cadence-preserving `next_billing_date`:** paid on or before the due date → `due_date + interval` (the schedule does not drift). Paid late → `now + interval`.
- Accepts an **`expired`** subscription and brings it back — a late payment revives.
- Calls `syncSubscriptionStates()`, then dispatches `SubscriptionRenewed` — unless the sync just completed the subscription (EOT), in which case it returns first.

### Gateway lock-out — born vs. current mode, plus one due-date rule

`SubscriptionGatewayGate::gatewaysForExistingSubscription()` restricts a renewal/reactivation checkout based on the subscription's `collection_method` and **how it was born** (the `management_mode` stamp) — not on the store's *current* setting for an already-stamped subscription:

- **unresolvable subscription** (`null`) — full list, ungated. The charge fails safely on its own (`StripeGateway/Processor.php:33` returns `WP_Error('no_subscription')` before any API call), and gating here broke plain one-time checkouts.
- `automatic`, store `gateway_managed` — **subscription-capable gateways only**. It already has a working vendor schedule; a one-time gateway would strand it. This branch ignores the Manual Fallback setting by design.
- `manual`, unstamped, store `gateway_managed` — the only branch where conversion is possible, so the only branch where the due date matters:
  - invoice `due_date` still in the **future** → **one-time gateways only** (strict `!has('subscriptions')`). Converting now would forfeit the remaining days.
  - `due_date` reached or passed → full list when the Manual Fallback setting is on, subscription-capable only when it is off.
- everything else — `manual` stamped `store_managed` at creation, `manual` unstamped but the store is store-managed *today*, `system` (always stamped, so it never reaches the rows above) — one-time-only: `system_subscription` gateways plus gateways with no `subscriptions` capability at all.

The eligible list is then reordered so the subscription's `current_payment_method` sits first, when it survived the filter.

**Why the advance guard needs strict `!has('subscriptions')`** and not the shared store-billed predicate: that predicate admits Stripe/PayPal on the assumption `shouldChargeSubscriptionAsOneTime()` routes them to a single payment, but that method returns `false` for an unstamped `manual` subscription on a gateway-managed store — Stripe would still take the subscription route and convert. Consequence to know about: a store with no one-time gateway active renders **zero** payment methods on such an advance invoice. Deliberate — the customer pays on or after the due date instead of silently losing days.

A gateway that owns a subscription module creates its vendor subscription inside its own payment flow, so paying a store-billed renewal through one would start that vendor subscription in parallel with the renewals the engine already generates. Only Stripe and PayPal consult `shouldChargeSubscriptionAsOneTime()` and correctly stay one-time (`system`, or a stamped `manual` subscription); a third-party addon does not, which is how an unstamped `manual` subscription ends up holding a live `vendor_subscription_id` once it converts.

**The legacy manual→automatic conversion path is intentionally still reachable — only for a `manual` subscription that was never stamped, only while the store is currently `gateway_managed`, and only from the invoice's due date onward.** Paying such a subscription's renewal with Stripe or PayPal hands billing to the gateway (`convertManualSubscription()`) and the vendor schedule starts at **now** — `StripeGateway/Processor.php:105-121` sets `trial_end` only when the *plan* carries trial days, so there is no due-date anchor. That is precisely what makes an early payment lossy, and why the gate closes the window before the due date. Contrast the store-billed path: `RenewalService::handleRenewalPaid()` anchors to `due_date` when paid on or before it, so cadence survives. A **stamped** store-managed subscription never converts — `shouldChargeSubscriptionAsOneTime()` returns `true` unconditionally once the stamp is set, so it stays one-time even when Stripe/PayPal are shown. `system` never converts at all, since no equivalent conversion path exists for it.

---

## 5. Store-managed + auto-charge (`system`)

Everything in §4 still applies. `system` adds a saved token and an automatic charge per renewal. Same renewal engine, same dunning, same admin actions — it just tries to pay the renewal for the customer first.

### Token storage — no new table

```
customer id (cus_…)  →  fct_subscriptions.vendor_customer_id      (existing column)
token       (pm_…)   →  active_payment_method SubscriptionMeta    (existing key)
```

**Two shapes in the wild.** `active_payment_method` is written top-level (`vendor_method_id`) by the checkout/confirmation paths, but nested (`details.payment_method_id`) by the card-update/switch-payment-method flow (`PaymentHelper::parsePaymentMethodDetails()`). Every reader must check both — `Stripe.php::chargeRenewal()` (`:193`) and `Confirmations::maybePersistSystemVaultToken()` both do `Arr::get($meta, 'vendor_method_id') ?: Arr::get($meta, 'details.payment_method_id')`. A single-shape read risks re-persisting a stale token or wrongly demoting a subscription whose current token came from a card update.

At checkout the first payment is a **one-time charge with `setup_future_usage = off_session`** — not a Stripe subscription. The card is saved with explicit consent copy. **The token is read at charge time, never snapshotted** into the scheduled action, so a card updated mid-dunning is picked up by the next retry automatically.

**Webhook fallback for vaulting.** The zero-payable trial SetupIntent confirm normally completes via AJAX (`Confirmations::confirmSetupIntent()`). If that call is lost (network drop, closed tab), the `setup_intent.succeeded` webhook (`Webhook.php`) recovers it — same write path (`maybePersistSystemVaultToken()`), same demote-to-manual fallback if Stripe returns no token. Self-idempotent: a duplicate/late webhook after the AJAX call already succeeded fails its `vendor_charge_id` lookup and no-ops.

### The charge lifecycle

```
Renewal created (payment_scheduled, no email)
   └─ scheduleCharge()  →  Action Scheduler action at the DUE DATE
                            hook: fluent_cart/subscriptions/system_charge_due
                            args: [order_id, attempt]
                                      │
                            executeCharge($orderId, $attempt)
                                      │
            ┌─────────────────────────┼─────────────────────────┐
            │                         │                         │
         true                   'processing'                WP_Error
      charged & settled       accepted, still settling      declined
            │                         │                         │
   confirmPaymentSuccess      renewal stays scheduled    renewal → pending
   → syncOrderStatuses        reconcile daily (max 7)    charge-failed email
   → renewal_paid             then fail back to pending  schedule next retry
   → handleRenewalPaid                                   → normal dunning resumes
```

The gateway contract is two methods on `AbstractPaymentGateway`, both defaulting to `WP_Error('not_supported')` so a capability/implementation mismatch degrades instead of fataling:

| Method | Returns |
|---|---|
| `chargeRenewal(PaymentInstance, $args)` | `true` \| `'processing'` \| `WP_Error` |
| `reconcileRenewalCharge(PaymentInstance)` | same three |

Stripe's implementation is a PaymentIntent with `customer` + `payment_method` + `off_session: true, confirm: true`, keyed `Idempotency-Key: fct_system_charge_{order_id}_{attempt}`.

### Retries are anchored to the grace period, not to fixed days

This is the part most likely to surprise you.

```
offsets = [0.25, 0.6, 0.9] × graceDays      → 3 retries + the due-date attempt = 4 total
```

| Interval | Grace | Attempt 1 | Retries |
|---|---|---|---|
| daily | 1 day | due date | +6h, +14.4h, +21.6h |
| weekly | 3 days | due date | +0.75d, +1.8d, +2.7d |
| monthly | 7 days | due date | +1.75d, +4.2d, +6.3d |
| quarterly / yearly | 15 days | due date | +3.75d, +9d, +13.5d |

The first attempt always fires **on the due date itself** — no grace maths touches it. Only the retries scale.

Why not fixed days? Because the grace period is per-interval, so a fixed schedule delivers a *different number of retries per interval*. The original `[3, 7]` default gave a daily plan (grace 1) and a weekly plan (grace 3) **zero** usable retries — both fired after the subscription had already expired — and put a monthly plan's last retry exactly on the expiry boundary. Anchoring to grace guarantees all three land inside the dunning window at every interval.

Two invariants hold the schedule and the scanner together:

- The overdue scanner **will not expire a subscription while an attempt is queued**, so even a filter that pushes an offset past the grace period cannot kill a subscription mid-retry.
- Offsets are sorted, and **truncated to `MAX_ATTEMPT_SLOTS - 1`**. Attempt numbers key both the scheduler lookups and the gateway idempotency key, so an attempt scheduled outside the swept slot range would be invisible to `hasQueuedCharge()` and `unscheduleCharges()` — left armed to charge a renewal that had already been paid or voided.

The retry offsets are filterable (`fluent_cart/subscriptions/system_charge_retry_offsets`), and the charge-failed email defaults to **first failure only** so retries don't spam the customer.

### Admin-triggered charges — off the scheduler

Two admin actions charge on demand, both through `SystemChargeService::chargeNow()` (`SystemChargeService.php:328`) — one immediate off-session attempt that first **unschedules the queued due-date attempt**, so the manual and automatic charge can never both run:

- **Charge Now** charges an *existing* open renewal. Gated `canChargeNow` (`Subscription.php:397`): `system`, open renewal exists, chargeable status, not currently settling (`processing`). After exhaustion the click clears `exhausted`, runs one attempt, and re-records exhaustion on a fresh failure — no ladder restart, nothing re-queued.
- **Charge Next Renewal Now** is the create-renewal action (`SubscriptionController::createRenewalNow()`, `subscriptions-api.php:42`) on a `system` sub: `RenewalService::createRenewalOrders()` **then** `chargeNow()` on the fresh renewal, in one call. Manual subs take the create-only branch (pay-now email, no charge). Gated `canCreateRenewal` (`usesRenewalEngine()` + active/trialing + `next_billing_date` + **no** open renewal), so it and Charge Now are mutually exclusive by open-renewal state.

A decline returns `status = 'failed'` (HTTP 200) and drops the renewal onto the normal retry/dunning ladder; a state violation returns `WP_Error`.

### Losing the capability — demotion to `manual`

`collection_method` is resolved once, at checkout. But `current_payment_method` can move afterwards — most commonly when a customer pays a **failed** renewal with a **different gateway** via Pay Now. That is a one-off renewal payment; no vendor subscription is created. The subscription is now `system` on a gateway that cannot token-charge.

`SystemChargeService::reconcileGatewayCapability()` runs from `syncSubscriptionStates()` whenever `current_payment_method` comes back dirty. If the new gateway lacks `system_subscription`, `demoteToManual()` hands the subscription back to plain manual invoicing: flip `collection_method`, drop `system_charge_state`, unschedule queued attempts, release any waiting renewal to `pending` **with the pay-now email that was previously withheld**, log it, and fire `system_charge_disabled`.

A second trigger fires **at initial checkout**, not just on a later capability loss: if the first capture returns no vaultable token at all (Stripe: no `payment_method` on the PaymentIntent/SetupIntent response; PayPal: capture isn't vault-enabled), `Confirmations::maybePersistSystemVaultToken()` (Stripe) demotes immediately rather than leaving a `system` subscription with nothing to charge.

Without this, `system` outlives the gateway it was resolved for, and every future cycle dies on the fire-time capability check — one charge-failed email per cycle, forever, against a card that is never charged.

**In store-managed mode, `manual` is the floor.** `resolveCollectionMethodFor()` has no `automatic` branch. A store-managed subscription that loses auto-charge falls back to manual invoicing; it never falls back to gateway billing.

---

## 6. The shared spine

Both models write through the same two functions. This is why the lifecycle events fire consistently no matter how a subscription is billed.

### `SubscriptionService::syncSubscriptionStates()` — the subscription-side chokepoint

`app/Modules/Subscriptions/Services/SubscriptionService.php:314`. Every meaningful subscription write funnels through it.

1. **Recomputes `bill_count` from the database** — `calculateBillCount()` counts succeeded charge transactions with `total > 0`, plus `early_payment_history`, plus a `billed_cycles_offset` meta, minus `billed_cycles_deduction`. **A caller-supplied `bill_count` is always overwritten.** The column is derived, never incremented.
2. **Owns the EOT rule:** `isEot = bill_times > 0 && bill_count >= bill_times` → forces `status = completed`, `next_billing_date = NULL`. (`bill_times = 0` means unlimited and never completes.)
3. Normalizes companion fields (`canceled_at`, `validity_expired_at`).
4. Captures the **dirty diff** before saving — that diff is what the update hook publishes, and what triggers `reconcileGatewayCapability()` when `current_payment_method` changes.
5. Compares old status to new and dispatches lifecycle events **exactly once**.

Two paths deliberately bypass it — admin **edit** and admin **reactivate** — precisely because step 1 would override an explicit admin choice. Both re-implement the event fan-out by hand.

### Events

| Event | Fires when | Gateway-managed | Store-managed |
|---|---|---|---|
| `SubscriptionActivated` | First payment lands | ✅ | ✅ |
| `SubscriptionRenewed` | A renewal is paid | ✅ via `recordRenewalPayment()` | ✅ via `handleRenewalPaid()` |
| `SubscriptionCanceled` | Cancel | ✅ | ✅ |
| `SubscriptionEOT` | `bill_count >= bill_times` | ✅ | ✅ |
| `SubscriptionValidityExpired` | → expired | ✅ (+ expiry cron) | ✅ (via the overdue scanner) |
| `SubscriptionReactivated` | canceled/expired → active | ✅ | ✅ |
| `SubscriptionPaused` / `Resumed` | pause/resume | ✅ (gateway must support it) | ✅ (local, immediate) |
| `SubscriptionUpdated` | Admin edits the terms | ❌ **never** | ✅ only |
| `SubscriptionPeriodSkipped` | Admin skips a period | ❌ **never** | ✅ only |
| `fluent_cart/subscription_past_due` | Renewal overdue | ❌ **never** | ✅ only |
| `system_charge_failed` | Auto-charge declined | ❌ | ✅ `system` only |

`SubscriptionEOT` has a `beforeDispatch()` that cancels the vendor subscription with `fire_hooks => false` — so ending a term tears down the gateway side **without** also emitting `SubscriptionCanceled`.

---

## 7. What each model allows

| Action | `automatic` | `manual` | `system` | Guard |
|---|---|---|---|---|
| Cancel | ✅ (calls gateway) | ✅ (local) | ✅ (local) | — |
| Fetch / resync from gateway | ✅ | ❌ | ❌ | `canFetch` |
| Pause / Resume | ⚠️ gateway must support it | ✅ | ✅ | `canPause` / `canResume` |
| **Edit terms** (amount, interval, bill_times, next date) | ❌ | ✅ | ✅ | `canUpdateDetails()` = `usesRenewalEngine()` |
| **Reactivate** | ❌ | ✅ | ✅ | `usesRenewalEngine()` + `canReactivate()` |
| **Create renewal now** | ❌ | ✅ (create + email) | ✅ **create + charge** ("Charge Next Renewal Now") | `canCreateRenewal` (`usesRenewalEngine()`, no open renewal) |
| **Skip next period** | ❌ | ✅ | ✅ | `usesRenewalEngine()` |
| **Charge an open renewal now** | ❌ | ❌ | ✅ (one off-session attempt) | `canChargeNow` |
| Update card on file | ✅ | ✅ | ✅ | `canUpdatePaymentMethod()` |
| **Switch gateway** | ✅ | ❌ | ❌ | `canSwitchPaymentMethod()` |
| Pay Now on an open renewal | n/a | ✅ | ✅ (cancels the queued charge) | — |

Two asymmetries deserve explanation.

**Pause on `automatic` is effectively dead.** The code requires the gateway to declare `pause_subscription` and implement `pause()`. **No shipped gateway does either.** An automatic subscription can only become `paused` by being paused at the gateway and having the status arrive by webhook.

**Switching gateways is blocked for store-billed subscriptions** — and this is not a limitation, it's a correctness guard. "Switch payment method" does not change a card; both `StripeGateway/SwitchCustomerMethod` and `PayPalGateway/SubscriptionManager` **create a live vendor subscription** at the target gateway. On a subscription owned by the renewal engine, that gateway would start billing on its own schedule while FluentCart kept issuing renewals for the same periods — a double bill. Enforced server-side on both switch endpoints.

Moving a store-billed subscription onto a gateway's billing engine is a *migration*, not a fallback: it would need the outstanding renewal settled, remaining `bill_times` mapped onto a vendor plan, and `next_billing_date` reconciled with the gateway's schedule. It is deliberately not implemented. Customers change the **card on file** instead.

---

## 8. Hook inventory

### Shared

| Hook | Fired at |
|---|---|
| `fluent_cart/scheduler/hourly_tasks` | Action Scheduler, hourly |
| `fluent_cart/renewal_paid` | `StatusHelper.php:208` — **the only fire site** |
| `fluent_cart/payments/subscription_status_changed` | `SubscriptionService.php:380` |
| `fluent_cart/payments/subscription_{status}` | `SubscriptionService.php:398` (dynamic) |
| `fluent_cart/subscription/data_updated` | `SubscriptionService.php:367` (dirty diff, no status change) |
| `fluent_cart/subscription_collection_method_{gateway}` | filter — `CheckoutProcessor.php:953` |

### Renewal engine

| Hook | Purpose |
|---|---|
| `fluent_cart/renewal_created` | Renewal generated (drives the pay-now email) |
| `fluent_cart/renewal/payment_scheduled` | Gateway deferred a charge → renewal flips to `payment_scheduled` |
| `fluent_cart/subscription_past_due` | Overdue escalation (drives the past-due email) |
| `fluent_cart/renewal_voided` | Admin voided a renewal |
| `fluent_cart/renewal/advance_creation_days` | filter — the advance window map |
| `fluent_cart/subscription/grace_period_days` | filter — the grace map |

### System charge

| Hook | Params | Purpose |
|---|---|---|
| `fluent_cart/subscriptions/system_renewal_scheduled` | `(['subscription','order','parent_order','customer','transaction'])` | System renewal created; charge queued, no pay-now email |
| `fluent_cart/subscriptions/system_charge_due` | `($orderId, $attempt)` | The scheduled charge (Action Scheduler) |
| `fluent_cart/subscriptions/system_charge_reconcile` | `($orderId)` | Daily re-check of an async charge |
| `fluent_cart/subscriptions/system_charge_succeeded` | `(['order','subscription','attempt'])` | |
| `fluent_cart/subscriptions/system_charge_failed` | `(['order','subscription','attempt','error','next_retry_at'])` | |
| `fluent_cart/subscriptions/system_charge_failed_notification` | `([...])` | Drives the charge-failed emails |
| `fluent_cart/subscriptions/system_charge_failure_notify` | filter, default `$attempt === 1` | Whether to email on this failure |
| `fluent_cart/subscriptions/system_charge_disabled` | `(['subscription','reason'])` | Demoted to `manual` |
| `fluent_cart/subscriptions/system_charge_retry_offsets` | filter — `($offsets, ['subscription','grace_days'])` | Retry schedule, in days after the due date |
| `fluent_cart/subscriptions/system_collection_enabled` | filter — `($enabled)` | Store-wide override of the auto-charge setting |
| `fluent_cart/subscriptions/system_billing_enabled` | filter, default `true` | Env kill switch — return `false` (e.g. on a staging clone) to stop all system billing. `executeCharge` / `chargeNow` / `scheduleCharge` return early. `reconcileProcessingCharge` also skips the live-gateway poll (which could settle a cloned renewal and email the real customer) but **re-arms its daily check** so `processing` state is never stranded — it resolves once billing resumes. |

**Stripe webhook events consumed** (not `do_action`/`apply_filters` — Stripe dashboard events, merchant-configured): `Webhook.php::getEvents()` is the source of truth. Includes `setup_intent.succeeded` — recovers zero-payable-trial vaulting if the AJAX confirm is lost. Any event added to `IPN.php::$acceptedEvents` / `Webhook.php`'s `$metaDataEvents` must also land in `getEvents()` and `webhookInstruction()`, or the merchant never enables it in their dashboard and the handler is unreachable (see Known gaps).

---

## 9. Known gaps

Recorded so nobody rediscovers them the hard way.

- **An ambiguous transport failure can double-charge a `system` renewal.** The Stripe idempotency key is `fct_system_charge_{order_id}_{attempt}` — it includes the attempt number, so a charge that *succeeded* but whose response was lost gets re-charged under a fresh key on the next retry. A per-renewal key would fix it, at the cost of per-attempt replay protection.
- **Stripe's `invoice.payment_failed` is not handled.** It is advertised in the webhook setup instructions but is absent from the accepted-events list, so it returns 200 and does nothing. Payment failure on a gateway-managed subscription is learned indirectly, via `customer.subscription.updated` → `past_due` → local `expiring`.
- **`pause_subscription` is declared by no gateway and implemented by none** — pausing an `automatic` subscription from FluentCart always fails.
- **The final installment of a store-billed subscription emits `SubscriptionEOT` but no `SubscriptionRenewed`** (`handleRenewalPaid` returns early once the sync marks it `completed`).
- ~~Zero-payable trial vaulting had no recovery if the AJAX SetupIntent confirm was lost~~ — **closed**: `setup_intent.succeeded` webhook now recovers it (`Webhook.php`, PR #2280). Kept here as a pointer for the hook-inventory footnote above.
- **A lost Action Scheduler job** leaves a system renewal sitting in `payment_scheduled` with its reminders suppressed. The overdue scanner still escalates it once the due date passes, so it is not stranded — just quiet until then.

---

## 10. Quick reference

**Am I looking at a store-managed subscription?** `$subscription->usesRenewalEngine()` — not `isManual()`, which means strictly `manual` and excludes `system`.

**Where does a renewal come from?**
- `automatic` → a webhook, reactively → `recordRenewalPayment()`
- `manual` / `system` → the hourly cron, proactively → `processDueSubscriptions()`

**Who advances `next_billing_date`?**
- `automatic` → the gateway (copied from its payload)
- `manual` / `system` → `handleRenewalPaid()`, cadence-preserving

**Why isn't my subscription renewing?**
- `automatic` → check the webhook actually arrived; the expiry safety-net cron is what eventually marks it expired
- `manual` / `system` → check `next_billing_date`, the advance window, and whether an open renewal already exists (the engine will not create a second one)

**Why is a `system` subscription not auto-charging?** Check `collection_method` — it may have been **demoted to `manual`** because the gateway on file changed (look for a `system_charge_disabled` activity log entry). Also check `system_charge_state` meta for `exhausted`.
