# Payment and subscription lifecycle

This guide connects gateway checkout/confirmation to renewal invoices, reactivation, switching, and downstream effects. It complements the [free](./FREE-GATEWAY-MAP.md) and [Pro](./PRO-GATEWAY-MAP.md) gateway maps and the [API reference](./APP_GATEWAY_QUICK_REFERENCE.md).

Source basis: local core `e96fb86b7` plus the local Stripe renewal-key change, Pro `f803c78c`, reviewed 2026-09-10. Paths beginning `app/` are core-relative; Pro paths are explicitly prefixed. This describes code paths, not a live gateway test. Eligibility, settings, plugin activation, and remote responses determine which path executes.

## Checkout and confirmation

`api/Checkout/CheckoutApi.php::finalizeOrder()` obtains a gateway and calls `makePaymentFromPaymentInstance()`. The resulting data may describe a payment intent, popup, hosted redirect, setup operation, or synchronous result. Creating checkout data does not mean an order is paid.

The gateway's browser return/AJAX handler or webhook verifies the remote result and updates the local transaction. Successful one-time confirmations generally converge on `StatusHelper::syncOrderStatuses()`, which derives order payment state from transactions. Some processors, such as Authorize.Net, respond directly using `wp_send_json()` rather than returning to their caller.

Automatic subscription setup is gateway-specific: Stripe can create a vendor subscription during checkout; PayPal prepares a plan for SDK approval; Mollie creates a subscription after the first payment establishes a mandate. A first payment, reusable token, local subscription row, and active remote subscription are distinct milestones.

For zero-total offline orders, `CodHandler::handleZeroTotalPayment()` marks the transaction succeeded and syncs order status. Its non-positive-recurring offline subscription branch uses `SubscriptionService::syncSubscriptionStates()` and dispatches `SubscriptionActivated` on an actual transition. Ordinary unpaid COD orders wait for a later paid action; renewal invoices do not emit the initial `order_placed_offline` notification.

## Billing ownership

| `collection_method` | Who collects | Renewal mechanism |
|---|---|---|
| `automatic` | Vendor subscription schedule | Vendor charge → webhook/resync → local renewal payment/order. |
| `system` | FluentCart | Invoice → scheduled saved-token charge → confirmation/reconciliation. |
| `manual` | Customer | Invoice → customer follows payment link → one-time checkout/confirmation. |

`Subscription::usesRenewalEngine()` groups `manual` and `system`. `SubscriptionManagementMode::resolveCollectionMethodFor()` selects system charging only when enabled and the gateway declares `system_subscription`; otherwise it selects manual collection for this store-managed decision. Gateway-managed subscription creation follows its separate automatic path.

`AbstractPaymentGateway::shouldChargeSubscriptionAsOneTime()` checks collection method and both the subscription's `config.management_mode` stamp and current store setting. A subscription born store-managed is not silently promoted when the merchant later changes the store setting. Stripe, PayPal, and the Pro gateways have explicit manual-to-automatic conversion paths for eligible unstamped subscriptions; store-billed one-time guards run first.

A saved card/token does not itself imply core system-charge support. In the reviewed gateway implementations, Stripe and PayPal declare and implement that interface. Other vendors may still bill their own automatic subscriptions.

## Renewal invoices and confirmation

For the full pay-link → existing invoice → gateway → browser/IPN → billing-date path, and the separate reactivation checkout, see [RENEWAL-CONFIRMATION-PATHS.md](./RENEWAL-CONFIRMATION-PATHS.md).

`app/Modules/StoreManagedRenewal/Services/RenewalScheduler.php` listens to `fluent_cart/scheduler/hourly_tasks`. It invokes due-subscription processing and overdue-invoice processing.

`RenewalService::createRenewalOrders()` checks the parent order/mode and order item, takes an invoice-creation lock, and checks for unresolved invoices before creating another. The invoice captures its due date from the subscription's current `next_billing_date`.

- Manual invoices follow the customer-payment path.
- System invoices initially wait in `payment_scheduled` for due-date charging, rather than immediately sending a pay-now request.
- `SystemChargeService` schedules and executes charges, reconciles processing results, and handles retry/fallback state. It rechecks gateway capability before calling `chargeRenewal()` or `reconcileRenewalCharge()`.
- A paid existing invoice goes through `StatusHelper::syncOrderStatuses()` and the `fluent_cart/renewal_paid` listener in `StoreManagedRenewal/RenewalModule.php`.

