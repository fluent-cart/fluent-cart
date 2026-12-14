# FluentCart Order Placement Lifecycle (Core + Pro)

## Scope
This document traces the full lifecycle of order placement and post-placement processing across:

- Core plugin: `fluent-cart`
- Pro plugin: `fluent-cart-pro`

It covers:

- Checkout data mutation and validation
- Draft order creation and finalization
- Gateway handoff and payment confirmation
- Status synchronization and async completion hooks
- Refund, failure, cancellation, deletion paths
- Pro-specific upgrade/reactivation lifecycle connections

## Core architecture map

- Entry points:
  - REST/Admin-ish: `app/Http/Controllers/CheckoutController.php` -> `CheckoutApi::placeOrder()`
  - Frontend AJAX: `app/Hooks/Cart/WebCheckoutHandler.php` -> `CheckoutApi::placeOrder()`
- Main orchestrator: `api/Checkout/CheckoutApi.php`
- Draft persistence: `app/Helpers/CheckoutProcessor.php`
- Status convergence and success actions: `app/Helpers/StatusHelper.php`
- Event system: `app/Events/*` via `app/Events/EventDispatcher.php`
- Gateway registry and IPN routing: `app/Hooks/Handlers/GlobalPaymentHandler.php`
- Async post-paid completion: `app/Events/Order/OrderPaid.php` + `app/Hooks/actions.php`

## Mermaid lifecycle chart

```mermaid
flowchart TD
    A["Customer clicks Place Order"] --> B{"Entry"}
    B -->|"REST"| B1["CheckoutController -> CheckoutApi::placeOrder"]
    B -->|"AJAX"| B2["WebCheckoutHandler::handlePlaceOrderAjax -> CheckoutApi::placeOrder"]

    B1 --> C["Rate limit + load cart + revalidate coupons"]
    B2 --> C
    C --> D{"Cart valid and not completed?"}
    D -->|"No"| D1["Fail response"]
    D -->|"Yes"| E["Pre-validation filter: fluent_cart/checkout/validate_before_process"]
    E --> F["Field + shipping + terms validation"]
    F --> G["Validation filter: fluent_cart/checkout/validate_data"]
    G --> H["Validate products + payment method"]
    H --> I["CheckoutProcessor::createDraftOrder"]

    I --> I1["Persist order(on_hold), items, optional subscription, pending charge transaction"]
    I1 --> I2["Run cart dynamic hooks: __after_draft_created_actions__"]
    I2 --> J["Hook: fluent_cart/checkout/prepare_other_data"]
    J --> K["CheckoutApi::finalizeOrder"]
    K --> K1["Insert addresses + UTM/meta"]
    K1 --> K2["Dispatch OrderCreated -> fluent_cart/order_created"]
    K2 --> L["Gateway makePaymentFromPaymentInstance"]

    L --> M{"Payment path"}
    M -->|"Offline non-zero"| M1["Hook: fluent_cart/order_placed_offline"]
    M -->|"Zero total"| M2["Mark tx succeeded -> StatusHelper::syncOrderStatuses"]
    M -->|"Stripe/PayPal/Pro gateway"| M3["Return nextAction/custom flow"]

    M3 --> N{"Confirmation source"}
    N -->|"Frontend confirm AJAX"| N1["Gateway confirmation handlers"]
    N -->|"Webhook/IPN"| N2["GlobalPaymentHandler -> gateway IPN/webhook actions"]
    N -->|"Receipt redirect callback"| N3["fluent_cart/before_render_redirect_page confirmations"]

    N1 --> O["Transaction state updated"]
    N2 --> O
    N3 --> O
    M2 --> O

    O --> P["StatusHelper::syncOrderStatuses"]
    P --> P1["Set payment/order/shipping states + totals"]
    P --> P2["Complete cart + hook: fluent_cart/cart_completed"]
    P --> P3["Run cart dynamic hooks: __on_success_actions__"]
    P --> P4["Dispatch OrderPaid -> fluent_cart/order_paid"]
    P --> P5["Dispatch OrderStatusUpdated -> status_changed hooks"]

    P4 --> Q["Action Scheduler enqueues fluent_cart/order_paid_async_private_handle"]
    Q --> R["Hook: fluent_cart/order_paid_done"]
    R --> S["Emails + integrations + extension actions"]

    I2 --> PR1["Pro: fluent_cart/upgraded_order_created / fluent_cart/subscription_reactivation_order_created"]
    P3 --> PR2["Pro: fluent_cart/upgrade_plan_completed / fluent_cart/subscription_renewal_cart_completed"]
    PR2 --> PR3["Pro: fluent_cart/order/upgraded"]

    O --> X{"Exception flow"}
    X -->|"Payment failed"| X1["Dispatch OrderPaymentFailed -> fluent_cart/order_payment_failed"]
    X -->|"Refund"| X2["Dispatch OrderRefund -> order_refunded/full/partial"]
    X -->|"Delete/cancel"| X3["OrderDeleted / RenewalOrderDeleted / OrderCanceled"]
```

