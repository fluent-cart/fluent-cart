# Free Plugin Gateway Map

How money actually moves through the four payment gateways shipped in the **free** plugin: what starts a payment, what confirms it, who charges a renewal, and which gateway can do what.

Each section opens in plain English, then gives the exact class, method and line number underneath.

Scope: free plugin only, branch `development`. Paths are relative to `app/Modules/PaymentMethods/` unless stated otherwise. Companion docs: [`APP_GATEWAY_QUICK_REFERENCE.md`](./APP_GATEWAY_QUICK_REFERENCE.md) (how to *reach* a gateway; this doc is what each one *does*) and [`PRO-GATEWAY-MAP.md`](./PRO-GATEWAY-MAP.md) (Mollie, Authorize.Net, Paddle).

Updated by source review on 2026-09-10 against core `e96fb86b7` plus the local `Stripe::chargeRenewal()` working-tree change, and Pro `f803c78c`. Source symbols are authoritative; line references retained from earlier notes may drift. This documents local implementation, not successful live transactions. See [shared lifecycle and effects](./SUBSCRIPTION-LIFECYCLE.md).

For manual invoice payment, reactivation, and browser/IPN confirmation across gateways, see [RENEWAL-CONFIRMATION-PATHS.md](./RENEWAL-CONFIRMATION-PATHS.md).

**Contents**