Stripe's current local renewal-charge key is `fct_system_charge_{invoice_uuid}_{wire_amount}_{saved_method_token}`. It remains stable when only the scheduler attempt changes; changing the amount or token changes the key. This improves same-request replay across attempts but does not remove Stripe's key-retention, cached-result, or parameter-matching constraints. See [the current Stripe system-charge contract](./FREE-GATEWAY-MAP.md#34-charging-a-saved-card-with-nobody-present-system--yes).

`RenewalService::handleRenewalPaid()` skips invoices already marked `renewal_processed`. It computes the next date from the invoice due date when paid early/on time; for late payment it uses current payment-processing time. It syncs subscription state, clears cancellation/skip state, and marks the invoice processed. `bill_count` is derived from transactions through `syncSubscriptionStates()`, not simply incremented on every callback.

Overdue processing moves eligible subscriptions to `past_due` and then `expired` according to the shared per-interval grace period. Vendor-managed resync and store-managed invoice processing must not both own the same billing schedule.

## Renewal events and effects

| Path | Event/bookkeeping contract |
|---|---|
| New vendor renewal via `SubscriptionService::recordRenewalPayment()` | Creates an already-paid renewal order and dispatches `SubscriptionRenewed`. There is normally no pending-to-paid transition and therefore no `renewal_paid` hook. |
| Adoption of an existing pending/scheduled invoice by that service | Delegates to `recordManualRenewal()`, which runs status sync and can emit `renewal_paid`. |
| Store-billed invoice paid | `StatusHelper` claims the order's paid transition; `renewal_paid` invokes `RenewalService::handleRenewalPaid()` and system-charge cleanup. |
| Automatic reactivation/conversion through `recordManualRenewal()` | Despite its name, this method also handles automatic subscriptions; it dispatches `SubscriptionRenewed` itself for a positive payment when the subscription does not use the renewal engine. |
| Store-billed final installment | State sync handles end-of-term. `handleRenewalPaid()` returns at completed status before its normal `SubscriptionRenewed` dispatch. |

`fluent_cart/renewal_paid` is not a universal “any subscription payment happened” notification. Extensions should use the domain events relevant to their purpose, including the completion path when final installments matter.

Concrete downstream connections:

| Effect | Source and trigger |
|---|---|
| Customer statistics | `app/Listeners/Subscription/SubscriptionRenewed.php` recounts statistics. `SubscriptionRenewed::beforeDispatch()` also generates the renewal receipt number. |
| Email | `app/Services/Email/EmailNotificationMailer.php` listens to `order_paid`, `subscription_renewed`, `subscription_renewal_failed`, `subscription_canceled`, and `order_refunded`, among other events. Actual delivery depends on configured notifications and dispatch success. |
| License renewal | Pro `app/Modules/Licensing/Hooks/Handlers/LicenseGenerationHandler.php` binds `subscription_renewed` to `maybeExtendOnRenewal()`. |
| License expiry/completion/reactivation | The same Pro handler binds subscription expiry hooks, `payments/subscription_completed`, and `subscription_reactivated` to distinct operations. License behavior is not determined by order payment status alone. |
| Download/access eligibility | `app/Models/Subscription.php::hasAccessValidity()` and `getDownloads()` determine validity/access data; a new transaction alone does not describe the full access decision. |
| Refund totals/items/statistics | `app/Events/Order/OrderRefund.php` and `app/Listeners/Order/OrderRefunded.php` recompute refund effects, call `syncOrderAfterRefund()` / `updateRefundedItems()`, and recount customer statistics. Item/stock handling follows the refund item path; there is no unconditional `UpdateStock` event listener. |

These are the named integration points, not a guarantee that every extension or notification runs on every path.

## Reactivation

Reactivation, resume, and payment-method update are different operations. `Subscription::canReactivate()` currently requires Pro, rejects upgraded-away subscriptions and non-positive recurring amounts, and permits eligible canceled/failing/expired/expiring/past-due states. Paused subscriptions use resume. The `fluent_cart/subscription/can_reactivate` filter can further affect the result.

### Admin local path

`app/Modules/Subscriptions/Http/Controllers/SubscriptionController.php::reactivateSubscription()` accepts only subscriptions using the renewal engine and calls `SubscriptionService::reactivateSubscriptionLocally()`.

The service rechecks eligibility under a row lock, voids eligible pending/scheduled renewal orders and their pending transactions, advances overdue or missing billing dates, sets active status, and clears `canceled_at`. It emits status/active hooks, dispatches `SubscriptionReactivated` for canceled/expired prior status, and emits `fluent_cart/subscription/reactivated_locally`. It does not collect a payment itself.

### Customer path

Pro `app/Hooks/Handlers/SubscriptionRenewalHandler.php` handles `?fluent-cart=reactivate-subscription&subscription_hash=…`.

1. Resolve the logged-in customer and subscription, check eligibility, and verify ownership. The hash alone is not authorization.
2. If `shouldSubscriptionActiveLocally()` is true (store-billed with a future billing date), call the same local service and return to the dashboard.
3. Otherwise prepare the reactivation checkout. The handler computes pricing/trial credit and prepares a cart; it does not universally charge immediately at link-open time.
4. `handleSubscriptionReactivationOrderCreated()` binds the existing subscription to the renewal order/transactions, removes the checkout-created duplicate subscription row, and stores reactivation configuration.
5. The selected gateway's payment/confirmation/activation path establishes the new payment/vendor state. `handleSubscriptionRenewalCartCompleted()` checks changed vendor/payment references and attempts old-subscription cancellation; gateway-specific activation paths also participate.

Checkout ownership is checked again through `validateReactivationCheckoutOwnership()`. Do not implement reactivation by calling the base gateway module's `reactivateSubscription()` stub or by directly flipping a status.

## Switching gateways and updating a saved method

`Subscription::canSwitchPaymentMethod()` rejects store-billed subscriptions, requires switch configuration, and allows active/trialing/paused status. The switch moves an automatic subscription to another vendor billing schedule; allowing that for a store-billed subscription would risk two billing owners.

The gateway's `switch_payment_method` entry is keyed configuration with `supported_gateways`, not a flat capability. `Subscription::switchablePaymentMethods()` reads it; `gateway->has('switch_payment_method')` does not. Stripe and PayPal currently list Stripe and PayPal as destinations.

| Destination | Actual flow |
|---|---|
| Stripe | `CustomerSubscriptionController::switchPaymentMethod()` → `StripeSubscriptions::switchPaymentMethod()` → `SwitchCustomerMethod::switchPayMethod()`. It verifies/prepares the customer method, creates a replacement Stripe subscription, updates vendor/payment metadata, records old subscription details, and requests old-vendor cancellation. |
| PayPal | Customer plan preparation → SDK approval → `CustomerSubscriptionController::confirmSubscriptionSwitch()` → `PayPalSubscriptions::confirmSubscriptionSwitch()` → `SubscriptionManager`. PayPal exposes `getOrCreateNewPlan()` / `confirmSubscriptionSwitch()` wrappers rather than overriding the base `switchPaymentMethod()` method. |

Creating replacement vendor state and canceling old vendor state are separate remote operations. Inspect their outcomes and logs; do not assume an atomic cross-vendor transaction.

`canUpdatePaymentMethod()` instead checks `card_update` and eligible status. Stripe's `cardUpdate()` delegates to `UpdateCustomerPaymentMethod`; PayPal uses its own preparation/confirmation handling. A store-billed subscription may update a saved method without switching to vendor-managed billing.

## Cancellation, pause, and resume

Use the subscription model/service lifecycle entry points after authorization:

- `cancelRemoteSubscription($args)` handles the local subscription and, when present/supported, calls the vendor module's `cancel($vendorSubscriptionId, $args)`.
- `pauseSubscription($reason)` / `resumeSubscription($reason)` delegate to `SubscriptionService`, with store-billed behavior and gateway capability/implementation checks.
- `reSyncFromRemote()` delegates to the concrete module's `reSyncSubscriptionFromRemote()`; it can return `WP_Error` when unavailable.

The abstract module contains throwing stubs for similarly named methods. `has('subscriptions')` and `method_exists()` do not establish that cancellation, pause, resume, fetching, or switching works through every base method.

## Refunds and failed payments

Refund processing can succeed locally while the vendor refund fails. The service returns amount-validation errors at the top level, but carries gateway errors inside `vendor_refund_id`; the controller reports local and remote results separately. Optional subscription cancellation has its own result.

Stripe's `invoice.payment_failed` route dispatches `SubscriptionRenewalFailed` with a per-invoice notification claim. PayPal has its own resync-retry mechanism for unresolved renewal processing; each queued attempt uses the corresponding 1h/6h/24h delay. Failure notification, reconciliation, payment retry, and subscription expiry are different paths.