## Phase-by-phase lifecycle

### 1) Checkout data mutation before placement
Before place-order, checkout payload keeps changing through front-end route handlers.

Main hook points:

- `fluent_cart/checkout/before_patch_checkout_data` (shipping/tax modules recalc)
- `fluent_cart/checkout/after_patch_checkout_data_fragments`
- `fluent_cart/checkout/form_data_changed`
- `fluent_cart/checkout/shipping_data_changed`
- `fluent_cart/checkout/cart_amount_updated`
- `fluent_cart/checkout/checkout_data_changed`

Key files:

- `app/Hooks/Cart/WebCheckoutHandler.php`
- `app/Modules/Shipping/ShippingModule.php`
- `app/Modules/Tax/TaxModule.php`

### 2) Place-order entry and pre-validation
`CheckoutApi::placeOrder()` does initial safety checks:

- Rate limiting (`place_order_attempt`)
- Cart existence and stage guards
- Previous order guard (blocks duplicate completion)
- Address hydration and logged-in user data merge
- Extension pre-validation via:
  - `fluent_cart/checkout/validate_before_process`

Key files:

- `api/Checkout/CheckoutApi.php`
- `app/Modules/Turnstile/TurnstileValidator.php` (hooks into pre-validation)

### 3) Data validation and payment method resolution
Core validates:

- Billing/shipping fields by checkout schema
- Country/state validity
- Terms requirement
- Shipping method availability
- Product availability, stock, subscription quantity
- Active/compatible payment method

Extension filter:

- `fluent_cart/checkout/validate_data`

Key files:

- `api/Checkout/CheckoutApi.php`
- `app/Services/OrderService.php`
- `app/Services/Payments/PaymentHelper.php`

### 4) Draft order creation (critical persistence boundary)
`CheckoutProcessor::createDraftOrder()` persists:

- `orders` row (initially `status=on_hold`, `payment_status=pending`)
- `order_items`
- `subscriptions` row when applicable
- initial pending charge transaction
- applied coupons
- cart linkage (`stage=intended`, `order_id`)

Then executes dynamic cart actions from checkout data:

- `__after_draft_created_actions__` (if actions exist and are registered)

This is where Pro injects early lifecycle logic (upgrade/reactivation setup).

Key file:

- `app/Helpers/CheckoutProcessor.php`

### 5) Finalize order + gateway handoff
`CheckoutApi::finalizeOrder()`:

- Inserts billing/shipping addresses
- Syncs customer names
- Stores UTM metadata
- Dispatches `OrderCreated` event
- Triggers stock update event
- Calls gateway `makePaymentFromPaymentInstance()`

Important hook/event:

- `fluent_cart/order_created`

Key files:

- `api/Checkout/CheckoutApi.php`
- `app/Events/Order/OrderCreated.php`

### 6) Gateway payment flows

#### A) Offline payment (`offline_payment`)
- Non-zero amount:
  - sets payment method title
  - marks cart completed
  - fires `fluent_cart/order_placed_offline`
  - returns receipt redirect URL
- Zero total:
  - marks transaction succeeded
  - calls `StatusHelper::syncOrderStatuses()`
  - may activate zero-recurring subscription

Key file:

- `app/Modules/PaymentMethods/Cod/CodHandler.php`

#### B) Stripe / PayPal (core)
- Initial checkout returns next action or custom flow.
- Confirmation happens via AJAX endpoints and/or webhook IPN pipeline.
- Webhook events are translated into `fluent_cart/payments/{gateway}/webhook_*` actions.
- Confirmation handlers update transaction, subscription state, and invoke status sync.

Key files:

- Stripe:
  - `app/Modules/PaymentMethods/StripeGateway/Stripe.php`
  - `app/Modules/PaymentMethods/StripeGateway/Confirmations.php`
  - `app/Modules/PaymentMethods/StripeGateway/Webhook/IPN.php`
- PayPal:
  - `app/Modules/PaymentMethods/PayPalGateway/PayPal.php`
  - `app/Modules/PaymentMethods/PayPalGateway/Processor.php`
  - `app/Modules/PaymentMethods/PayPalGateway/IPN.php`

