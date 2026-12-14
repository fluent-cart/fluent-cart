# Manual renewal, reactivation, and IPN paths

This guide follows the payment entry point through confirmation and subscription bookkeeping. Read it alongside the [lifecycle guide](./SUBSCRIPTION-LIFECYCLE.md) and the [free](./FREE-GATEWAY-MAP.md) and [Pro](./PRO-GATEWAY-MAP.md) maps.

Source basis: core `e96fb86b7` plus the local Stripe renewal-key change, Pro `f803c78c`, and sibling addon source, reviewed 2026-09-10. Core paths below are relative to `fluent-cart/`; Pro/addon paths name their plugin. These are source traces, not live transaction tests.

## Choose the path by billing ownership and order identity

| Scenario | What already exists | What collects money | Confirmation target |
|---|---|---|---|
| Manual invoice renewal | Renewal order, linked subscription, local charge transaction | Customer pays the invoice through a one-time gateway checkout | Existing renewal order/transaction |
| System invoice renewal | Renewal order waiting for due-date charge | Core system-charge service submits a saved-token payment | Existing renewal order/transaction |
| Automatic vendor renewal | Vendor subscription schedule; a local renewal order may not exist yet | Vendor bills on its schedule | Resolve subscription and record/backfill the vendor payment |
| Local reactivation | Eligible store-billed subscription | No immediate charge in the local service | Existing subscription state and unpaid-invoice cleanup |
| Reactivation checkout | Existing subscription plus a new reactivation cart/renewal order | Customer approves the selected gateway flow | Existing subscription bound to the reactivation order; replacement vendor state where applicable |

An order with `type = renewal` is not proof that a vendor subscription-cycle webhook should confirm it. Likewise, the method name `recordManualRenewal()` does not prove `collection_method = manual`.

## Manual renewal: invoice to payment

1. **Create the invoice.** `StoreManagedRenewal/Services/RenewalScheduler::handle()` runs due-subscription processing. `RenewalService::createRenewalOrders()` creates a renewal order under the original `parent_id`, stores `due_date`, and creates its transaction. Its lock and unresolved-invoice check avoid routinely generating another open invoice for the same subscription. `fluent_cart/renewal_created` is an invoice-creation notification, not a paid notification.
2. **Build the pay link.** `Services/Payments/PaymentHelper::getCustomPaymentLink($order->uuid)` produces `?fluent-cart=custom_checkout&order_hash=…`. This identifies the invoice order, not the subscription UUID used for reactivation.
3. **Open custom checkout.** `Hooks/Handlers/CustomCheckout/CustomCheckout::handleCustomCheckoutRedirect()` resolves the order and rejects missing, already-paid/completed, or no-due orders. It creates an instant cart with `order_id` pointing to that order, locks checkout data, disables coupons, and carries stored discounts, fees, shipping, and the renewal due date.
4. **Preserve renewal pricing.** `CustomCheckout::buildOneTimeCartItems()` uses stored order-item prices rather than current catalog prices. For renewal invoices it clears `trial_days`; paying an invoice must not accidentally get the product's initial free-trial price again.
5. **Submit checkout.** `api/Checkout/CheckoutApi::placeOrder()` reads the cart's prior order, checks retryable state, validates checkout, and passes the prior order to draft-order processing. `finalizeOrder()` constructs `PaymentInstance` and calls the selected gateway. Checkout rechecks state; opening a link is not a reservation that the invoice stays unpaid.
6. **Resolve the subscription.** `PaymentInstance::setupData()` selects the latest charge transaction for this order. For `ORDER_TYPE_RENEWAL`, it resolves the subscription using the order's original `parent_id` rather than creating a new subscription for the invoice.
7. **Select the gateway route.** For store-billed manual/system subscriptions, gateways with subscription branching check `shouldChargeSubscriptionAsOneTime()` before vendor-subscription creation/conversion. MercadoPago and COD use core manual-conversion plumbing and one-time/offline handling. A gateway must actually support the chosen payment path; bKash explicitly rejects subscription payment instances.
8. **Confirm the payment.** Browser confirmation or a normal payment webhook verifies the charge and updates the existing transaction. The confirmation path below ultimately invokes `StatusHelper::syncOrderStatuses()`.
9. **Advance the subscription.** The paid transition emits `fluent_cart/renewal_paid`. `RenewalModule` calls `RenewalService::handleRenewalPaid()`; system-charge cleanup cancels queued work. The service updates state/dates and marks `renewal_processed`. Early/on-time payment advances from the invoice due date; late payment advances from processing time. Final-installment completion has its own end-of-term path.