1. [The idea in one minute](#1-the-idea-in-one-minute)
2. [The four gateways](#2-the-four-gateways)
3. [Stripe](#3-stripe)
4. [PayPal](#4-paypal)
5. [Cash on delivery](#5-cash-on-delivery-offline_payment)
6. [Airwallex](#6-airwallex)
7. [Who bills a renewal](#7-who-bills-a-renewal)
8. [The add-on placeholders](#8-the-add-on-placeholders)
9. [Lifecycle and source basis](#9-lifecycle-and-source-basis)

---

## 1. The idea in one minute

> **Plain English.** A *gateway* is the plugin's adapter for one way of taking money. Every gateway answers the same handful of questions: how do I start a payment, how do I know it worked, and — if this is a subscription — who charges the customer next month, the payment company or the store?

That last question splits the whole system in half. Two parties can bill a recurring customer, tracked in a single column on the subscription row, `collection_method`:

| Value | Who charges next month | What that means in practice |
|---|---|---|
| `automatic` | The payment company | A real subscription object lives at Stripe or PayPal. They bill on schedule and tell us afterwards by webhook. |
| `system` | The store, by itself | We saved a reusable token at checkout and charge it in the background with nobody present. |
| `manual` | The store, but the customer pays | We issue a renewal invoice and email a link. The customer clicks and pays it like a fresh purchase. |

`system` and `manual` are both "the store is in charge", so they are grouped by:

```php
// app/Models/Subscription.php:536-539
public function usesRenewalEngine(): bool
{
    return in_array($this->collection_method, ['manual', 'system'], true);
}
```

**Quirk worth knowing up front:** neither Stripe nor PayPal calls that method (zero grep hits in either gateway dir). Both consult a near-identical gateway-level helper instead — `AbstractPaymentGateway::shouldChargeSubscriptionAsOneTime()` (`Core/AbstractPaymentGateway.php:289-310`), which checks the same two values at line 295 and then adds a second test described in [section 7](#7-who-bills-a-renewal).

---

## 2. The four gateways

> **Plain English.** Core registers four gateway entries; enabled status depends on settings. Stripe and PayPal implement remote payments, COD handles offline collection, and core Airwallex is an upcoming placeholder. The separate Airwallex addon replaces that entry when active.

Registration happens in one place — `app/Hooks/Handlers/GlobalPaymentHandler.php:27-30`:

```php
$gateway->register('stripe',          new Stripe());
$gateway->register('paypal',          new PayPal());
$gateway->register('offline_payment', new Cod());
$gateway->register('airwallex',       new Airwallex());
```

| Gateway | Slug | State |
|---|---|---|
| Stripe | `stripe` | Fully built — cards, subscriptions, background charging, refunds, disputes |
| PayPal | `paypal` | Implemented — orders, subscriptions, Vault charging, refunds, disputes, and resync retries |
| Cash on delivery | `offline_payment` | Offline only — an admin marks the order paid by hand |
| Airwallex | `airwallex` | Not implemented — the payment method calls `die()` |

### Capability matrix

Capabilities are a plain array on each gateway class, read back through `$gateway->has('feature')` (`Core/AbstractPaymentGateway.php:52-55`).

| Capability | Stripe | PayPal | Cod | Airwallex |
|---|---|---|---|---|
| One-off payment | Yes | Yes | Yes | Declared, not built |
| Refund | Yes | Yes | Yes | Declared, not built |
| Webhooks | Yes | Yes | — | Declared, not built |
| `subscriptions` | Yes | Yes | **No** | **No** |
| `system_subscription` | Yes | Yes | No | No |
| `manual_subscription` | Yes | Yes | No | No |
| `zero_recurring` | Yes | — | — | — |
| `resume_subscription` | — | Yes | — | — |
| Card update / switch method | Yes | Yes | — | — |
| Dispute handling | Yes | Yes | — | — |
| Resync from remote | Yes | Yes, plus retries | No | No |

Sources: `Stripe.php:30-32`, `PayPal.php:26-28`, `Cod.php:19`, `Airwallex.php:13-17`. The two full lists are identical except that Stripe declares `zero_recurring` where PayPal declares `resume_subscription`.

`'subscriptions'` is **also** appended automatically by the constructor whenever a subscription module is passed in (`Core/AbstractPaymentGateway.php:37-39`) — Cod and Airwallex pass none, so they never get it.

---

## 3. Stripe

### 3.0 Renewal and reactivation

- **Billing modes:** Automatic, manual, and system renewal are implemented.
- **Confirmation:** Automatic: `invoice.paid` (`subscription_cycle`) → `Webhook::processSubscriptionRenewal()` → direct `recordRenewalPayment()`. Manual/system invoice: `Confirmations::confirmPaymentSuccessByCharge()` → `recordManualRenewal()` → core status sync; browser and payment-webhook routes converge here.
- **Reactivation:** Eligible store-billed reactivation uses the shared local/one-time path; automatic reactivation uses Pro checkout and Stripe subscription confirmation. SetupIntent success can schedule collection without paying the invoice.
- **Exception:** The current local system-charge key uses invoice UUID, wire amount, and saved-method token, not scheduler attempt. See §3.4 for retention/cached-result limits.

Full flow: [manual invoice payment](./RENEWAL-CONFIRMATION-PATHS.md#manual-renewal-invoice-to-payment), [reactivation](./RENEWAL-CONFIRMATION-PATHS.md#reactivation-a-separate-checkout-or-local-operation), and [renewal IPN/resync](./RENEWAL-CONFIRMATION-PATHS.md#automatic-renewal-via-ipn-or-resync).

### 3.1 Buying something once

> **Plain English.** Stripe collects raw card details through its frontend integration. The server verifies the resulting payment, and the five confirmation routes below converge on a shared confirmation method and order-status synchronization.

| Step | What happens | Where |
|---|---|---|
| Start | Cart has no subscription → single-payment path | `Stripe.php:74` → `:159`, method at `Processor.php:774` |
| Create | **PaymentIntent** (onsite), or a Checkout Session in `mode: payment` (hosted) | `Processor.php:869`; hosted `:905`, `:946`, session `:993` |
| Confirm | Five possible routes (below) | see table |
| Paid | Marks transaction succeeded, syncs order status | `Confirmations.php:1014` → `syncOrderStatuses` `:1235` |

The five confirmation routes:

| Route | Handler |
|---|---|
| AJAX confirm | `Confirmations::confirmStripePayment()` `:585` (hooked `:24-25`) |
| 3-D Secure redirect return | `Confirmations::handleOnsiteRedirectReturn()` `:105` → `confirmRedirectReturn()` `:145` (hooked `:43`) |
| Hosted checkout return | `Confirmations::handleHostedReturn()` `:54` → `confirmByCheckoutSession()` `:403` (hooked `:39`) |
| Webhook `charge.succeeded` | `IPN::handleChargeSucceeded()` `Webhook/IPN.php:134` (registered `:26`) |
| Webhook `checkout.session.completed` | `IPN::handleCheckoutSessionCompleted()` `Webhook/IPN.php:320` (registered `:32`) |

All five converge on `Confirmations::confirmPaymentSuccessByCharge()` (`Confirmations.php:1014`), which sets `Status::TRANSACTION_SUCCEEDED`, writes charge/card fields, then calls `(new StatusHelper($order))->syncOrderStatuses($transaction)` (`:1235`, also `:1036`, `:1042`, `:1146`). **That is the method that marks an order paid.**

#### Bank transfer (`customer_balance`) — use hosted mode

> **Plain English.** Stripe bank transfer (SEPA bank transfer in EUR, US bank transfer in USD) only shows when the payment is tied to a Stripe Customer. Hosted checkout always sends one; onsite Elements cannot. Merchants who want bank transfer should use hosted mode.

Bank transfer is not SEPA Direct Debit (`sepa_debit`). Direct Debit needs no Customer and already shows onsite.

| Mode | Bank transfer shows? | Why |
|---|---|---|
| Hosted | Yes: one-time orders and manual-collection subscription invoices | `handleHostedCheckout()` (`Processor.php:912`) sets `customer` (`:944`) and no `payment_method_types`, so Stripe offers every method enabled in the Dashboard, `customer_balance` included |
| Onsite | No | Elements runs in deferred mode (`Stripe.php:856`, no intent until Place Order). Stripe: deferred client-side intents cannot use `customer_balance`, because they cannot carry a Customer |

Verified in test mode (2026-10-12): a hosted session with our shape (customer, EUR, item + tax lines, metadata) returned `card, eps, ideal, sepa_debit, mb_way, customer_balance`; USD returned `customer_balance` too, with or without Adaptive Pricing.

Bank transfer still does **not** show when:

- the subscription is gateway-billed. Hosted mode routes it to `handleHostedSubscriptionCheckout()` (`Processor.php:62` → `:1505`), a `mode: subscription` session, which does not offer bank transfer.
- the subscription or renewal is system-collection. `setup_future_usage` is set (`Stripe.php:133` → `Processor.php:960`), and `customer_balance` cannot be saved for reuse.
- it is not enabled under Dashboard → Settings → Payment methods, or the currency does not match one Stripe supports for the account's country.
- a `fluent_cart/payments/stripe_checkout_session_args` filter adds `payment_method_types`.

Testing gotchas:

- Stripe fixes a session's method list at creation. Changing Dashboard settings does not update sessions already created.
- The session request carries an idempotency key from the order seed and body (`Processor.php:991`). Re-submitting the same order with the same cart within 24h can replay the old session. Change the cart or use a new order.

Settlement is asynchronous. The buyer returns with the session `unpaid`, so `confirmByCheckoutSession()` leaves the order pending. `checkout.session.completed` stores the PaymentIntent id as `vendor_charge_id` without checking `payment_status` (`Webhook/IPN.php:360`). When funds arrive, `charge.succeeded` resolves the order by that id and marks it paid.

Open gaps (untested):

- If `checkout.session.completed` is lost, `charge.succeeded` cannot find the order: `fct_ref_id` is on session metadata, not `payment_intent_data.metadata`.
- Underpayment (`partially_funded`) is not handled. The order stays pending and partial funds sit in the customer's Stripe balance.
- Refunds of a bank transfer go to the customer balance or need bank details. Not tested.

### 3.2 Subscriptions Stripe bills itself — YES

> **Plain English.** A real subscription object is created at Stripe, and Stripe bills it. Each month it sends an `invoice.paid` webhook — and here's the surprise: that event is *not* in the plugin's normal webhook routing table. It's handled inline, further upstream.

| | |
|---|---|
| **Created by** | `Processor::handleSubscription()` `:49` creates a genuine Stripe Subscription via `API::createStripeObject('subscriptions', …)` `:215`. Hosted mode: `handleHostedSubscriptionCheckout()` `:1021`, `mode: subscription` `:1138`, `:1178`. |
| **Renewal event** | `invoice.paid` with `billing_reason === 'subscription_cycle'`, caught inline in `Webhook::processAndInsertOrderByEvent()` in `Webhook/Webhook.php` → `processSubscriptionRenewal()`. |
| **Records the payment** | Yes — `SubscriptionService::recordRenewalPayment()` at **`Webhook/Webhook.php:388`**. |
| **Subscription state/failure events** | `Webhook/IPN.php::init()` registers `customer.subscription.updated` / `.deleted` → `handleSubscriptionUpdated()` → resync, and `invoice.payment_failed` → `handleInvoicePaymentFailed()`. The failure handler dispatches `SubscriptionRenewalFailed` with a per-invoice notification claim. |

### 3.3 Repairing missed webhooks (resync) — YES

> **Plain English.** Webhooks get lost. So the plugin can go and ask Stripe directly what really happened, and backfill anything missing.

`StripeSubscriptions::reSyncSubscriptionFromRemote()` (`StripeSubscriptions.php:61`) overrides the base stub at `Core/AbstractSubscriptionModule.php:99` (which returns a `not_implemented` `WP_Error`).

It pulls **two** things:

- the subscription object — status, `default_payment_method`, `latest_invoice` — `API::getStripeObject('subscriptions/{id}')` `:74`
- the paid-invoice list — `API::getStripeObject('invoices', ['subscription' => …, 'status' => 'paid'])` `:84`

Any invoice with no matching local record is created through `recordRenewalPayment()` `:178`; if nothing was missing it refreshes state via `SubscriptionService::syncSubscriptionStates()` `:200`.

Triggered from four places:

- admin "fetch" button — `PUT /{order}/subscriptions/{subscription}/fetch` (`app/Modules/Subscriptions/Http/subscriptions-api.php:22`) → `SubscriptionController::fetchSubscription()` `:206` → `Subscription::reSyncFromRemote()` (`app/Models/Subscription.php:1080-1084`)
- the two subscription webhooks — `Webhook/IPN.php::handleSubscriptionUpdated()`
- a confirmation path — `Confirmations.php:1032`
- the duplicate-subscription create-guard `Processor::guardExistingRemoteSubscription()` — `Processor.php:354`

### 3.4 Charging a saved card with nobody present (`system`) — YES

> **Plain English.** The store keeps a token from the first purchase and later charges it on its own. The customer isn't on the site, so Stripe is told to expect that.

`Stripe::chargeRenewal(PaymentInstance $pi, $args = [])` (`Stripe.php:201`):

- builds a PaymentIntent with `'off_session' => 'true'`, `'confirm' => 'true'` (`:242-243`)
- uses the `customer` + `payment_method` token from `subscription->getMeta('active_payment_method', [])` (`:216-217`)
- sends idempotency key `fct_system_charge_{order->uuid}_{chargeAmount}_{token}` (`Stripe::chargeRenewal()`, local working-tree update). `chargeAmount` is the integer amount sent to Stripe after zero-decimal conversion; `token` is the selected saved payment-method id. The scheduler's `attempt` argument is no longer part of this key.

The same invoice, wire amount, and token now reuse the key across scheduler retries. Changing the amount or token produces a different key. This replaces the earlier attempt-based scheme; increasing `attempt` alone no longer creates a new Stripe idempotency scope.

This is still bounded by [Stripe's idempotency contract](https://docs.stripe.com/api/idempotent_requests): matching requests reuse the recorded result while the key is retained, including recorded failures. The same key with changed request parameters is rejected; keys may be pruned after at least 24 hours. Consequently:

- Retrying after a lost response with unchanged amount/token can recover the original result while retained.
- A confirmed failed request can return its cached failure again; increasing the scheduler attempt is not a fresh Stripe request under the new scheme.
- Changing the saved token or amount while an earlier charge outcome is unknown, or replaying after key pruning, does not have an invoice-wide deduplication guarantee.
- Other request fields (for example customer, currency, or filtered metadata) are not included in the key; changing them with the same key can cause a parameter-mismatch error.

`SystemChargeService` still tracks attempt numbers for its retry schedule and failure state. It has not been changed by this documentation update. Reconcile an unresolved remote result before treating a different key as a safe new charge. See [renewal and confirmation paths](./RENEWAL-CONFIRMATION-PATHS.md).

Success flows into the same `confirmPaymentSuccessByCharge()` as any other payment (`:271`). A slow-settling `'processing'` result is returned as-is (`:279-286`) and picked up later by `reconcileRenewalCharge()` (`:309`), which re-fetches and confirms at `:337`.

The token is captured at checkout via `setup_future_usage = 'off_session'` (`:822`, `:840`); single-payment fallback for a system subscription at `:122`; verification SetupIntent `'usage' => 'off_session'` in `SubscriptionsManager::verifyPaymentMethod()` (`SubscriptionsManager.php:51`). If the first capture returns no reusable token the subscription is downgraded by `SystemChargeService::demoteToManual()` (`Confirmations.php:920`).

### 3.5 Paying a renewal invoice by hand (`manual`) — YES

> **Plain English.** No clever mechanism — the customer gets a link and pays it exactly like a brand-new purchase.

`shouldChargeSubscriptionAsOneTime()` is consulted at `Stripe.php:104`; when true the renewal goes to `handleSinglePayment()` (`:125`) as an ordinary PaymentIntent or Checkout Session, never a subscription object.

The link is generic, not Stripe-specific: `PaymentHelper::getCustomPaymentLink($order->uuid)` (`app/Services/Payments/PaymentHelper.php:75-81`, building `home_url('/?fluent-cart=custom_checkout&order_hash=…')`), which Stripe only passes along as `$paymentArgs['custom_payment_url']` at `:95`.

**No Stripe Payment Link API object is used anywhere in the gateway.**

The resulting confirmation calls `SubscriptionService::recordManualRenewal()` (`Confirmations.php:1210`) — *not* `recordRenewalPayment()` — because `order->type === Status::ORDER_TYPE_RENEWAL`.

### 3.6 Capability overrides

| Method | Stripe | Base default |
|---|---|---|
| `supportsSetupWithoutCharge()` | `Stripe.php:186` → true | `AbstractPaymentGateway.php:242` → false |
| `chargeRenewal()` | `:201` | `:260` → `WP_Error('not_supported')` |
| `reconcileRenewalCharge()` | `:309` | `:276` → `WP_Error('not_supported')` |
| `processRefund()` | `:400` | `:456` → `not_implemented` |
| `syncRemoteTransaction()` | `:361` | `:461` → `not_implemented` |

`StripeSubscriptions` overrides `verifyVendorSubscription()` `:26`, `reSyncSubscriptionFromRemote()` `:61`, `cancel()` `:273`, `cardUpdate()` `:310`, `switchPaymentMethod()` `:315`. It does **not** override `fetchSubscription`, `reactivateSubscription`, `pauseSubscription`, `resumeSubscription`, `cancelSubscription` — those keep the base "not available" behaviour and should not be called as supported operations; use the model/service lifecycle wrappers.

### 3.7 `collection_method` write sites

All hits are in `Stripe.php`; `Processor.php`, `Confirmations.php`, `StripeSubscriptions.php`, `SubscriptionsManager.php` and `Webhook/*.php` have zero.

| Line | Kind | Detail |
|---|---|---|
| `:107` | read | `=== 'system'` → setup-only / single-payment path |
| `:128` | read | `=== 'manual'` → attempt manual→automatic conversion |
| `:139` | **WRITE** | `'manual'` — rollback when conversion + `handleSubscription()` fails |
| `:166` | read | guard inside `convertManualSubscription()` |
| `:174` | **WRITE** | `'automatic'` — the only promotion, in `convertManualSubscription()` `:162` |

Stripe never writes `'system'`.

---

## 4. PayPal

### 4.0 Renewal and reactivation

- **Billing modes:** Automatic, manual, and system renewal are implemented; system charging uses PayPal Vault.
- **Confirmation:** Automatic: billing-agreement `PAYMENT.SALE.COMPLETED` → `processRecurringPaymentReceived()` → recording/resync. Manual/system invoice: Orders v2 capture confirmation → `Processor::confirmPaymentSuccessByCharge()` → core status sync.
- **Reactivation:** Pro checkout prepares/approves replacement subscription state where applicable. `Processor::activateSubscription()` records a succeeded renewal transaction through `recordManualRenewal()`; otherwise it emits `renewal/payment_scheduled`. Eligible store-billed subscriptions can reactivate locally.
- **Exception:** Browser approval, vendor activation, and settlement are separate. PayPal resync retries repair unresolved sales; they are not a request to charge the customer again.

Full flow: [manual invoice payment](./RENEWAL-CONFIRMATION-PATHS.md#manual-renewal-invoice-to-payment), [reactivation](./RENEWAL-CONFIRMATION-PATHS.md#reactivation-a-separate-checkout-or-local-operation), and [renewal IPN/resync](./RENEWAL-CONFIRMATION-PATHS.md#automatic-renewal-via-ipn-or-resync).

> **Plain English.** PayPal verifies browser-reported payment results server-side. Its recurring-payment webhook handler also has its own scheduled resync retries for retryable processing failures.

### 4.1 Buying something once

| Step | What happens | Where |
|---|---|---|
| Start | Routes to the single-payment path | `PayPal.php:102` → `:162`, method at `Processor.php:78` |
| Create | **Orders v2** order, `intent=CAPTURE`. Buyer only *approves* it in the JS-SDK popup — no money has moved | `Processor.php:247` |
| Capture | Server re-verifies (`API::verifyPayment()` `PayPal.php:297`, `:752`) and captures server-side | `PayPal::capturePayPalPayment()` → `API::captureOrder()` `:757` |
| Paid | Marks succeeded, syncs order status | `Processor.php:584` → `syncOrderStatuses` `:642` |

The browser-return handler is `PayPal::confirmPayPalSinglePayment()` (`PayPal.php:285-527`, AJAX wired in `boot()` `:69-70`). The comment at `PayPal.php:347-352` states explicitly that a browser-reported capture is never trusted.

Webhook route to the same ending: `PAYMENT.CAPTURE.COMPLETED` → `IPN::processChargeCaptured()` (`IPN.php:137`, registered `:41`). A `PAYMENT.SALE.COMPLETED` **without** a billing agreement lands there too, routed by `IPN::processPaypalWebhookEvents()` (`IPN.php:61-134`, specifically `:95-99` and `:109-112`).

Callers of `confirmPaymentSuccessByCharge()`: `PayPal.php:491` (browser) and `IPN.php:345` (webhook).

### 4.2 Subscriptions PayPal bills itself — YES

> ⚠️ **Surprising:** in the normal automatic checkout flow, the server prepares the **plan**. The actual PayPal subscription is created client-side by the JavaScript SDK when the buyer approves it — the server confirms after the fact.

- Plan creation: `Processor::handleSubscriptionPaymentFromPaymentInstance()` (`Processor.php:485-567`) calls `PayPalHelper::getPayPalPlan($data)` at `:529` (method `PayPalHelper.php:99-168`), which reuses or creates a catalog product (`getRemoteProductByData()` `:206-249`) then posts to `billing/plans` via `API::createResource()` `:156`.
- Confirmation of the buyer-created subscription: `PayPal::confirmPayPalSubscription()` (`PayPal.php:614`) → `Processor::activateSubscription()` (`PayPal.php:709`, method `Processor.php:647`).

**Renewal:** `PAYMENT.SALE.COMPLETED` carrying a `billing_agreement_id` is dispatched by `IPN::processPaypalWebhookEvents()` to `processRecurringPaymentReceived()`, which records the sale through `SubscriptionService::recordRenewalPayment()` (current call: `IPN.php:912`). Retryable processing errors can use resync and scheduled retries.

Events registered by `IPN::init()`:

| PayPal event | Handler |
|---|---|
| `PAYMENT.CAPTURE.COMPLETED` | `processChargeCaptured()` |
| `PAYMENT.SALE.COMPLETED` + billing agreement | `processRecurringPaymentReceived()` |
| `BILLING.SUBSCRIPTION.ACTIVATED` | `processSubscriptionActivated()` |
| `BILLING.SUBSCRIPTION.CANCELLED` | `handleWebhookRecurringProfileCancelled()` |
| `BILLING.SUBSCRIPTION.EXPIRED` | `handleWebhookRecurringProfileExpired()` |
| `BILLING.SUBSCRIPTION.SUSPENDED` | `handleWebhookRecurringProfileSuspended()` |
| `BILLING.SUBSCRIPTION.RE-ACTIVATED` | `handleWebhookRecurringProfileReactivated()` |
| `PAYMENT.SALE.REFUNDED` | `handleWebhookRecurringPaymentRefunded()` |
| `PAYMENT.CAPTURE.REFUNDED` | `handleSinglePaymentRefund()` |
| `CUSTOMER.DISPUTE.CREATED` / `.UPDATED` / `.RESOLVED` | `handleWebhookDisputeCreated()` / `Updated()` / `Resolved()` |

Exception: the first cycle of a reactivation uses `SubscriptionService::recordManualRenewal()` inside `Processor::activateSubscription()` for renewal orders whose transaction already succeeded. That method name does not imply manual collection; see the [shared event contract](./SUBSCRIPTION-LIFECYCLE.md#renewal-events-and-effects).

### 4.3 Resync and scheduled retries

> **Plain English.** When a renewal webhook hits a retryable error, PayPal can schedule a resync through Action Scheduler. Attempts use delays of one hour, six hours, then one day from the time each attempt is queued; they are not three appointments booked at once relative to the first failure.

`PayPalSubscriptions::reSyncSubscriptionFromRemote()` (`PayPalSubscriptions.php:310-509`) pulls the subscription resource (`API::verifySubscription` `:323`) **and** the full transaction list (`fetchSortedRemoteTransactions()` `:57-82`, hitting `billing/subscriptions/{id}/transactions`), then records each completed remote sale via `recordRenewalPayment()` `:463` or binds an existing row via `bindSaleToTransaction()` `:644`.

Triggers:

- the same admin `fetch` route and model wrapper as Stripe
- inline from `IPN::processRecurringPaymentReceived()`
- **PayPal-specific:** `IPN::scheduleResyncRetry()` queues `fluent_cart/paypal/subscription_resync_retry` when Action Scheduler is available. `handleResyncRetry()` retries unresolved sales and may queue the next attempt, using delays of 1h / 6h / 24h. Exhaustion logs the unresolved sales and clears their retry metadata.

### 4.4 Charging a saved method (`system`) — YES, via Vault v3

- `PayPal::chargeRenewal()` (`:264-267`) → `Processor::chargeVaultedRenewal()` (`Processor.php:925-970`): Orders v2 order with `payment_source.paypal.vault_id` (`:958`) against `subscription->getMeta('active_payment_method')` (`:936`), idempotency header `PayPal-Request-Id: fct_system_charge_{uuid}_{attempt}` (`:962`).
- `PayPal::reconcileRenewalCharge()` (`:275-278`) → `Processor::reconcileVaultedRenewal()` (`Processor.php:976-1029`).
- Vaulting: `vault_on_success` set when `collection_method === 'system'` (`PayPal.php:117-124`), consumed as `store_in_vault: ON_SUCCESS` (`Processor.php:228`). For a $0 trial, `Processor::handleSetupOnlyPayment()` (`:312-374`) creates a Vault v3 setup token instead of an order.
- Persistence: `maybePersistVaultToken()` (`:851-916`) / `confirmVaultSetup()` (`:413-483`); no token back → `SystemChargeService::demoteToManual()` (`:911`).

### 4.5 Manual renewal — YES

Two behaviours depending on store mode:

- **Gateway-managed:** `collection_method === 'manual'` (`PayPal.php:130`) → `convertManualSubscription()` (`:165-180`) flips it to `automatic` and the normal vendor-subscription path runs. Failure rolls the value back (`:139-143`).
- **Store-managed** (or `system`): `shouldChargeSubscriptionAsOneTime()` is checked first at `PayPal.php:110` and the renewal invoice is charged as a plain one-time PayPal order via `handleSinglePayment()` (`:127` / `:162`), reached through the generic `PaymentHelper::getCustomPaymentLink()` link (`Processor.php:297`).

### 4.6 Capability overrides

| Method | PayPal | Note |
|---|---|---|
| `supportsSetupWithoutCharge()` | `:200-203` | true **only** when `checkout_mode === 'paypal_pro'` (Stripe's is unconditionally true) |
| `chargeRenewal()` | `:264-267` | → `Processor::chargeVaultedRenewal()` |
| `reconcileRenewalCharge()` | `:275-278` | → `Processor::reconcileVaultedRenewal()` |
| `syncRemoteTransaction()` | `:280-283` | → `Processor::syncRemoteTransaction()` |
| `processRefund()` | `:1228-1238` | → `PayPalHelper::processRemoteRefund()` |

`PayPalSubscriptions` overrides `verifyVendorSubscription()` `:23-47`, `reSyncSubscriptionFromRemote()` `:310`, `cancel()` `:744`, and uniquely implements `resume()` `:797` — the reason PayPal declares `resume_subscription`. The base class has no default `resume()`; its `resumeSubscription()` is an unsupported stub. Admin lifecycle actions use the subscription model/service wrapper, which selects the appropriate implementation.

### 4.7 `collection_method` write sites

| Line | Kind | Detail |
|---|---|---|
| `PayPal.php:117` | read | `=== 'system'` → vault-on-success branch |
| `:130` | read | `=== 'manual'` → conversion branch |
| `:141` | **WRITE** | `'manual'` — rollback when the conversion payment returns `WP_Error` |
| `:167` | read | guard inside `convertManualSubscription()` |
| `:175` | **WRITE** | `'automatic'` in `convertManualSubscription()` |

PayPal never writes `'system'` either — that value is set by core subscription-creation code, not the gateway.

---

## 5. Cash on delivery (`offline_payment`)

### 5.0 Renewal and reactivation

- **Billing modes:** Manual/offline renewal only; no vendor-managed schedule or core system-charge implementation.
- **Confirmation:** The invoice remains unpaid until a later paid action. Its paid transition enters `StatusHelper` and `RenewalService::handleRenewalPaid()`; COD has no remote payment IPN or remote resync.
- **Reactivation:** Eligible store-billed subscriptions use the shared local reactivation path or Pro reactivation checkout with offline collection. Completing checkout alone does not prove the renewal was paid.
- **Exception:** The manual-conversion helper can cancel an existing automatic vendor schedule before converting, but returns early for already-manual/system subscriptions. This is distinct from the customer gateway-switch flow.

Full flow: [manual invoice payment](./RENEWAL-CONFIRMATION-PATHS.md#manual-renewal-invoice-to-payment), [reactivation](./RENEWAL-CONFIRMATION-PATHS.md#reactivation-a-separate-checkout-or-local-operation), and [renewal IPN/resync](./RENEWAL-CONFIRMATION-PATHS.md#automatic-renewal-via-ipn-or-resync).

> **Plain English.** Nothing talks to a payment company. A nonzero order waits for a later paid action. Checkout can still complete the cart and emit an offline order-placement notification; renewal invoices skip that placement notification. Because of that, it takes several shortcuts the other gateways don't.

| | |
|---|---|
| **Capabilities** | `['payment', 'refund', 'offline']` (`Cod.php:19`). No subscription module is passed to the constructor (`:51-54`), so `has('subscriptions')` is false and nothing is auto-appended. |
| **At checkout** | `makePaymentFromPaymentInstance()` `:56` calls `maybeConvertToManualSubscription()` then `CodHandler::handlePayment()` (`CodHandler.php:22`). Payment parks at `Status::PAYMENT_PENDING` (`Cod.php:197-201`). |
| **When admin marks paid** | `handlePaymentPaid()` `:76` auto-completes digital orders (`:91-92`) and dispatches `OrderStatusUpdated` (`:106`); physical orders take the branch at `:110`. |
| **The shortcut** | `maybeUpdateSubscription()` `:117-142` queries `Subscription::where('parent_order_id', …)` and flips each to `'active'` with a raw `save()` — bypassing `SubscriptionService` entirely. No events, no transaction rows. |
| **Free orders** | Zero-total carts short-circuit to `CodHandler::handleZeroTotalPayment()` (`CodHandler.php:76`): `TRANSACTION_SUCCEEDED` `:81`, `syncOrderStatuses()` `:84`, service-based activation through `SubscriptionService::syncSubscriptionStates()` and `SubscriptionActivated` when the offline subscription has non-positive recurring total. |
| **Not available** | No resync, no background charging; `handleIPN()` (`Cod.php:216`) is an empty stub. |

### ⚠️ Read before touching `maybeConvertToManualSubscription()`

Switching a subscription to COD cancels any vendor subscription through the old gateway, then stamps `collection_method = 'manual'`, `current_payment_method = 'offline_payment'`, `vendor_subscription_id = null` (`Core/AbstractPaymentGateway.php:340-343`).

But the method **returns early for both `manual` and `system`** (`:319`). The comment at `:316-318` explains why: without the `system` check, paying a system renewal invoice by cash would silently downgrade the subscription and switch off automatic charging for good.

For a new store-managed COD subscription, `resolveCollectionMethodFor()` gates `'system'` behind `has('system_subscription')`, the initial selection to `manual`. Paying an existing system invoice via COD is a separate case: the conversion helper preserves `system` at that point, and later capability reconciliation may demote it if its current gateway cannot auto-charge.

---

## 6. Airwallex

### 6.0 Renewal and reactivation

- **Billing modes:** The core upcoming placeholder implements no usable renewal modes.
- **Confirmation:** No renewal confirmation/resync path: its payment method terminates, and the actual refund interface inherits the base unsupported result.
- **Reactivation:** No gateway-backed reactivation in this placeholder. Core local subscription operations are not evidence of remote gateway support.
- **Exception:** The active Airwallex addon replaces this manager entry and has a separate implementation; see its addon summary.

Full flow: [manual invoice payment](./RENEWAL-CONFIRMATION-PATHS.md#manual-renewal-invoice-to-payment), [reactivation](./RENEWAL-CONFIRMATION-PATHS.md#reactivation-a-separate-checkout-or-local-operation), and [renewal IPN/resync](./RENEWAL-CONFIRMATION-PATHS.md#automatic-renewal-via-ipn-or-resync).

> **Plain English.** Core registers an upcoming placeholder whose payment method terminates without processing a payment. This section describes that class only; the Airwallex addon replaces it with a separate implementation.

**Does the core placeholder support subscriptions? No.** The active `airwallex-for-fluent-cart` addon has a different implementation with a subscription module. The core placeholder's capability array is exactly `['payment', 'refund', 'webhook']` (`Airwallex.php:13-17`): no `subscriptions`, no `system_subscription`, no `manual_subscription`. It also passes no subscription module to its constructor (`:19-22`), so the automatic append at `AbstractPaymentGateway.php:37-39` never fires either.

The placeholder payment method and its legacy `refund()` method are stubs — `makePaymentFromPaymentInstance()` (`:45-49`) and `refund()` (`:51-55`) each carry a `// todo: implement in future` comment followed by `die()`. The comment on `handleIPN()` (`:57`) states the integration is unreleased (`meta 'upcoming' => true`) and that the handlers below it are unfinished scaffolding.

The actual `processRefund()` gateway interface is not overridden here and keeps the base `not_implemented` result. No resync or background charging is implemented in this core placeholder.

---

## 7. Who bills a renewal

> **Plain English.** When a new subscription is created, one small function decides whether the store will charge it in the background or just email an invoice. The deciding factor is whether the gateway is *capable* of it — which is why Cash on Delivery can never be put in charge of an automatic charge.

### 7.1 The decision

```
                                    ┌─ YES ─► system   (store charges the saved token)
new subscription ─► isSystemChargeEnabled()
                    AND gateway->has('system_subscription')
                                    └─ NO ──► manual   (customer pays an invoice link)
```

```php
// app/Modules/Subscriptions/Services/SubscriptionManagementMode.php:67-74
public static function resolveCollectionMethodFor($gateway): string
{
    if (self::isSystemChargeEnabled() && $gateway && $gateway->has('system_subscription')) {
        return 'system';
    }

    return 'manual';
}
```

The same capability guard is re-applied to whatever the `fluent_cart/subscription_collection_method_{gateway}` filter returns, in `sanitizeCollectionMethod()` (`:80-91`) — a filter answering `'system'` for an incapable gateway degrades to `'manual'`.

Gateway-managed stores instead convert `manual` → `automatic`, handing billing back to Stripe or PayPal (`Stripe::convertManualSubscription()` `:162`, `PayPal::convertManualSubscription()` `:165`).

Relevant constants (`SubscriptionManagementMode.php:19-30`): `SETTING_KEY = 'subscription_management_mode'` with values `GATEWAY_MANAGED` / `STORE_MANAGED`; `SYSTEM_CHARGE_KEY = 'subscription_system_charge'`; `MANUAL_FALLBACK_KEY = 'subscription_manual_fallback'`; `CONFIG_KEY = 'management_mode'`.

### 7.2 The stamp that outlives the setting

`AbstractPaymentGateway::shouldChargeSubscriptionAsOneTime()` (`Core/AbstractPaymentGateway.php:289-310`) does three things in order:

1. bails unless `collection_method ∈ ['manual', 'system']` (`:295`)
2. returns true if the subscription itself was **born** store-managed (`:302`)
3. otherwise falls back to the store's current setting (`:309`)

That middle check reads a per-subscription stamp in `config['management_mode']` (`SubscriptionManagementMode::isSubscriptionStoreManaged()`, `:93-102`). It exists so a subscription created under store-managed mode is never quietly converted to automatic billing later, even if the merchant flips the store setting back.

### 7.3 Shared invoice scheduling and system charging

> **Plain English.** A gateway only knows *how* to charge. It never decides *when*. The hourly `StoreManagedRenewal` scheduler creates renewal invoices and processes overdue invoices. `SystemChargeService` owns saved-token charges, reconciliation, retries, and fallback. See the [shared lifecycle](./SUBSCRIPTION-LIFECYCLE.md#renewal-invoices-and-confirmation) for both services and their events.

`app/Modules/Subscriptions/Services/SystemChargeService.php`:

| Method | Line | What it does |
|---|---|---|
| `executeCharge($orderId, $attempt)` | 487 | Gates on `has('system_subscription')` at `:560`, then calls `$gateway->chargeRenewal($paymentInstance, ['attempt' => $attempt])` at **`:576`** |
| `reconcileProcessingCharge($orderId)` | 634 | Same gate at `:689`, then `reconcileRenewalCharge()` for slow-settling charges |
| `reconcileGatewayCapability($subscription)` | 240 | Demotes a subscription whose gateway lost the capability (gate at `:251`) |
| `demoteToManual($subscription, $reason)` | 271 | The downgrade both gateways call when no reusable token comes back |
| `chargeNow(Order $invoice, $subscription, $actorId)` | 339 | Admin-triggered immediate charge (gate at `:380`) |
| `scheduleCharge()` / `getRetryOffsets()` | 465 / 205 | Queuing and the dunning retry schedule |
| `isExhausted`, `hasQueuedCharge`, `unscheduleCharges`, `restoreScheduledChargesForSubscription`, `clearFailureState`, `cancelPendingCharge` | 141, 93, 155, 168, 66, 819 | Lifecycle bookkeeping |

The gateways contribute only the stored token and the `chargeRenewal()` / `reconcileRenewalCharge()` implementations.

### 7.4 Every place a renewal gets recorded

The following core call sites distinguish vendor-collected payments from existing renewal invoices. The names alone do not identify the collection method; `recordManualRenewal()` also handles some automatic reactivation/conversion payments. See the [event contract](./SUBSCRIPTION-LIFECYCLE.md#renewal-events-and-effects).

| Call site | Method | Situation |
|---|---|---|
| `PayPalGateway/IPN.php:912` | `recordRenewalPayment` | PayPal billed it, webhook arrived |
| `PayPalGateway/PayPalSubscriptions.php:463` | `recordRenewalPayment` | Backfilled during a resync |
| `StripeGateway/Webhook/Webhook.php:388` | `recordRenewalPayment` | Stripe billed it, webhook arrived |
| `StripeGateway/StripeSubscriptions.php:178` | `recordRenewalPayment` | Backfilled during a resync |
| `PayPalGateway/Processor.php:764` | `recordManualRenewal` | First cycle after a reactivation |
| `StripeGateway/Confirmations.php:1210` | `recordManualRenewal` | Customer paid a renewal invoice themselves |
| `app/Modules/Subscriptions/Services/SubscriptionService.php:142` | `recordManualRenewal` | Internal delegation |

Cod and Airwallex appear in neither list.

---

## 8. The add-on placeholders

> **Plain English.** The `PromoGateways` folder looks like a pile of extra gateways. It isn't — these are adverts. They appear on the settings screen to point at an add-on or the pro plugin, and no payment code runs behind them.

| Folder | Contents | What they are |
|---|---|---|
| `PromoGateways/Addons/` | Flutterwave, MercadoPago, Paystack, Razorpay, **Square**, SSLCommerz (+ `AddonGatewaySettings`) | Delivered as separate add-ons |
| `PromoGateways/Pro/` | Authorize.Net, Mollie, Paddle (+ `PromoGatewaySettings`) | Pro-plugin upsells |
| `PaystackGateway/` | An empty `index.php` | Leftover directory stub |

Square belongs to the same add-on set as the five usually named together. None of these classes appear in `GlobalPaymentHandler.php:27-30`, so they never enter the gateway manager, never expose a capability list that `has()` can read, and are invisible to `resolveCollectionMethodFor()`. The placeholder itself performs no billing.

---

## 9. Lifecycle and source basis

For reactivation, gateway switching, card update, cancellation, renewal dates, and effects on email/licenses/access, read [SUBSCRIPTION-LIFECYCLE.md](./SUBSCRIPTION-LIFECYCLE.md).

This map describes source behavior at the revisions listed above. No live gateway transactions were run for this documentation update.