#### C) Pro gateways (Mollie, Paddle, Authorize.Net)
- Registered from Pro via `fluent_cart/register_payment_methods`.
- Each gateway has its own confirm + webhook pipeline but converges into the same core status/event model.

Key files:

- Registration:
  - `fluent-cart-pro/boot/app.php`
- Mollie:
  - `fluent-cart-pro/app/Modules/PaymentMethods/MollieGateway/Confirmations.php`
  - `fluent-cart-pro/app/Modules/PaymentMethods/MollieGateway/Webhook/MollieIPN.php`
- Paddle:
  - `fluent-cart-pro/app/Modules/PaymentMethods/PaddleGateway/Confirmations.php`
  - `fluent-cart-pro/app/Modules/PaymentMethods/PaddleGateway/Webhook/IPN.php`
- Authorize.Net:
  - `fluent-cart-pro/app/Modules/PaymentMethods/AuthorizeDotNetGateway/AuthorizeDotNetHelper.php`
  - `fluent-cart-pro/app/Modules/PaymentMethods/AuthorizeDotNetGateway/Webhook/IPN.php`

### 7) Status synchronization and cart completion
`StatusHelper::syncOrderStatuses()` is the convergence point for successful charges:

- recalculates paid/refunded totals from transactions
- sets payment status (`paid`, `partially_refunded`, etc.)
- transitions order status (`processing`, auto-`completed` for digital if enabled)
- marks cart `stage=completed`
- fires `fluent_cart/cart_completed`
- runs `__on_success_actions__` cart hooks
- dispatches `OrderPaid`
- dispatches `OrderStatusUpdated` when status changes

Key file:

- `app/Helpers/StatusHelper.php`

### 8) Async post-paid completion (`order_paid_done`)
`OrderPaid` event does not directly run all heavy downstream work:

- it enqueues Action Scheduler task:
  - `fluent_cart/order_paid_async_private_handle`
- async handler validates order still paid and emits:
  - `fluent_cart/order_paid_done`

This is used by integrations/admin mail workflows to avoid race conditions and heavy inline execution.

Key files:

- `app/Events/Order/OrderPaid.php`
- `app/Hooks/actions.php`

### 9) Failure/refund/cancel/delete lifecycle

- Payment failure:
  - `OrderPaymentFailed` -> `fluent_cart/order_payment_failed`
- Refund:
  - `OrderRefund` -> `fluent_cart/order_refunded`
  - plus one of:
    - `fluent_cart/order_fully_refunded`
    - `fluent_cart/order_partially_refunded`
- Cancel:
  - `OrderCanceled` -> `fluent_cart/order_canceled`
- Delete:
  - `OrderDeleted` -> `fluent_cart/order_deleted`
  - renewal delete: `RenewalOrderDeleted` -> `fluent_cart/renewal_order_deleted`

Key files:

- `app/Events/Order/OrderPaymentFailed.php`
- `app/Events/Order/OrderRefund.php`
- `app/Events/Order/OrderCanceled.php`
- `app/Events/Order/OrderDeleted.php`
- `app/Events/Order/RenewalOrderDeleted.php`
- `app/Services/Payments/Refund.php`
- `app/Http/Controllers/OrderController.php`

## Core hook matrix (order-placement relevant)

### Checkout and pre-order hooks

| Hook | Type | Fired from | Purpose |
|---|---|---|---|
| `fluent_cart/checkout/validate_before_process` | filter | `CheckoutApi::placeOrder` | Pre-validate request before core validation |
| `fluent_cart/checkout/validate_data` | filter | `CheckoutApi::validateData` | Append/override field validation errors |
| `fluent_cart/checkout/prepare_other_data` | action | `CheckoutApi::placeOrder` | Persist extra module-specific order metadata |
| `fluent_cart/checkout/before_patch_checkout_data` | filter | `WebCheckoutHandler` | Recalculate shipping/tax and mutate fill-data |
| `fluent_cart/checkout/after_patch_checkout_data_fragments` | filter | `WebCheckoutHandler` | Customize AJAX checkout fragments |
| `fluent_cart/checkout/cart_amount_updated` | action | cart/checkout mutations | React to total changes |
| `fluent_cart/checkout/form_data_changed` | action | `WebCheckoutHandler` | React to form state changes |
| `fluent_cart/checkout/shipping_data_changed` | action | cart/checkout helpers | React to shipping selection changes |
| `fluent_cart/checkout/checkout_data_changed` | filter | `WebCheckoutHandler` | Final response mutation for checkout change endpoints |

### Order/payment/status hooks