The payment entry may also receive an unstamped manual subscription while the store is gateway-managed. Stripe, PayPal, and Pro gateways have explicit conversion branches in that case. Check the subscription's management stamp and store mode before describing any `manual` row as guaranteed to stay on a one-time path.

## How an existing renewal invoice is confirmed

The browser and webhook paths are alternatives that may both arrive. Their shared local transaction/order identity matters more than arrival order. This table names entry points and bookkeeping; it does not claim every gateway has identical concurrency protection.

| Gateway | Payment confirmation / IPN route | Existing-renewal bookkeeping |
|---|---|---|
| Stripe | AJAX/onsite redirect/hosted return, or `charge.succeeded` / `checkout.session.completed` → `Confirmations::confirmPaymentSuccessByCharge()` | Renewal branch resolves `transaction.subscription_id`, then calls `SubscriptionService::recordManualRenewal()`, which runs status sync. Applies to an existing system-charge invoice too. |
| PayPal | `confirmPayPalSinglePayment()` or `PAYMENT.CAPTURE.COMPLETED` → `IPN::processChargeCaptured()` → `Processor::confirmPaymentSuccessByCharge()` | Updates the transaction and calls status sync. Its old comment saying renewals never reach this method does not describe the current store-billed one-time route. |
| Mollie | Hosted return / redirect hook / payment-paid webhook → `Confirmations::confirmPaymentSuccessByCharge()` | Store-billed renewal without vendor subscription data returns through status sync. When vendor subscription data exists, the renewal branch can call `recordManualRenewal()`. |
| Authorize.Net | Synchronous capture response, with capture webhook as another confirmation path | Processor/helper runs status sync; there is no gateway-local `recordManualRenewal()` call. |
| Paddle Billing | AJAX confirmation or one-time transaction-paid/completed handling → `Confirmations` | Renewal confirmation calls `recordManualRenewal()`. A transaction with a vendor `subscription_id` instead has the vendor-renewal routing described below. |
| Flutterwave | Browser confirmation or `charge.completed` → confirmation class | With subscription data and a renewal order, calls `recordManualRenewal()`; otherwise finishes through status sync. The subscription-data builder skips attaching a remote schedule for store-billed subscriptions. |
| Paystack | Browser confirmation or `charge.success` → `PaystackConfirmations` | Store-billed renewal returns through status sync; its other renewal branch uses `recordManualRenewal()`. |
| Razorpay | Browser capture confirmation or `payment.captured` → `RazorpayConfirmations` | Existing renewal/subscription branch calls `recordManualRenewal()`. |
| MercadoPago | Browser confirmation or approved payment webhook → `MercadoPagoConfirmations` | One-time confirmation runs status sync; no live vendor-subscription module. |
| SSLCommerz | Validated return or IPN → its confirmation/webhook class | Guarded transaction update followed by status sync; core owns renewal bookkeeping. |
| Airwallex addon | Payment-intent confirmation / `payment_intent.succeeded` | Store-billed guard skips vendor-subscription creation; payment confirmation/status sync owns the invoice. |
| Square | Payment-source processing / `payment.updated` → `SquareConfirmations` | Store-billed branch confirms the payment without creating a vendor billing schedule; status sync handles the invoice. |
| COD | Offline checkout followed by a later paid action | No remote IPN. Existing-invoice paid transition enters core renewal bookkeeping. |

Sources: core `PaymentMethods/{StripeGateway,PayPalGateway,Cod}`, Pro `PaymentMethods/{MollieGateway,AuthorizeDotNetGateway,PaddleGateway}`, and the respective addons' `includes/Confirmations` / `includes/Webhook` classes named in their maps.

