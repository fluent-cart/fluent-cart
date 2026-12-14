# Payment Method Rendering & Collection-Method Conversion Guide

Two separate questions come up constantly around subscription checkout, and mixing them up is the source of most confusion:

1. **Rendering** — which gateways does the customer even *see* in the payment-method list, for a given cart?
2. **Conversion** — once a gateway is picked and paid, does the subscription's `collection_method` *change* as a result?

This guide is the single reference for both, covering all three cart shapes FluentCart bills against: a **new subscription**, a **renewal invoice**, and a **reactivation**.

> Read [`subscription-engine.md`](./subscription-engine.md) first if you don't already know what `collection_method` (`automatic` / `manual` / `system`) means and how the renewal engine works. This guide assumes that vocabulary.

---

## 1. Where the logic lives

Everything in this guide is one class: **`app/Modules/Subscriptions/Services/SubscriptionGatewayGate.php`**, registered from `SubscriptionModule::init()`.

```php
// register() — :28
add_filter('fluent_cart/checkout_active_payment_methods', [$this, 'filterCheckoutPaymentMethods'], 10, 2);
// add_action('fluent_cart/before_payment_methods', [$this, 'renderSubscriptionGatewayNotice']);
```

The notice hook is **currently commented out**, so `renderSubscriptionGatewayNotice()` (§3.3) is dead code kept for when the copy is finalised. Nothing renders it today.

`filterCheckoutPaymentMethods($methods, $data)` (`:34`) is the single entry point. It looks at `$cart->checkout_data` to figure out which of the three cart shapes it's dealing with, then dispatches:

```php
if (Arr::get($checkoutData, 'renewal_order')) {
    return $this->gatewaysForExistingSubscription(
        $methods,
        SubscriptionManagementMode::resolveRenewalSubscription($cart),
        $cart
    );
}

if (Arr::get($checkoutData, 'renew_data.subscription_hash')) {
    return $this->gatewaysForExistingSubscription(
        $methods,
        SubscriptionManagementMode::resolveReactivationSubscription($cart),
        $cart
    );
}

return $this->gatewaysForNewSubscription($methods, $cart);
```

Non-subscription carts, and subscription carts with no `checkout_data` markers, pass straight through untouched (`:37-39`).

**Conversion** (the collection_method actually flipping) does *not* live in this class at all — it happens at charge time, inside each gateway's `makePaymentFromPaymentInstance()`. This class only controls whether a gateway capable of converting a subscription is ever *offered* in the first place. Section 4 covers conversion.

---

## 2. Vocabulary this guide relies on

### Capability flags

Declared per-gateway as `$supportedFeatures`, read with `AbstractPaymentGateway::has($feature)` (`:52`):

| Flag | Meaning | Who has it |
|---|---|---|
| `subscriptions` | Gateway can create its own vendor subscription object | Stripe, PayPal, Paddle, Mollie, Authorize.net, Square, Paystack, Flutterwave, Razorpay |
| `manual_subscription` | Gateway has a working one-time-charge path for a store-managed subscription's first payment — no vendor subscription created | Stripe, PayPal, Authorize.net, Mollie, Paddle |
| `system_subscription` | Gateway can be charged a saved token by FluentCart itself (off-session) | Stripe, PayPal only |
| `offline` | No online charge at all (COD, bank transfer) — always safe to show | COD / offline gateways |

`has('subscriptions')` is auto-appended by the constructor whenever a subscription module is injected — never trust the literal `$supportedFeatures` array for this check (see `subscription-engine.md` §2 for the Razorpay typo trap).

### `supportsSetupWithoutCharge()`

Whether a gateway can vault a payment method **without an accompanying charge** — a SetupIntent-style flow. Base default is `false` (`AbstractPaymentGateway.php:231`). Only two gateways override it, and only conditionally:

```php
// Stripe.php:178
public function supportsSetupWithoutCharge(): bool
{
    return ($this->settings->get('checkout_mode') ?? 'onsite') === 'onsite';
}

// PayPal.php:200
public function supportsSetupWithoutCharge(): bool
{
    return $this->settings->get('checkout_mode') === 'paypal_pro';
}
```