| Hook | Type | Fired from | Notes |
|---|---|---|---|
| `fluent_cart/order_created` | action | `OrderCreated` event dispatch | Fired after finalize + order created event |
| `fluent_cart/order_placed_offline` | action | COD handler | Offline non-zero order placement |
| `fluent_cart/cart_completed` | action | `StatusHelper::syncOrderStatuses` (and some pro flows) | Cart transitioned to completed |
| `fluent_cart/order_paid` | action | `OrderPaid` event dispatch | Immediate post-paid hook |
| `fluent_cart/order_paid_done` | action | async action handler | Deferred/settled post-paid stage |
| `fluent_cart/order_payment_failed` | action | `OrderPaymentFailed` event dispatch | Payment failed lifecycle |
| `fluent_cart/order_refunded` | action | `OrderRefund::afterDispatch` | Any refund |
| `fluent_cart/order_fully_refunded` | action | `OrderRefund::afterDispatch` | Full refund only |
| `fluent_cart/order_partially_refunded` | action | `OrderRefund::afterDispatch` | Partial refund only |
| `fluent_cart/order_canceled` | action | `OrderCanceled` event dispatch | Cancellation lifecycle |
| `fluent_cart/order_deleted` | action | `OrderDeleted` event dispatch | Deletion lifecycle |
| `fluent_cart/renewal_order_deleted` | action | `RenewalOrderDeleted` event dispatch | Renewal-order-specific delete |
| `fluent_cart/order_status_changed_to_{status}` | action | `OrderStatusUpdated::afterDispatch` | Dynamic order status hook |
| `fluent_cart/order_status_changed` | action | `OrderStatusUpdated::afterDispatch` | Generic order status changed |
| `fluent_cart/payment_status_changed_to_{status}` | action | `OrderStatusUpdated::afterDispatch` | Dynamic payment status hook |
| `fluent_cart/payment_status_changed` | action | `OrderStatusUpdated::afterDispatch` | Generic payment status changed |
| `fluent_cart/shipping_status_changed_to_{status}` | action | `OrderStatusUpdated::afterDispatch` | Dynamic shipping status hook |
| `fluent_cart/shipping_status_changed` | action | `OrderStatusUpdated::afterDispatch` | Generic shipping status changed |

### Subscription hooks that intersect order lifecycle

| Hook | Type | Fired from | Notes |
|---|---|---|---|
| `fluent_cart/subscription_activated` | action | subscription activation events | First-time activation path |
| `fluent_cart/subscription_renewed` | action | `SubscriptionService` renewal record methods | Renewal child order and transaction recorded |
| `fluent_cart/subscription_eot` | action | `SubscriptionService::syncSubscriptionStates` | End-of-term transition |
| `fluent_cart/subscription_canceled` | action | cancellation event path | Manual cancellation path |
| `fluent_cart/payments/subscription_status_changed` | action | `SubscriptionService::syncSubscriptionStates` | Generic status change |
| `fluent_cart/payments/subscription_{status}` | action | `SubscriptionService::syncSubscriptionStates` | Dynamic subscription status hooks |

## Gateway webhook hook families

### Core gateway webhook families

- Stripe:
  - `fluent_cart/payments/stripe/webhook_charge_succeeded`
  - `fluent_cart/payments/stripe/webhook_charge_refunded`
  - `fluent_cart/payments/stripe/webhook_checkout_session_completed`
  - `fluent_cart/payments/stripe/webhook_customer_subscription_updated`
  - `fluent_cart/payments/stripe/webhook_customer_subscription_deleted`
- PayPal:
  - `fluent_cart/payments/paypal/webhook_payment_capture_completed`
  - `fluent_cart/payments/paypal/webhook_subscription_payment_received`
  - `fluent_cart/payments/paypal/webhook_payment_capture_refunded`
  - `fluent_cart/payments/paypal/webhook_payment_sale_refunded`
  - `fluent_cart/payments/paypal/webhook_billing_subscription_*`
  - `fluent_cart/payments/paypal/webhook_customer_dispute_*`

### Pro gateway webhook families

- Mollie:
  - `fluent_cart/payments/mollie/webhook_payment_{status}`
  - `fluent_cart/payments/mollie/webhook_subscription_payment_paid`
- Paddle:
  - `fluent_cart/payments/paddle/webhook_transaction_paid`
  - `fluent_cart/payments/paddle/webhook_subscription_payment_received`
  - `fluent_cart/payments/paddle/webhook_adjustment_created`
  - `fluent_cart/payments/paddle/webhook_adjustment_updated`
- Authorize.Net:
  - handled in gateway IPN class and mapped to core state transitions/events (`StatusHelper`, `OrderPaymentFailed`, `OrderRefund`)

## Pro-specific order lifecycle connections

### Upgrade lifecycle (`fluent-cart-pro`)