## Reactivation: a separate checkout or local operation

The reactivation URL uses `?fluent-cart=reactivate-subscription&subscription_hash=…`. Pro's `Hooks/Handlers/SubscriptionRenewalHandler` owns this customer entry point. Core `Subscription::canReactivate()` checks Pro availability and eligible state; the handler additionally verifies customer ownership.

| Entry | Result |
|---|---|
| Admin reactivate endpoint | Only store-billed subscriptions; calls `SubscriptionService::reactivateSubscriptionLocally()` after binding/eligibility checks. |
| Customer reactivation with a future-dated store-billed subscription | `shouldSubscriptionActiveLocally()` selects the same local service; no checkout charge is collected by that service. |
| Other eligible customer reactivation | Pro builds a locked instant cart with `checkout_data.renew_data`, including the existing subscription hash, old vendor id/method, original parent order, pricing, and trial credit. |

For the checkout branch, the cart registers two explicit actions:

- Draft-created: `fluent_cart/subscription_reactivation_order_created` → `handleSubscriptionReactivationOrderCreated()`. It stores reactivation configuration, removes the temporary checkout-created subscription row, and binds renewal transactions to the original subscription.
- Cart-success: `fluent_cart/subscription_renewal_cart_completed` → `handleSubscriptionRenewalCartCompleted()`. It checks changed vendor references and attempts old-subscription cancellation; gateway-specific activation handlers also handle replacement state. This is not an atomic transaction across two vendors.

`validateReactivationCheckoutOwnership()` rechecks ownership before checkout processing. Neither a subscription hash nor eligibility alone replaces that authorization.

### Confirmation after reactivation checkout

