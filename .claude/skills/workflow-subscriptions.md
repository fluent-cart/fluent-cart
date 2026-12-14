# Workflow: Subscriptions

Read this when working on subscriptions, renewals, billing intervals, or subscription lifecycle.

## Key Files

- `app/Models/Subscription.php` — Subscription model
- `app/Models/SubscriptionMeta.php` — Subscription metadata
- `app/Helpers/Status.php` — Subscription status constants
- `app/Modules/Subscriptions/SubscriptionModule.php` — Module registration
- `app/Modules/Subscriptions/Http/` — Subscription API routes and controllers
- `app/Modules/Subscriptions/Services/` — Subscription business logic
- `app/Events/Subscription/` — 5 subscription events
- `app/Helpers/CheckoutProcessor.php` — Subscription creation during checkout
- `app/Services/PlanUpgradeService.php` (~9KB) — Plan upgrade logic

**Also see:** `.claude/skills/implement-fluent-cart-payment/REFERENCE.md` for implementing subscription support in payment gateways.

## Subscription Model

**Table:** `fct_subscriptions`

### Key Fields
| Field | Type | Notes |
|-------|------|-------|
| `customer_id` | BIGINT | FK to fct_customers |
| `parent_order_id` | BIGINT | FK to fct_orders (original order) |
| `product_id` | BIGINT | FK to posts (product) |
| `variation_id` | BIGINT | FK to fct_product_variations |
| `billing_interval` | VARCHAR | daily, weekly, monthly, quarterly, half_yearly, yearly |
| `signup_fee` | BIGINT | One-time signup charge (cents) |
| `quantity` | INT | Item quantity |
| `recurring_amount` | BIGINT | Recurring charge (cents) |
| `recurring_tax_total` | BIGINT | Tax per cycle (cents) |
| `recurring_total` | BIGINT | Total per cycle (cents) |
| `bill_times` | INT | Total billings (0 = unlimited) |
| `bill_count` | INT | Completed billings |
| `trial_days` | INT | Trial period in days |
| `trial_ends_at` | DATETIME | When trial ends |
| `expire_at` | DATETIME | Expiration date |
| `next_billing_date` | DATETIME | Next charge date |
| `canceled_at` | DATETIME | When canceled |
| `restored_at` | DATETIME | When reactivated |
| `status` | VARCHAR | Current status |
| `vendor_subscription_id` | VARCHAR | Gateway subscription ID |
| `vendor_customer_id` | VARCHAR | Gateway customer ID |
| `vendor_plan_id` | VARCHAR | Gateway plan ID |
| `current_payment_method` | VARCHAR | Active payment method |
| `config` | JSON | Flexible metadata |
| `collection_method` | VARCHAR | Billing strategy |
| `uuid` | VARCHAR | Auto-generated unique ID |

## Subscription Statuses

From `app/Helpers/Status.php`:

| Constant | Value | Description |
|----------|-------|-------------|
| `SUBSCRIPTION_ACTIVE` | `active` | Actively billing |
| `SUBSCRIPTION_TRIALING` | `trialing` | In trial period |
| `SUBSCRIPTION_CANCELED` | `canceled` | Canceled by user/admin |
| `SUBSCRIPTION_COMPLETED` | `completed` | All billing cycles done |
| `SUBSCRIPTION_PAUSED` | `paused` | Temporarily paused |
| `SUBSCRIPTION_FAILING` | `failing` | Payment failing |
| `SUBSCRIPTION_PAST_DUE` | `past_due` | Payment overdue |
| `SUBSCRIPTION_EXPIRING` | `expiring` | Approaching expiration |
| `SUBSCRIPTION_EXPIRED` | `expired` | Grace period expired |
| `SUBSCRIPTION_INTENDED` | `intended` | Setup pending |
| `SUBSCRIPTION_PENDING` | `pending` | Awaiting first payment |

### Access Validity
- **Valid (has access):** `active`, `trialing`, `completed`
- **Invalid (no access):** `expired`, `past_due`, `intended`, `pending`
- **Conditional:** Other statuses check `next_billing_date > current_time`

## Billing Intervals

| Interval | Value | Grace Period |
|----------|-------|-------------|
| Daily | `daily` | 1 day |
| Weekly | `weekly` | 3 days |
| Monthly | `monthly` | 7 days |
| Quarterly | `quarterly` | 7 days |
| Half-Yearly | `half_yearly` | 7 days |
| Yearly | `yearly` | 7 days |

## Subscription Lifecycle