Pro injects upgrade behavior into core order lifecycle using dynamic checkout actions:

- Draft-created stage:
  - cart carries `__after_draft_created_actions__` with `fluent_cart/upgraded_order_created`
  - handler updates new order config (`upgraded_from`, etc.)
- Post-success stage:
  - cart carries `__on_success_actions__` with `fluent_cart/upgrade_plan_completed`
  - handler links old/new order + subscription state
  - fires final integration hook:
    - `fluent_cart/order/upgraded`

Key file:

- `fluent-cart-pro/app/Hooks/Handlers/UpgradeHandler.php`

### Subscription reactivation/renewal lifecycle (`fluent-cart-pro`)

Pro reactivation carts inject lifecycle hooks:

- Draft-created action:
  - `fluent_cart/subscription_reactivation_order_created`
- Post-success action:
  - `fluent_cart/subscription_renewal_cart_completed`

Used to:

- convert created order to renewal semantics
- bind transactions/subscription IDs
- optionally cancel old vendor subscription when payment method/subscription changes

Key file:

- `fluent-cart-pro/app/Hooks/Handlers/SubscriptionRenewalHandler.php`

### Pro order bump integration

- Rendering extension point:
  - core renderer exposes `fluent_cart/after_order_notes`
- Pro filter:
  - `fluent_cart/apply_order_bump`
- Success connection:
  - core may inject `fluent_cart/order_bump_succeed` into `__on_success_actions__`
  - hook logs and stores bump metadata on order

Key files:

- Core: `app/Services/Renderer/CheckoutRenderer.php`, `app/Hooks/Cart/WebCheckoutHandler.php`
- Pro: `fluent-cart-pro/app/Modules/Promotional/OrderBump/OrderBumpBoot.php`

## Downstream consumers of lifecycle hooks

### Email notifications
Mapped events include:

- `order_placed_offline`
- `order_paid`
- `order_paid_done`
- `subscription_renewed`
- `order_refunded`
- shipping status transitions

Key file:

- `app/Services/Email/EmailNotificationMailer.php`

### Integration event runner
Major trigger list includes:

- `order_paid_done`
- `order_status_changed_to_canceled`
- `order_fully_refunded`
- subscription and shipping status hooks

Key file:

- `app/Listeners/IntegrationEventListener.php`

### Pro licensing reactions
Licensing module listens to core and pro lifecycle hooks, including:

- `fluent_cart/order_paid`
- `fluent_cart/order_payment_failed`
- `fluent_cart/order_fully_refunded`
- `fluent_cart/subscription_renewed`
- `fluent_cart/order/upgraded`

Key file:

- `fluent-cart-pro/app/Modules/Licensing/Hooks/Handlers/LicenseGenerationHandler.php`

## Status timeline summary (typical successful payment)

1. Order created as `on_hold` + `payment_status=pending`
2. Charge succeeds (AJAX confirmation or webhook)
3. `StatusHelper::syncOrderStatuses()` sets:
   - `payment_status=paid`
   - `status=processing`
4. Digital auto-complete path may immediately set:
   - `status=completed`
5. `OrderPaid` dispatched (`fluent_cart/order_paid`)
6. Async completion hook runs (`fluent_cart/order_paid_done`)

## Key implementation files index

- Core checkout and order creation:
  - `api/Checkout/CheckoutApi.php`
  - `app/Helpers/CheckoutProcessor.php`
  - `app/Helpers/StatusHelper.php`
- Core events:
  - `app/Events/EventDispatcher.php`
  - `app/Events/Order/*.php`
  - `app/Events/Subscription/*.php`
- Core gateways:
  - `app/Modules/PaymentMethods/StripeGateway/*`
  - `app/Modules/PaymentMethods/PayPalGateway/*`
  - `app/Modules/PaymentMethods/Cod/*`
- Core lifecycle wiring:
  - `app/Hooks/actions.php`
  - `app/Hooks/Handlers/GlobalPaymentHandler.php`
  - `app/Hooks/Cart/WebCheckoutHandler.php`
  - `app/Hooks/Handlers/ShortCodes/ReceiptHandler.php`
- Pro lifecycle wiring:
  - `fluent-cart-pro/boot/app.php`
  - `fluent-cart-pro/app/Hooks/actions.php`
  - `fluent-cart-pro/app/Hooks/Handlers/UpgradeHandler.php`
  - `fluent-cart-pro/app/Hooks/Handlers/SubscriptionRenewalHandler.php`
  - `fluent-cart-pro/app/Modules/Promotional/OrderBump/OrderBumpBoot.php`
  - `fluent-cart-pro/app/Modules/PaymentMethods/*`