- **Still store-billed:** the selected gateway takes the one-time route above. Confirmation pays the linked renewal invoice, and core advances its schedule. Do not create an automatic vendor subscription alongside that schedule.
- **Automatic/replacement schedule:** the gateway creates or confirms vendor subscription state. The first reactivation payment may still be recorded through `recordManualRenewal()` because the local order is a renewal order. Later vendor cycles use the vendor IPN/resync route below.
- **Deferred first collection/setup:** approval or saved-method setup is not payment settlement. For example, PayPal `Processor::activateSubscription()` calls `recordManualRenewal()` only when the renewal transaction succeeded; otherwise it updates subscription data and emits `fluent_cart/renewal/payment_scheduled`. Stripe `Confirmations::confirmSetupIntent()` also has a renewal-scheduled branch. Neither should be documented as “the invoice is paid” merely because setup/activation succeeded.
- **Local reactivation:** no remote payment confirmation is expected. The local service performs state/date changes and invoice cleanup, then emits lifecycle hooks/events; see the [local path](./SUBSCRIPTION-LIFECYCLE.md#admin-local-path).

## Automatic renewal via IPN or resync

These paths represent a vendor billing its schedule. They normally record/backfill a renewal rather than charge again.

| Gateway | Event or trigger | Recording path |
|---|---|---|
| Stripe | `invoice.paid` with `billing_reason = subscription_cycle` | Inline `Webhook::processAndInsertOrderByEvent()` → `processSubscriptionRenewal()` → `recordRenewalPayment()`. |
| PayPal | `PAYMENT.SALE.COMPLETED` carrying `billing_agreement_id` | `processPaypalWebhookEvents()` → `processRecurringPaymentReceived()` → direct recording and/or resync recovery. Without a billing agreement, sale handling is routed to the non-recurring charge path. |
| Mollie | Payment webhook with `subscriptionId` | Subscription-payment handler → `reSyncFromRemote()` → `MollieSubscriptions` records missing payments. |
| Authorize.Net | Capture details contain a subscription node | `handleSubscriptionPayment()` → resync → `AuthorizeDotNetSubscriptions` records missing payments. |
| Paddle Billing | `transaction.completed` with `subscription_id` | Rewritten to subscription-payment event → `handleSubscriptionPaymentReceived()` → resync. |
| Flutterwave | `charge.completed` recurring branch | `processSubscriptionRecurringPayment()` → direct recording. |
| Paystack | Successful, paid `invoice.update` | Eligible subscription → resync → recording. Local canceled/completed/expired states are rejected by this handler. |
| Razorpay | `invoice.paid` | `handleInvoicePaid()` → resync → recording. |
| Airwallex addon | `invoice.payment.paid` | Resolve paid billing transaction → direct recording; unresolved local/billing state can defer with 409. |
| Square | Invoice-payment/subscription-update handlers | Resync → recording in `SquareSubscriptions`. |
| Paddle Classic | Daily scheduled batch or explicit resync | `ClassicResync` records legacy payments; this addon does not depend on Classic webhook delivery to FluentCart. |

`SubscriptionService::recordRenewalPayment()` normally creates an already-paid renewal order and dispatches `SubscriptionRenewed`, not `renewal_paid`. If it adopts an existing pending/scheduled invoice, it delegates to `recordManualRenewal()` and takes the status-sync path. See the [event contract](./SUBSCRIPTION-LIFECYCLE.md#renewal-events-and-effects) before binding extension behavior.

## IPN processing beyond successful renewal

Core's common URL is `?fluent-cart=fct_payment_listener_ipn&method=<slug>`. `GlobalPaymentHandler::initIpnListener()` resolves the gateway and calls `handleIPN()`, catching thrown failures and responding with HTTP 500. Some gateways also have independent entry points: Authorize.Net verifies incoming POST webhooks during boot; browser return/AJAX endpoints are separate from this dispatcher.

### Verification, dispatch, and response are separate stages

- Stripe `IPN::verifyAndProcess()` checks an accepted event list, re-fetches the event through the Stripe API using event mode, resolves local state through `Webhook`, then dispatches the event-specific action where applicable. Setup success and subscription-cycle invoice payment are handled upstream of the normal action dispatch.
- Stripe returns 200 for unaccepted events and for events resolving to no order, and 400 for event-fetch errors. A 200 therefore does not prove a renewal was recorded. Its webhook setup instructions advertise some events, such as `charge.refund.updated`, that are absent from the current accepted list; setup instructions are not the authoritative handler map.
- PayPal `IPN::handleWebhookRequest()` normally verifies the configured webhook signature before invoking `fluent_cart/paypal_webhook_received` and event dispatch. Explicit site filters can bypass verification. Verification errors return 400; a recorded recurring-processing error returns 500; otherwise it returns 200.
- Remote verification does not replace local order/transaction/subscription binding, amount checks, or state-transition checks. Those are implemented per handler; do not infer them from the dispatcher alone.

### Other events that affect subscription/payment state

| Event family | Meaning and source |
|---|---|
| Setup success | Stripe `setup_intent.succeeded` can recover saved-method setup when the browser confirmation is missing. This is not a paid invoice event. |
| Renewal failure | Stripe `invoice.payment_failed` → `handleInvoicePaymentFailed()` → `SubscriptionRenewalFailed`, with a per-invoice notification claim. This does not itself submit a replacement charge. |
| Subscription state change | Stripe updated/deleted → resync; PayPal canceled/expired/suspended/reactivated → corresponding handlers; other gateway maps identify their supported state events. |
| Refund | Stripe `charge.refunded`; PayPal `PAYMENT.CAPTURE.REFUNDED` / `PAYMENT.SALE.REFUNDED`; addon-specific refund events. These record money returned rather than a renewal. See the refund guides. |
| Dispute | Stripe dispute created/closed and PayPal dispute created/updated/resolved have dedicated handlers. They are not subscription-cycle payment confirmations. |
| Missing delivery | Admin `Subscription::reSyncFromRemote()` invokes concrete remote reconciliation where supported. PayPal also schedules resync retries for retryable renewal-processing errors; this differs from asking the vendor to charge again. |

When tracing a stuck invoice, identify the exact order UUID, transaction vendor id, subscription vendor id, collection method, event type, verification result, handler response, and final local state. A checkout redirect, subscription activation, webhook HTTP 200, and settled payment are different observations.