### Purchase Flow
```
Checkout → CheckoutProcessor::prepareSubscriptionData()
  1. Extract subscription items from cart
  2. Calculate: trial_days, repeat_interval, bill_times, signup_fee
  3. Create Subscription (status=pending)
  4. Create OrderTransaction (type=charge, status=pending)

Payment succeeds → SubscriptionActivated event
  → Status: pending → active (or trialing if trial_days > 0)
  → Sets next_billing_date
```

### Renewal Flow
```
Next billing date reached →
  1. Gateway charges customer
  2. Create renewal Order (type=renewal, parent_id=original_order)
  3. Create OrderTransaction
  4. SubscriptionRenewed event
  5. Update bill_count + 1
  6. Calculate next next_billing_date
  7. If bill_count >= bill_times → SubscriptionCompleted
```

### Cancellation Flow
```
User/admin cancels →
  1. $subscription->cancelRemoteSubscription($args)
  2. Sets canceled_at timestamp
  3. Status: active → canceled
  4. Access continues until next_billing_date (or immediate if configured)
  5. SubscriptionCanceled event
```

### Expiration Flow
```
Hourly scheduler → checkAndExpireSubscriptions()
  1. Find subscriptions past grace period
  2. Status: active/failing → expired
  3. SubscriptionValidityExpired event
  4. Downloads and access revoked
```

### Reactivation
```
$subscription->canReactive() checks:
  - Status is canceled, expired, or failing
  - Gateway supports reactivation
$subscription->getReactivationTrialDays()
  - Calculates days until next billing
```

## Subscription Relationships

```php
$subscription->customer()        → BelongsTo Customer
$subscription->parentOrder()     → BelongsTo Order
$subscription->transactions()    → HasMany OrderTransaction
$subscription->subscriptionMeta()→ HasMany SubscriptionMeta
```

## Key Subscription Methods

```php
// Status checks
$sub->hasAccessValidity()        // Can access downloads/features
$sub->canUpgrade()               // Upgrade path exists + status allows
$sub->canUpdatePaymentMethod()   // Gateway supports payment method update
$sub->canSwitchPaymentMethod()   // Gateway supports switching
$sub->canReactive()              // Can be reactivated

// Financial
$sub->getCurrentRenewalAmount()  // Next billing amount (with proration)
$sub->getRequiredBillTimes()     // Remaining billing cycles

// Billing
$sub->guessNextBillingDate($forced)  // Calculate next billing date
$sub->getReactivationTrialDays()     // Days until next billing

// Gateway sync
$sub->cancelRemoteSubscription($args)  // Cancel with payment gateway
$sub->reSyncFromRemote()               // Re-sync state from gateway

// Metadata
$sub->getMeta($key, $default)
$sub->updateMeta($key, $value)
$sub->getLatestTransaction()
$sub->getDownloads()             // Access product downloads while active
```

## Subscription Events

| Event | Hook | Notes |
|-------|------|-------|
| SubscriptionActivated | `fluent_cart/subscription_activated` | First payment or reactivation |
| SubscriptionCanceled | `fluent_cart/subscription_canceled` | User/admin cancellation |
| SubscriptionRenewed | `fluent_cart/subscription_renewed` | Billing cycle completed |
| SubscriptionValidityExpired | `fluent_cart/subscription_validity_expired` | Past grace period |
| SubscriptionEOT | `fluent_cart/subscription_eot` | End of term |

## Subscription Data in Orders

**Order type:** `subscription` for initial purchase, `renewal` for renewals.

**OrderItem stores subscription details in `other_info` JSON:**
- `payment_type`: `subscription`
- `repeat_interval`: billing interval
- `times`: total billing count
- `trial_days`: trial period
- `billing_summary`: human-readable billing description
- `signup_fee`, `signup_fee_name`: setup fee details

## Plan Upgrades

**Service:** `app/Services/PlanUpgradeService.php`

- Upgrade paths stored in `fct_meta` (via Meta model)
- ProductController methods: `getUpgradeSettings`, `saveUpgradeSetting`, `deleteUpgradePath`, `updateUpgradePath`, `getUpgradePaths`
- `$subscription->canUpgrade()` checks status and available paths

## Common Tasks

### Adding a new billing interval
1. Add constant to `Status.php`
2. Add to `getSubscriptionStatuses()` helper
3. Add grace period in `SubscriptionHelper::getSubscriptionsGracePeriodDays()`
4. Update gateway implementations to handle the new interval
5. Update frontend billing interval selector

### Debugging subscription state
```php
$sub = Subscription::with(['customer', 'parentOrder', 'transactions'])->find($id);
$sub->status;              // Current status
$sub->bill_count;          // Completed cycles
$sub->bill_times;          // Total cycles (0=unlimited)
$sub->next_billing_date;   // When next charge happens
$sub->vendor_subscription_id;  // Gateway reference for debugging
```