Hosted-checkout modes (Stripe Checkout Sessions, PayPal's non-pro smart buttons) keep the pre-feature behavior: hidden on a zero-payable cart, because they cannot vault without also charging.

### Store settings

`app/Modules/Subscriptions/Services/SubscriptionManagementMode.php`:

| Key | Values | Default |
|---|---|---|
| `subscription_management_mode` | `gateway_managed` \| `store_managed` | `gateway_managed` |
| `subscription_system_charge` (auto-charge toggle) | `yes` \| `no` | `no` |
| `subscription_manual_fallback` (manual-fallback toggle) | `yes` \| `no` | `no` |

`isSystemChargeEnabled()` (`:44`) is hard-`false` unless the mode is `store_managed` — the toggle is inert under `gateway_managed`.

### The manual-fallback opt-in setting

```php
// SubscriptionManagementMode.php:58
public static function isManualFallbackEnabled(): bool
{
    if (self::isStoreManaged()) {
        return false;
    }

    return App::storeSettings()->get(self::MANUAL_FALLBACK_KEY, 'no') === 'yes';
}
```

**Default `no`.** Under `gateway_managed`, a gateway that cannot create a vendor subscription (COD, bank transfer, Airwallex) is **hidden** on subscription carts, because selling a subscription through it silently produces a `manual` subscription that the store then has to invoice by hand — a fallback nobody asked for. Turning on "Allow gateways without subscription support" (the checkbox under Gateway Managed in Settings → Store → Who manages subscriptions?) restores the pre-feature behaviour and re-admits those gateways.

This was originally a filter, `fluent_cart/enable_manual_subscription_on_gateway_manage`. It was promoted to a stored setting before ever shipping (the filter never reached a tagged release), so there's no back-compat shim — `SubscriptionGatewayGate::manualFallbackOnGatewayManage()` just delegates straight to `isManualFallbackEnabled()` above, no `apply_filters` involved.

One property still matters: it governs **`manual` subscriptions only**. An `automatic` subscription's rendering ignores it entirely (§3.2), and it has no effect at all under `store_managed` (the method short-circuits to `false`).

### The stamp — why *when a subscription was born* matters as much as its current `collection_method`

A store-managed subscription gets `config['management_mode'] = 'store_managed'` written onto its row at creation (`CheckoutProcessor.php:962-970`), whenever it's `manual`/`system` **and** the store is store-managed at that moment:

```php
if (in_array($subscriptionData['collection_method'], ['manual', 'system'], true) && SubscriptionManagementMode::isStoreManaged()) {
    $subscriptionConfig[SubscriptionManagementMode::CONFIG_KEY] = SubscriptionManagementMode::STORE_MANAGED;
}
```

`SubscriptionManagementMode::isSubscriptionStoreManaged($subscription)` (`:128`) reads that stamp back. Because `system` can *only* ever be produced while the store is store-managed, **every `system` subscription is always stamped** — there's no unstamped `system` to worry about. `manual`, on the other hand, can be born either way:

- **Store-managed birth** (stamped): the merchant intentionally wanted FluentCart to own this schedule. Must stay one-time-charged forever, even if the store setting later flips back to `gateway_managed`.
- **Gateway-managed birth** (unstamped): `manual` here just means "the chosen gateway couldn't create a vendor subscription" (COD, bank transfer) — a fallback, not a deliberate store-managed choice. If the store is *still* gateway-managed today, paying this subscription's renewal through a subscription-capable gateway is allowed to **convert** it to `automatic`.

This is why the class doc-comment and this guide keep saying "born X" / "stamped" instead of just checking the live setting — the stamp is the actual source of truth, the live setting is only consulted for unstamped rows.

---

## 3. Rendering

### 3.1 New subscription cart — `gatewaysForNewSubscription()` (`:63`)

```php
private function gatewaysForNewSubscription($methods, $cart)
{
    $zeroPayable = self::getPayableNow($cart) <= 0;

    if (SubscriptionManagementMode::isStoreManaged()) {
        return self::storeBilledOnly($methods, $zeroPayable, SubscriptionManagementMode::isSystemChargeEnabled());
    }

    if (self::manualFallbackOnGatewayManage()) {
        return $zeroPayable ? self::zeroFirstPaymentCapable($methods) : $methods;
    }

    return self::subscriptionCapableOnly($methods);
}
```

Three predicates carry the whole class, and renewal carts reuse the same ones:

```php
// :120 — the gateway owns the schedule
subscriptionCapableOnly()   => $gateway->has('subscriptions')

// :127 — cannot create a vendor subscription, so it cannot convert anything
oneTimePaymentOnly()        => !$gateway->has('subscriptions')

// :161 — nothing due today; can this gateway start the schedule at zero?
zeroFirstPaymentCapable()   => $gateway->has('subscriptions') || $gateway->has('offline')

// :175 — the store bills this itself
storeBilledOnly($zeroPayable, $autoChargeable) =>
    $zeroPayable
        ? $gateway->has('offline')
          || ($autoChargeable && $gateway->has('system_subscription') && $gateway->supportsSetupWithoutCharge())
        : $gateway->has('offline') || !$gateway->has('subscriptions') || $gateway->has('manual_subscription')
```

`storeBilledOnly()`'s non-zero arm admits subscription-capable gateways **only** when they declare `manual_subscription`, because that is the marker for "this gateway will honour `shouldChargeSubscriptionAsOneTime()` and take the single-payment route instead of creating a vendor schedule" (§4.2). A subscription-capable gateway without that flag would build a parallel schedule behind the renewal engine. `manual_subscription` says nothing about the zero-payable case — that arm still keys off `system_subscription` + `supportsSetupWithoutCharge()`, since taking `manual_subscription`'s one-time-charge path is meaningless when there's nothing to charge today.

Full decision matrix:

| Mode | Fallback filter | Auto-charge | Payable now | Admitted |
|---|---|---|---|---|
| `gateway_managed` | **off** (default) | — | `> 0` | `subscriptions` **only** — no silent drop to manual billing |
| `gateway_managed` | **off** (default) | — | `0` | `subscriptions` **only** (offline is *not* admitted: the store would have to invoice by hand forever) |
| `gateway_managed` | **on** | — | `> 0` | everything |
| `gateway_managed` | **on** | — | `0` | `subscriptions` **+** offline (a payment-only online gateway still cannot start a zero-amount schedule) |
| `store_managed` | ignored | on or off | `> 0` | no `subscriptions` **+** `manual_subscription` **+** offline (the auto-charge toggle doesn't matter here) |
| `store_managed` | ignored | **on** | `0` | `system_subscription` **and** `supportsSetupWithoutCharge()` **+** offline |
| `store_managed` | ignored | **off** | `0` | offline **only** |

The two `store_managed` zero rows look inconsistent with the `> 0` row at first glance — auto-charge doesn't matter when something is payable now, but it's decisive when nothing is. That's intentional, not a bug:

- **`> 0` row:** whatever gets picked, it's charged as a plain one-time payment today (`shouldChargeSubscriptionAsOneTime()`, §4.2) — the resulting `collection_method` is `system` if auto-charge is on, `manual` if off, but *something real gets charged either way*, so showing the gateway is always useful.
- **`0` row:** nothing is charged today at all. If auto-charge is off, the subscription is going to end up `manual` regardless of which card-based gateway is picked — and a `manual` subscription's saved token is never auto-charged. Vaulting a card for a token that will never be used is pure friction with no payoff, so the gateway isn't offered; only offline stays available. If auto-charge is on, the vaulted token *will* be used for the first real charge at trial end, so the setup flow is worth showing.

### 3.2 Renewal cart & reactivation cart — `gatewaysForExistingSubscription()` (`:82`)

Both cart shapes pay for a subscription that **already exists**, so the store's *current* setting is not the primary question — how the subscription behaves is:

```php
private function gatewaysForExistingSubscription($methods, $subscription, $cart)
{
    if (!$subscription) {
        return $methods;
    }

    $storeManaged     = SubscriptionManagementMode::isStoreManaged();
    $collectionMethod = $subscription->collection_method;

    if (!$storeManaged && $collectionMethod === 'automatic') {
        $eligible = self::subscriptionCapableOnly($methods);
    } elseif (!$storeManaged
        && $collectionMethod === 'manual'
        && !SubscriptionManagementMode::isSubscriptionStoreManaged($subscription)) {
        if (self::isAdvanceRenewal($cart)) {
            $eligible = self::oneTimePaymentOnly($methods);
        } else {
            $eligible = self::manualFallbackOnGatewayManage()
                ? $methods
                : self::subscriptionCapableOnly($methods);
        }
    } else {
        $autoChargeable = $collectionMethod === 'system'
            || SubscriptionManagementMode::isSystemChargeEnabled();

        $eligible = self::storeBilledOnly($methods, self::getPayableNow($cart) <= 0, $autoChargeable);
    }

    return self::currentMethodFirst($eligible, $subscription);
}
```

| `collection_method` | Born / current mode | Invoice timing | Admitted |
|---|---|---|---|
| `automatic` | store is `gateway_managed` | — | `subscriptions` **only** — the vendor already owns the schedule, and a one-time gateway would strand it. The manual-fallback setting does **not** apply |
| `automatic` | store is `store_managed` | — | store-billed set (`storeBilledOnly()`) — a store-managed store never hands a schedule back to a gateway. See the known gap in §4.5 |
| `manual` | born gateway-managed (unstamped), store still `gateway_managed` | **before `due_date`** | no `subscriptions` **only** — conversion is blocked so the customer can't lose their remaining advance days (see below) |
| `manual` | born gateway-managed (unstamped), store still `gateway_managed` | on/after `due_date`, or a reactivation | manual-fallback setting **on** → everything (a subscription-capable gateway **converts this to `automatic`**, §4.1); setting **off** → `subscriptions` only |
| `manual` | stamped store-managed at birth, **or** store is `store_managed` today | — | store-billed set — one-time charge only, no conversion |
| `system` | always stamped store-managed at birth (can't be otherwise) | — | store-billed set — one-time charge only, no conversion ever exists for `system` |
| unresolvable subscription | — | — | **everything, untouched** — nothing to gate |

Two rows deserve their own explanation.

#### Why the advance-renewal guard exists (`isAdvanceRenewal()`, `:143`)

`RenewalService` creates a renewal invoice **days before** its due date (`due_date` order meta = the subscription's `next_billing_date` at generation time, written at `RenewalService:141`) so the customer has time to pay. `isAdvanceRenewal()` returns true while that meta is still in the future:

```php
$dueDate = $order->getMeta('due_date');

return $dueDate && strtotime($dueDate) > time();
```

Paying such an invoice through a subscription-capable gateway converts the subscription (§4.1) and the vendor subscription is created **anchored to today** — `Processor.php` only sets `trial_end` when the *plan* carries trial days, so nothing bridges the gap to `due_date`. The customer is charged now and their next billing date becomes `today + interval`: every day between now and the original due date is forfeited. Store-billed payment has no such problem, because `RenewalService::handleRenewalPaid()` (`:510`) anchors to `due_date` when the invoice is paid on or before it, preserving the cadence.

So the guard is scoped exactly to the carts where conversion is possible *and* days are at stake: gateway-managed store, `collection_method = manual`, unstamped, `due_date` in the future. Note that it uses `oneTimePaymentOnly()` (`!has('subscriptions')`) and **not** `storeBilledOnly()` — the latter would admit Stripe and PayPal on the strength of their `system_subscription` flag, but `shouldChargeSubscriptionAsOneTime()` returns `false` for an unstamped `manual` subscription on a gateway-managed store (§4.2), so they would still take the subscription route. Strict `!has('subscriptions')` is the only predicate that actually blocks conversion here.

Consequences worth knowing:

- The guard is **independent of the manual-fallback setting**. With the setting off this branch used to fall through to `subscriptionCapableOnly()`, which is forced conversion with the same day-loss.
- If a store has no one-time gateway active, an advance-renewal checkout for one of these subscriptions renders **zero** payment methods. Deliberate: the customer pays on or after the due date rather than silently losing days.
- **Reactivation carts are unaffected** — they carry no `due_date` meta, and an expired subscription has no advance days left to protect.

#### Why an unresolvable subscription gates nothing

The cart named a subscription (`renewal_order`, or a `renew_data.subscription_hash`) that no longer resolves to a row. Filtering here has no upside: the gate cannot know what rule to apply, and the charge already fails safely — `StripeGateway/Processor.php:33` returns `WP_Error('no_subscription')` before any API call. An earlier draft failed closed to the strictest rule, which broke plain one-time checkouts whenever a hash went stale.

#### Current payment method first

`currentMethodFirst()` (`:189`) re-orders the surviving list so the method already on the subscription (`current_payment_method`) leads, when it is still admitted. Renewals and reactivations are repeat payments — the customer's existing method should be the first thing they see.

### 3.3 The customer/admin notice — `renderSubscriptionGatewayNotice()` (`:214`)

> **Currently disabled.** Its `add_action` in `register()` is commented out (`:31`), so none of this renders today. The method is kept because the logic is correct and only the copy is unsettled; re-enabling it is a one-line change.

Would fire on `fluent_cart/before_payment_methods`, **new-subscription carts only** (`isNewSubscriptionCart()`, `:283` — renewal/reactivation carts never show this, since they aren't affected by the store's management-mode setting at all).

- **Customer-facing:** a neutral "no payment due today" line whenever `$zeroPayable` is true.
- **Admin-only** (`current_user_can('manage_options')`): re-runs `gatewaysForNewSubscription()` against every active gateway, diffs it against the full list, and — if anything was hidden — explains why and links to Payment Settings. The hint text branches on `isSystemChargeEnabled()` so it always matches what §3.1's matrix actually did.

---

## 4. Conversion — what actually changes `collection_method` after checkout

### 4.1 `manual` → `automatic` (the only conversion path that exists)

Both Stripe (`Stripe.php:154`) and PayPal (`PayPal.php:165`) implement `convertManualSubscription()`, called from inside `makePaymentFromPaymentInstance()` only when **all** of these are true:

1. `shouldChargeSubscriptionAsOneTime()` returned `false` (§4.2) — i.e. this is an unstamped `manual` subscription and the store is currently `gateway_managed`.
2. `$subscription->collection_method === 'manual'`.

```php
// Stripe.php:154 (PayPal's is functionally identical)
public function convertManualSubscription($paymentInstance, $paymentArgs)
{
    $subscription = $paymentInstance->subscription;

    if (!$subscription || $subscription->collection_method !== 'manual') {
        return new \WP_Error('invalid_subscription', ...);
    }
    if (in_array($subscription->status, ['completed'])) {
        return new \WP_Error('subscription_invalid_status', ...);
    }

    $subscription->collection_method = 'automatic';
    $subscription->current_payment_method = 'stripe'; // or 'paypal'
    $subscription->save();

    return true;
}
```

The flip happens **before** the vendor subscription is actually created. If creating it fails, the caller rolls the row back:

```php
$result = (new Processor())->handleSubscription($paymentInstance, $paymentArgs);

if (is_wp_error($result)) {
    $subscription->update([
        'collection_method'      => 'manual',
        'current_payment_method' => $previousPaymentMethod,
    ]);
} else {
    $subscription->addLog('Converted to automatic billing', ...);
    do_action('fluent_cart/subscription_converted_to_automatic', [
        'subscription'   => $subscription,
        'payment_method' => 'stripe', // or 'paypal'
    ]);
}
```

`fluent_cart/subscription_converted_to_automatic` is the hook to listen for if you need to react to this (e.g. notify the customer their billing model changed).

**The new vendor subscription is anchored to "now", not to the invoice's `due_date`.** `Processor::handleSubscription()` sets `trial_end` only when the *plan* carries `trial_period_days` (`StripeGateway/Processor.php:105-121`); there is no mechanism that bridges "the period this invoice was for started on X". Conversion therefore charges immediately and re-anchors `next_billing_date` to `today + interval`. That is exactly why §3.2 refuses to offer a converting gateway while the invoice is still in its advance window — the gate is the only thing standing between an early payer and a lost part-period. If you ever add due-date anchoring here (a Stripe `billing_cycle_anchor` / `trial_end` set to `due_date`), the advance guard becomes redundant and should be removed in the same change.

**There is no `system` → `automatic` path, ever.** `system` is only reachable via a store-managed birth, which is always stamped, which `shouldChargeSubscriptionAsOneTime()` always treats as one-time-only. If you're tempted to add one, don't — read §2's stamp explanation first and raise it as a deliberate product decision, not a bug fix.

### 4.2 The charge-time enforcement point — `shouldChargeSubscriptionAsOneTime()`

`AbstractPaymentGateway.php:278`. This is the **real** boundary — §3's rendering is UX only; this is what a gateway actually consults before deciding whether to run its subscription-creation branch at all:

```php
protected function shouldChargeSubscriptionAsOneTime(PaymentInstance $paymentInstance): bool
{
    $subscription = $paymentInstance->subscription;

    if (!$subscription || !in_array($subscription->collection_method, ['manual', 'system'], true)) {
        return false;
    }

    if (SubscriptionManagementMode::isSubscriptionStoreManaged($subscription)) {
        return true;
    }

    return SubscriptionManagementMode::isStoreManaged();
}
```

Every gateway with a subscription branch (`makePaymentFromPaymentInstance()`) must consult this **before** its conversion / vendor-subscription logic and route to a plain one-time charge when `true`. Stripe and PayPal additionally implement `convertManualSubscription()` (§4.1); Authorize.net, Mollie, and Paddle (fluent-cart-pro) have no conversion path at all, so for them the guard is simpler — it's the only thing standing between the guard call and their vendor-subscription branch:

```php
// AuthorizeDotNet.php — makePaymentFromPaymentInstance()
if ($this->shouldChargeSubscriptionAsOneTime($paymentInstance)) {
    return (new AuthorizeDotNetProcessor($this->authorizeSettings))->handleSinglePayment($paymentInstance);
}
```

Mollie and Paddle mirror this exactly, each calling their own existing `handleSinglePayment()`. This is why `gatewaysForExistingSubscription()` in §3.2 is written to mirror this method's exact conditions — rendering and charging must never disagree, or a customer could be shown a gateway that then refuses (or worse, silently converts) at charge time.

**Adding this to a new third-party gateway** is exactly the two steps above — the flag in `$supportedFeatures`, the guard in `makePaymentFromPaymentInstance()` — nothing else changes. See [subscription-engine.md § manual_subscription](./subscription-engine.md#manual_subscription-adding-store-managed-support-to-a-third-party-gateway) for the full writeup and the `system_subscription` distinction.

Read the branches carefully before assuming a rendered gateway will behave:

| Subscription | `shouldChargeSubscriptionAsOneTime()` | Meaning for rendering |
|---|---|---|
| `automatic` (any store mode) | `false` | a rendered Stripe/PayPal **will** create a vendor schedule |
| stamped store-managed `manual`/`system` | `true` | safe: single payment, no schedule |
| unstamped `manual`, store `store_managed` today | `true` | safe |
| unstamped `manual`, store `gateway_managed` today | `false` | a rendered Stripe/PayPal **will** convert — the case §3.2's advance guard exists for |

### 4.5 Known gap — `store_managed` + `automatic`

Under `store_managed`, §3.2 routes an `automatic` subscription to `storeBilledOnly()`, which admits Stripe and PayPal (both declare `system_subscription`). But the table above shows `shouldChargeSubscriptionAsOneTime()` returns `false` for `automatic` regardless of store mode, so those gateways still take the subscription route and create a vendor schedule at charge time.

Rendering therefore *narrows* the list under store-managed but does not fully deliver "a store-managed store never hands a schedule to a gateway". Closing it means extending `shouldChargeSubscriptionAsOneTime()` to return `true` for `automatic` when `isStoreManaged()` — a change in `AbstractPaymentGateway` that affects every gateway, so it is a deliberate product decision, not a drive-by fix. Until then, treat a store-managed reactivation of an `automatic` subscription as still gateway-billed.

### 4.3 `system` → `manual` (the *other* direction — demotion, not conversion)

`SystemChargeService::reconcileGatewayCapability()` (`:239`) is a self-healing check, not a conversion in the §4.1 sense — it downgrades, it never upgrades:

```php
public static function reconcileGatewayCapability($subscription)
{
    if (!$subscription || !$subscription->isSystem()) {
        return;
    }

    $gateway = $subscription->current_payment_method
        ? App::gateway($subscription->current_payment_method)
        : null;

    if ($gateway && $gateway->has('system_subscription')) {
        return;
    }

    self::demoteToManual($subscription, ...);
}
```

Fires when a `system` subscription's `current_payment_method` no longer points at a `system_subscription`-capable gateway (e.g. its saved payment method's gateway was swapped for a non-capable one some other way). `demoteToManual()` cancels queued charges, drops charge bookkeeping, and puts any invoice that was waiting on an automatic charge back into the normal manual-pay flow.

### 4.4 Server-side re-check — rendering is not the security boundary

`PaymentHelper.php:116` re-runs `fluent_cart/checkout_active_payment_methods` against the single gateway that was actually POSTed at order-placement time, and 423s on a mismatch. Hiding a gateway in the UI stops a customer from clicking it; this filter is what stops them from posting its slug directly.

---

## 5. Quick-reference: full lifecycle table

| Cart | `collection_method` today | Born | Gateway shown? | What paying it does |
|---|---|---|---|---|
| New, `gateway_managed`, `> 0`, fallback off | n/a | n/a | `subscriptions` only | `automatic`, vendor owns the schedule |
| New, `gateway_managed`, `= 0`, fallback off | n/a | n/a | `subscriptions` only | vendor sub carries the trial |
| New, `gateway_managed`, `> 0`, fallback **on** | n/a | n/a | any | `automatic` if gateway has `subscriptions`, else `manual` (unstamped) |
| New, `gateway_managed`, `= 0`, fallback **on** | n/a | n/a | `subscriptions` or offline | vendor sub carries the trial, or offline (nothing due) |
| New, `store_managed`, `> 0` | n/a | n/a | no-`subscriptions`, `manual_subscription`, or offline | one-time charge → `system` (auto-charge on, `system_subscription` gateway) or `manual` (off), stamped |
| New, `store_managed`, `= 0`, auto-charge on | n/a | n/a | `system_subscription`+setup or offline | token vaulted, no charge; becomes `system`, stamped |
| New, `store_managed`, `= 0`, auto-charge off | n/a | n/a | offline only | becomes `manual`, stamped; no card-gateway setup offered |
| Renewal/reactivation, `gateway_managed` | `automatic` | — | `subscriptions` only | gateway's normal renewal path (webhook-driven) |
| Renewal/reactivation, `store_managed` | `automatic` | — | store-billed set | one-time charge — but see the §4.5 gap: Stripe/PayPal still build a schedule |
| **Renewal before `due_date`**, `gateway_managed` | `manual` | gateway-managed (unstamped) | no-`subscriptions` only | one-time charge, stays `manual`, cadence preserved (`due_date + interval`) |
| Renewal on/after `due_date`, or reactivation, `gateway_managed` | `manual` | gateway-managed (unstamped) | Manual Fallback on → any; off → `subscriptions` only | one-time charge; subscription-capable gateway **converts to `automatic`**, schedule restarts today |
| Renewal/reactivation | `manual` | stamped store-managed, or store now `store_managed` | store-billed set | one-time charge only, stays `manual` (or `system` if this charge also saves a token) |
| Renewal/reactivation | `system` | always stamped | store-billed set | one-time charge only, never converts; can only demote to `manual` (§4.3) |
| Renewal/reactivation | unresolvable | — | everything | charge fails with `no_subscription` before any API call |

---

## 6. File index

| What | File |
|---|---|
| Rendering — all 3 cart shapes | `app/Modules/Subscriptions/Services/SubscriptionGatewayGate.php` |
| Advance-renewal guard | `SubscriptionGatewayGate.php:143` (`isAdvanceRenewal()`), `:127` (`oneTimePaymentOnly()`) |
| Manual-fallback setting | `SubscriptionGatewayGate.php:204` (`manualFallbackOnGatewayManage()`), stored as `subscription_manual_fallback` via `api/StoreSettings.php` |
| Registration | `app/Modules/Subscriptions/SubscriptionModule.php` |
| Store settings + the stamp reader | `app/Modules/Subscriptions/Services/SubscriptionManagementMode.php` |
| Collection method decided at checkout | `app/Helpers/CheckoutProcessor.php:975` (`determineCollectionMethod()`), stamp written `:962-970` |
| Charge-time one-time-charge enforcement | `app/Modules/PaymentMethods/Core/AbstractPaymentGateway.php:278` (`shouldChargeSubscriptionAsOneTime()`) |
| `manual` → `automatic` conversion | `app/Modules/PaymentMethods/StripeGateway/Stripe.php:154`, `app/Modules/PaymentMethods/PayPalGateway/PayPal.php:165` |
| `manual_subscription` one-time-charge guard (pro) | `fluent-cart-pro/app/Modules/PaymentMethods/AuthorizeDotNetGateway/AuthorizeDotNet.php`, `.../MollieGateway/Mollie.php`, `.../PaddleGateway/Paddle.php` |
| `system` → `manual` demotion | `app/Modules/Subscriptions/Services/SystemChargeService.php:239` (`reconcileGatewayCapability()`) |
| Setup-without-charge overrides | `Stripe.php:178`, `PayPal.php:200` |
| Server-side re-check | `app/Helpers/PaymentHelper.php:116` |
| Renewal invoice's `payment_status` fork (`manual` vs `system`) | `app/Modules/StoreManagedRenewal/Services/RenewalService.php:119` |
| `due_date` meta written on the invoice | `RenewalService.php:141` |
| Cadence-preserving payment (anchors to `due_date`) | `RenewalService.php:510` (`handleRenewalPaid()`) |
| Zero-payable renewal cart is structurally impossible | `app/Hooks/Handlers/CustomCheckout/CustomCheckout.php:40-44` — dies before cart-build when `total_due <= 0` |

## 7. Tests

`tests/codeception/Integration/Services/TrialSetupAdmissionTest.php` — 22 tests, 40 assertions. Run it with:

```bash
FCT_TEST_DB_ALLOW="localhost:fct_test_db" node tests/codeception/bin/run-suite.mjs Integration Integration/Services/TrialSetupAdmissionTest.php
```

Covered:

- the full **new-subscription cart** matrix from §3.1, both with the manual-fallback setting at its default and with it turned on (`..._when_manual_fallback_enabled` cases), plus the payment-only-online-gateway edge case that stays hidden either way
- the **existing-subscription cart** rule from §3.2 — `automatic` under `gateway_managed` (subscription-capable only) and under `store_managed`, `manual` unstamped with the store still `gateway_managed` (conversion window open), `manual` stamped `store_managed`, `manual` unstamped but the store now `store_managed`, `system` (always restricted), and an unresolvable subscription (`test_unresolvable_existing_subscription_gates_nothing`)
- `test_automatic_subscription_ignores_manual_fallback_opt_in` pins the rule that the opt-in governs `manual` subscriptions only

**Not covered — two known gaps:**

1. The **advance-renewal guard** (§3.2) has no automated test. Verify it by hand: generate a renewal invoice ahead of its due date on an unstamped `manual` subscription, open the Pay Now checkout, confirm subscription-capable gateways are absent; backdate the `due_date` meta and confirm they return.
2. No test drives a payment through `Stripe::convertManualSubscription()` / `PayPal::convertManualSubscription()` (§4.1) end-to-end — the coverage above proves a gateway is *offered*, not that picking it flips `collection_method`. Worth adding if you touch the conversion methods themselves.

## 8. FAQ

**Does the auto-charge toggle matter for a `store_managed` cart with something payable now?**
No. Whatever gateway is picked charges one-time regardless; the toggle only decides whether the resulting subscription is `system` or `manual`.

**Does it matter for a zero-payable (trial) cart?**
Yes — off means only offline is offered; on means `system_subscription` + setup-capable gateways are offered too. See §3.1.

**Can a `manual` subscription ever become `automatic`?**
Only if it was born under `gateway_managed` (never stamped store-managed), the store is *still* `gateway_managed` when the renewal is paid through a subscription-capable gateway, **and** the invoice is not being paid ahead of its due date. See §3.2 / §4.1.

**Can a `system` subscription ever become `automatic`?**
No — never. It can only demote to `manual` if its payment method stops being token-chargeable (§4.3).

**Does paying a renewal early vs. late change any of this?**
**Yes, for exactly one case** — an unstamped `manual` subscription on a gateway-managed store. Paid before `due_date`, only non-subscription gateways are offered, so it cannot convert; paid on or after `due_date`, the conversion window is open. Every other combination (`automatic`, `system`, anything stamped store-managed, anything under `store_managed`) is timing-independent. See §3.2's advance-guard subsection for why: converting mid-window restarts the vendor schedule today and burns the customer's remaining days.

**A subscription renders an empty gateway list on its advance renewal — bug?**
Probably not. If it's an unstamped `manual` subscription on a gateway-managed store and no non-subscription gateway is active, the empty list is the guard working as designed. Either activate a one-time/offline gateway or have the customer pay on/after the due date.

**Why is a non-subscription gateway hidden on a plain new subscription cart?**
Because the manual-fallback setting is off by default (§2). Turn on "Allow gateways without subscription support" under Gateway Managed in Settings → Store if the store genuinely wants to sell subscriptions through gateways it will have to invoice by hand.
