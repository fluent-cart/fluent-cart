# Pro Plugin Gateway Map

How money moves through the three payment gateways shipped in **fluent-cart-pro**: Mollie, Authorize.Net and Paddle. Same format as the free map — plain English first, exact class/method/line underneath.

Scope: pro plugin, branch `development`. Paths are relative to `fluent-cart-pro/app/Modules/PaymentMethods/` unless stated otherwise; free-core paths are prefixed `fluent-cart/`. Companion docs: [`FREE-GATEWAY-MAP.md`](./FREE-GATEWAY-MAP.md) (Stripe, PayPal, COD, Airwallex, and the shared "who bills a renewal" machinery).

Updated by source review on 2026-09-10 against core `e96fb86b7` and Pro `f803c78c`. Source symbols are authoritative; line references retained from earlier notes may drift. This documents local implementation, not successful live transactions. See [shared lifecycle and effects](./SUBSCRIPTION-LIFECYCLE.md).

**Paddle section reverified on 2026-09-12:** §5 and the Paddle entries in §1–2 were checked against core `e08d7ceb2` and Pro `3435420c`. This newer verification does not refresh the Mollie, Authorize.Net, or sibling-addon sections. It describes current code paths, not an implementation correctness approval or a live Paddle API test.

For manual invoice payment, reactivation, and browser/IPN confirmation across gateways, see [RENEWAL-CONFIRMATION-PATHS.md](./RENEWAL-CONFIRMATION-PATHS.md).

**Contents**

1. [The one fact that shapes all three](#1-the-one-fact-that-shapes-all-three)
2. [Registration and capabilities](#2-registration-and-capabilities)
3. [Mollie](#3-mollie)
4. [Authorize.Net](#4-authorizenet)
5. [Paddle](#5-paddle)
6. [Reactivation, switching, and effects](#6-reactivation-switching-and-effects)
7. [Source basis](#7-source-basis)

---

## 1. The one fact that shapes all three

> **Plain English.** Stripe and PayPal record a renewal the moment the webhook arrives. The three pro gateways never do. Every one of them answers a renewal webhook the same way: *go ask the gateway what really happened* — a full resync — and let the resync backfill whatever payment it finds. There is not a single direct `recordRenewalPayment()` call in any pro webhook handler.

| Gateway | Renewal webhook | What the handler does |
|---|---|---|
| Mollie | `payments/{id}` webhook whose payload carries `subscriptionId` | `reSyncFromRemote()` at `MollieGateway/Webhook/MollieIPN.php:212` (failure path `:260`) |
| Authorize.Net | capture webhook whose transaction detail shows a `subscription` node | `reSyncFromRemote()` at `AuthorizeDotNetGateway/Webhook/IPN.php:385` (four more sites `:469`, `:494`, `:519`, `:544`) |
| Paddle | `transaction.completed` carrying `subscription_id` | `reSyncFromRemote()` at `PaddleGateway/Webhook/IPN.php:366` (also `:494` on `subscription.updated`) |

`recordRenewalPayment()` is reached only *inside* each resync: `MollieSubscriptions.php:117`, `AuthorizeDotNetSubscriptions.php:212`, `PaddleSubscriptions.php:171`.

Second shared fact: **none of the three declares `system_subscription`** and none overrides `chargeRenewal()` / `reconcileRenewalCharge()` (repo-wide grep, zero hits). The free core's system auto-charge engine can therefore never pick them — a store-managed subscription on any pro gateway is always `manual`.

---

## 2. Registration and capabilities

All three register on the free core's `fluent_cart/register_payment_methods` action (fired at `fluent-cart/app/Hooks/Handlers/GlobalPaymentHandler.php:36`), from one place — `fluent-cart-pro/boot/app.php:88-92`:

```php
\FluentCartPro\App\Modules\PaymentMethods\PaddleGateway\Paddle::register();            // :89
\FluentCartPro\App\Modules\PaymentMethods\MollieGateway\Mollie::register();            // :90
\FluentCartPro\App\Modules\PaymentMethods\AuthorizeDotNetGateway\AuthorizeDotNet::register(); // :91
```

Each `register()` calls `fluent_cart_api()->registerCustomPaymentMethod()` (`fluent-cart/api/FluentCartGeneralApi.php:96` → `GatewayManager::register()` → `boot()`).

| Capability | Mollie | Authorize.Net | Paddle |
|---|---|---|---|
| One-off payment | Yes | Yes | Yes |
| Refund | Yes | Yes | Yes |
| Webhooks | Yes | Yes | Yes |
| `subscriptions` | Yes | Yes | Yes |
| `system_subscription` | **No** | **No** | **No** |
| `manual_subscription` | Yes | Yes | Yes |
| `upgrade_plan` | Yes | — | Yes |
| `custom_payment` | — | Yes | Yes |
| `card_update` | — | — | Yes |
| `resume_subscription` | — | — | Yes |

Sources: `MollieGateway/Mollie.php:25-32`, `AuthorizeDotNetGateway/AuthorizeDotNet.php:15-22`, `PaddleGateway/Paddle.php:30-40`.

Trivia: all three both *declare* `'subscriptions'` in the array and pass a subscription module to the parent constructor (`Mollie.php:36`, `AuthorizeDotNet.php:32`, `Paddle.php:42-47`), so the auto-append at `fluent-cart/.../Core/AbstractPaymentGateway.php:37-39` duplicates the entry. Harmless — `has()` is an `in_array`.

---

## 3. Mollie

### 3.0 Renewal and reactivation

- **Billing modes:** Automatic and manual renewal; no core system-charge implementation.
- **Confirmation:** Automatic: Mollie payment webhook carrying `subscriptionId` → subscription-payment handler → resync → `recordRenewalPayment()`. Manual invoice: hosted return/payment webhook → `Confirmations` → core status sync when no vendor subscription data is present.
- **Reactivation:** Pro reactivation checkout can establish a replacement schedule after payment/mandate setup. `handleSubscriptionCreation()` requires automatic collection; eligible store-billed subscriptions instead use the shared local/one-time path.
- **Exception:** `recordManualRenewal()` is also used when renewal confirmation has vendor subscription data. Do not identify collection ownership from that method name alone.

Full flow: [manual invoice payment](./RENEWAL-CONFIRMATION-PATHS.md#manual-renewal-invoice-to-payment), [reactivation](./RENEWAL-CONFIRMATION-PATHS.md#reactivation-a-separate-checkout-or-local-operation), and [renewal IPN/resync](./RENEWAL-CONFIRMATION-PATHS.md#automatic-renewal-via-ipn-or-resync).

### 3.1 Buying something once

> **Plain English.** Mollie is hosted-checkout only: the server creates a Payment at Mollie, sends the customer to Mollie's page, and hears back three different ways — a browser return, a redirect-page render hook, and a webhook. All three converge on one confirmation method.

| Step | What happens | Where |
|---|---|---|
| Start | Non-subscription branch | `Mollie.php:120` → `:163` → `MollieProcessor::handleSinglePayment()` (`MollieProcessor.php:12`) |
| Create | `POST payments` at Mollie; `vendor_charge_id` stored; hosted `_links.checkout.href` returned | `MollieProcessor.php:175`, `:182-187`, `:190` |
| Confirm | Three routes (below) | — |
| Paid | `TRANSACTION_SUCCEEDED` + `syncOrderStatuses` | `Confirmations.php:260`, `:271`, sync `:312` |

The three confirmation routes:

| Route | Handler |
|---|---|
| Browser return `?fluent-cart=fct_mollie_return` | `Confirmations::handleHostedReturn()` `Confirmations.php:31-66` → `maybeConfirmPayment()` `:45` |
| Redirect-page render hook `fluent_cart/before_render_redirect_page` | `maybeConfirmPayment()` hooked `Confirmations.php:20`, body `:68-164` (re-fetches `payments/{id}` `:115`) |
| Webhook | `MollieIPN::verifyAndProcess()` `Webhook/MollieIPN.php:37` → `webhook_payment_{status}` dispatch `:93-99` → `handlePaymentPaid()` `:120-185` → confirm `:178` |

`confirmPaymentSuccessByCharge()` is idempotent (early return `:188`). Authorized-not-captured variant: `authorizePaymentByCharge()` `:316`, sync `:419`.

### 3.2 Subscriptions Mollie bills itself — YES

> ⚠️ **Surprising:** the remote subscription is created *after* the first payment, server-side, only once a mandate exists — and creation is raced by both the browser return and the webhook, so it sits behind a MySQL lock.

- First charge is a `sequenceType => 'first'` payment: `MollieProcessor::handleSubscription()` `:213`, created `:295`.
- Vendor subscription created post-mandate by `Confirmations::handleSubscriptionCreation()` (`Confirmations.php:457`): guarded to `collection_method === 'automatic'` (`:471`, re-checked post-lock `:499-503`), `GET_LOCK` mutex `:478-494`, payload `:577-591`. Called from `maybeConfirmPayment()` `:145` and from the webhook `MollieIPN.php:170`.
- **Renewal:** any payment webhook with `subscriptionId` is re-routed to `webhook_subscription_payment_{status}` (`MollieIPN.php:79-90`, handler registered `:30`) → `handleSubscriptionPaymentPaid()` `:187-215` → **resync at `:212`**. Failure/expired/canceled → `:217` → resync `:260`.

### 3.3 Resync — YES

`MollieSubscriptions::reSyncSubscriptionFromRemote()` (`MollieSubscriptions.php:17-143`) pulls `customers/{cust}/subscriptions/{id}` (`:34`) and its payment list (`:42`), then per remote payment: adopts an orphan zero-`vendor_charge_id` row → SUCCEEDED + sync (`:86-98`); else creates the renewal via `recordRenewalPayment()` (`:117`); else upgrades a stale non-succeeded row (`:126-130`). `settled_at` comes from Mollie's `paidAt` (`:59-60`). Nothing missing → `syncSubscriptionStates()` (`:137`).

Triggers: the generic admin `fetch` route (see free map §3.3), and the two webhook paths above. No Mollie-specific resync cron. The only scheduled task is a one-shot hourly repair, `fixSubscriptionVendorCustomerIds()` (`Mollie.php:77`, `:86-118`), which fixes `vendor_customer_id` and self-disables via the `fct_mollie_vendor_customer_id_fix_done` option.

### 3.4 System charge — NO. Manual renewal — YES

Store-billed renewal invoices route through `shouldChargeSubscriptionAsOneTime()` (`Mollie.php:130-131`) into `handleSinglePayment()` — an ordinary hosted payment.

**Do not be fooled by the two `recordManualRenewal()` calls** at `Confirmations.php:294` and `:410`. Both sit behind `if (!$subscriptionData)` guards (`:280-292`, `:396-408`) and run when vendor subscription data is available, such as a manual→automatic conversion or replacement-subscription path. A store-billed renewal without vendor subscription data returns earlier, at `:288` / `:404`, having done `syncOrderStatuses()` only, so `fluent_cart/renewal_paid` (fired by core) owns the date bookkeeping.

Conversion: `convertManualSubscription()` `Mollie.php:166-181`, invoked from the `=== 'manual'` branch `:134`, rolled back to `'manual'` on failure `:143`.

### 3.5 `collection_method` sites

| Site | Kind | Detail |
|---|---|---|
| `Mollie.php:134` | read | `=== 'manual'` → conversion branch |
| `Mollie.php:143` | **WRITE** | `'manual'` — rollback on conversion failure |
| `Mollie.php:168` | read | guard inside `convertManualSubscription()` |
| `Mollie.php:176` | **WRITE** | `'automatic'` |
| `Confirmations.php:287`, `:403` | read | `in_array(['manual','system'])` — the early-return described in §3.4 |
| `Confirmations.php:471`, `:500` | read | `!== 'automatic'` blocks vendor-sub creation (pre- and post-lock) |

### 3.6 Quirks

- `bill_times` reconciliation subtracts locally billed cycles (including simulated-trial offsets) before creating the remote schedule (`Confirmations.php:558-602`); if every cycle is already consumed it skips creation and resyncs instead (`:599`).
- Survives the webhook/redirect race a second way: reuses an existing active/pending Mollie subscription with a matching `metadata.subscription_hash` (`:604-616`).

---

## 4. Authorize.Net

### 4.0 Renewal and reactivation

- **Billing modes:** Automatic ARB and manual renewal; no core system-charge implementation.
- **Confirmation:** Automatic: capture details with a subscription node → `IPN::handleSubscriptionPayment()` → resync → recording. Manual invoice: synchronous `handleSinglePayment()` or capture webhook/helper → core status sync; no gateway-local `recordManualRenewal()` call.
- **Reactivation:** Pro reactivation checkout follows Authorize.Net payment and replacement ARB setup where automatic billing is selected. Store-billed cases use the shared local/one-time path.
- **Exception:** The five-minute pending-ARB task retries remote subscription creation, not renewal-payment resync. Capture and creation/activation of the replacement schedule are separate milestones.

Full flow: [manual invoice payment](./RENEWAL-CONFIRMATION-PATHS.md#manual-renewal-invoice-to-payment), [reactivation](./RENEWAL-CONFIRMATION-PATHS.md#reactivation-a-separate-checkout-or-local-operation), and [renewal IPN/resync](./RENEWAL-CONFIRMATION-PATHS.md#automatic-renewal-via-ipn-or-resync).

### 4.1 Buying something once

> **Plain English.** The only pro gateway that confirms synchronously — the card is charged inside the checkout request itself and the answer comes back in the same HTTP response. The webhook is a backup route, not the primary one.

| Step | What happens | Where |
|---|---|---|
| Start | `makePaymentFromPaymentInstance()` | `AuthorizeDotNet.php:73` → `:111` → `AuthorizeDotNetProcessor::handleSinglePayment()` (`AuthorizeDotNetProcessor.php:27`) |
| Create + confirm | `createTransactionRequest` (authCaptureTransaction), synchronous | request built `:53-83`, sent `:85` |
| Paid | `responseCode === '1'` → SUCCEEDED `:131`, saved `:138`, `syncOrderStatuses` `:142`; `'4'` → pending `:133`/`:144`; else failed `:135`/`:150`; responds via `wp_send_json` `:162-165` | — |
| Backup | Webhook `net.authorize.payment.{authcapture,priorAuthCapture,capture}.created` → `Webhook/IPN.php:79-82` → `handlePaymentCaptured()` `:102` → `AuthorizeDotNetHelper::markTransactionSucceeded()` `:177` (SUCCEEDED `AuthorizeDotNetHelper.php:119`, sync `:135`); already-succeeded shortcut `IPN.php:163-167` | — |

### 4.2 Subscriptions Authorize.Net bills itself — YES, starting at cycle 2

> ⚠️ **Surprising:** the first period is never billed by the subscription. Checkout charges it as a separate one-time capture, then creates an ARB subscription whose `startDate` is one interval in the future. The ARB schedule genuinely covers cycles 2..n.

- First payment: `handleFirstPayment()` (`AuthorizeDotNetProcessor.php:573`, remote call `:632`, SUCCEEDED `:674`).
- Then `ARBCreateSubscriptionRequest` at `:469` with `startDate = now + (trial_days ?: intervalDays)` (`:400-404` new, `:341-343` renewal); `totalOccurrences` from `getInitialRemoteBillTimes()` `:395` (renewal path: `getRequiredBillTimes()` `:322`). On success: vendor ids `:517-529`, `SubscriptionActivated` `:552`, sync `:554`.
- **Renewal:** a capture webhook whose `getTransactionDetailsRequest` detail shows a `subscription` node (`IPN.php:109-113`) → `handleSubscriptionPayment()` `:351` → **resync at `:385`**. The other subscription events (`expired :469`, `expiring :494`, `terminated :519`, `payment-failed :544`) all resync too; entity events dispatched from `handleSubscriptionEvent()` `:308-349`.

### 4.3 Resync — YES, and the 5-minute cron is NOT it

`AuthorizeDotNetSubscriptions::reSyncSubscriptionFromRemote()` (`AuthorizeDotNetSubscriptions.php:86-237`) pulls `ARBGetSubscriptionRequest` with `includeTransactions => true` (`:106-112`), iterates `arbTransactions` (`:135`), and backfills the same three ways as Mollie: orphan adoption `:179-187`, new renewal via `recordRenewalPayment()` `:212`, stale-row upgrade `:221-225`. `settled_at` from `submitTimeUTC` (`:155-158`). Status/next-billing update `:239-263`.

The `fluent_cart/scheduler/five_minutes_tasks` cron (`AuthorizeDotNet.php:68-70` → `processPendingArbCreations()` `AuthorizeDotNetSubscriptions.php:878-888` → `processArbRetryMarker()` `:890`) is **ARB *creation* retry only** — it calls `createAndActivateSubscriptionOnTransactionApprove()` (`:934-936`), never the resync. It exists for Authorize.Net's E00040 replication lag (constants `:24-34`: 12 attempts, 90 s minimum delay); markers set by `markForArbRetry()` `:860` and `queueArbRetryAndRespond()` (`AuthorizeDotNetProcessor.php:853`, E00040 branch `:485-487`).

### 4.4 System charge — NO. Manual renewal — YES, with a twist

Store-billed renewals route one-time via `shouldChargeSubscriptionAsOneTime()` (`AuthorizeDotNet.php:78-79`). **There is no `recordManualRenewal()` call anywhere in the Authorize.Net directory** — the only pro gateway with none. A store-billed renewal is completed purely by `syncOrderStatuses()` at `AuthorizeDotNetProcessor.php:142`, leaving all subscription bookkeeping to core's `fluent_cart/renewal_paid` listener.

Conversion: `convertManualSubscription()` `AuthorizeDotNet.php:114-129`.

### 4.5 `collection_method` sites

Only four, all in `AuthorizeDotNet.php`: `:82` read, `:91` **WRITE** `'manual'` (rollback), `:116` read, `:124` **WRITE** `'automatic'`.

### 4.6 Quirks

- **ARB transaction status is parsed from free-text**: `getTransactionStatusFromResponseText()` (`AuthorizeDotNetSubscriptions.php:150`, impl `:285-294` — `stripos` on `'approved'` / `'held'` / `'review'`). An upstream wording change silently flips renewals to FAILED. A separate numeric-code parser exists at `:270-282` and is used elsewhere.
- `handleSubscription()` / `handleSinglePayment()` terminate with `wp_send_json` (`AuthorizeDotNetProcessor.php:556`, `:162`) instead of returning — so the manual→automatic revert block in `makePaymentFromPaymentInstance()` (`AuthorizeDotNet.php:88-100`) is unreachable on the success path.
- The webhook is verified and processed during gateway boot on every POST (`Webhook/IPN.php:27-31`, bails without `X-ANET-Signature` `:44-47`); `AuthorizeDotNet::handleIPN()` is an explicit no-op (`:131-134`).
- `handleSubscriptionPaymentUpdated()` is a stub (`IPN.php:389-392`, "will handle this later").
- Webhook-driven activation uses a transient lock and falls back to the ARB retry marker: `maybeActivateSubscription()` `IPN.php:547-585` (fallback `:570`).

---

## 5. Paddle

### 5.0 Renewal and reactivation

- **Billing modes:** Automatic Paddle Billing and manual renewal; no core system-charge implementation.
- **Confirmation:** Automatic: `transaction.completed` with `subscription_id` → `handleSubscriptionPaymentReceived()` → resync → recording. Existing renewal checkout: `Confirmations::confirmPaymentSuccessByCharge()` → `recordManualRenewal()`.
- **Reactivation:** Pro reactivation checkout uses Paddle checkout and subscription activation events for replacement vendor state; eligible store-billed cases use local/one-time handling. The module’s direct `reactivateSubscription()` method returns unsupported.
- **Exception:** Paddle Classic IDs have different support: the compatibility addon provides read/resync but rejects Classic remote writes. See its addon summary.

Full flow: [manual invoice payment](./RENEWAL-CONFIRMATION-PATHS.md#manual-renewal-invoice-to-payment), [reactivation](./RENEWAL-CONFIRMATION-PATHS.md#reactivation-a-separate-checkout-or-local-operation), and [renewal IPN/resync](./RENEWAL-CONFIRMATION-PATHS.md#automatic-renewal-via-ipn-or-resync).

### 5.1 Buying something once

> **Plain English.** For a plain purchase, the server creates or reuses the Paddle customer, products and prices, then hands the price IDs to the JS overlay. Usually the overlay creates the payment transaction; discounted one-time orders instead get a transaction created server-side. Confirmation re-fetches the transaction before accepting a new AJAX payment confirmation.

| Step | What happens | Where |
|---|---|---|
| Start | `makePaymentFromPaymentInstance()` | `Paddle.php:250` → `:290` → `Processor::handleSinglePayment()` (`Processor.php:21`) |
| Prepare/create | Customer `Processor.php:36`; product/price preparation `:310-430`; price IDs + custom data returned by `preparePaddleOneTimeCheckoutData()` `:438-475`. Positive coupon/manual discount: create discount and server-side `POST transactions` `:498` (branch `:448-461`) | — |
| Confirm | AJAX `fluent_cart_confirm_paddle_payment` → `Confirmations::confirmPaddlePayment()` (`Confirmations.php:20-21`, `:27`), server re-fetches `transactions/{id}` `:76`; webhooks `transaction.paid` / `transaction.completed` → `IPN.php:33-34` → `handleTransactionPaid()` `:177` / `handleTransactionCompleted()` `:225` (delegates to paid `:228`) | — |
| Paid | `confirmPaymentSuccessByCharge()` `:195` — SUCCEEDED `Confirmations.php:299`, saved `:310`, sync `:354`; already-succeeded path reconciles then syncs `:234-244` | — |

The JS opens `Paddle.Checkout` with either `transactionId` or item prices/custom data (`fluent-cart-pro/resources/public/payment-methods/paddle-checkout.js:199-228`). `checkout.completed` leads to AJAX confirmation (`:334`, request `:390-395`). `Confirmations::confirmPaddlePayment()` checks the `fluentcart` nonce (`:29`), local binding (`:50`), remote binding (`:87`) and remote `paid`/`completed` status (`:92`). The already-succeeded AJAX branch (`:56-73`) resyncs an associated subscription and syncs the order without another transaction fetch. These are separate paths from the already-succeeded branch inside `confirmPaymentSuccessByCharge()`.

### 5.2 Subscriptions Paddle bills itself — YES, but FC never creates the remote sub

> **Plain English.** There is no direct `POST subscriptions` creation call in this gateway. `Processor::handleSubscriptionPayment()` (`Processor.php:100-308`) creates/reuses a customer (`:129`), product (`:160`) and recurring price (`:196`/`:216`), optionally adding an initial-payment price (`:243`). It returns prices to the overlay (`:276-300`) and stores `vendor_plan_id`, `vendor_customer_id` and an estimated next billing date (`:268-274`). New subscriptions use local status `intended`; renewal checkout preserves the existing status (`:175-177`). The subscription activation webhooks `subscription.created` / `subscription.activated` supply `vendor_subscription_id` (`IPN.php:37-38` → `handleSubscriptionActivated()` `:403`, payload `:425`, write `:441`).

New checkout includes signup fee, extra addons and order fees in the initial amount (`Processor.php:115-116`); renewal checkout resets that amount to zero and uses `getReactivationTrialDays()`, `getCurrentRenewalAmount()` and `getRequiredBillTimes()` (`:175-196`). Initial checkout passes `getInitialRemoteBillTimes()` (`:212`). The price helper uses bill count in its price identity/description; it does not send a finite-cycle limit to Paddle (`Price::getOrCreatePaddleRecurringPrice()`, `Price.php:113`).

**Renewal:** `transaction.completed` carrying `subscription_id` is rewritten to `subscription_payment_received` (`IPN.php:154-161`) → `handleSubscriptionPaymentReceived()` `:344` → **resync at `:366`**. `subscription.updated` also resyncs (`:494`); an end-of-period cancel arrives as `subscription.updated` and is re-routed (`:489-491`).

### 5.3 Resync — YES

`PaddleSubscriptions::reSyncSubscriptionFromRemote()` (`PaddleSubscriptions.php:21-220`) pulls `subscriptions/{id}` (`:41`) and paginates `transactions?subscription_id&status=completed` (`:47-71`). Backfills: orphan adoption + MoR reconcile + sync (`:117-137`); new renewal via `recordRenewalPayment()` (`:171`) recorded at `recurring_total` in order currency with `mor_covered` meta (`:157-166`), then post-create reconcile + sync (`:176-186`); stale-row upgrade (`:191-206`). `settled_at` from `billed_at` (`:92-93`). No Paddle-specific resync cron in Pro itself. The separate `fluent-cart-paddle-classic` addon decorates this subscription module and adds a daily Classic resync batch.

### 5.4 System charge — NO. Manual renewal — YES (one-time fallback exists)

Store-billed renewals hit `shouldChargeSubscriptionAsOneTime()` first (`Paddle.php:257-258`) and go through `handleSinglePayment()` like any purchase. The convert-to-automatic-then-revert block at `Paddle.php:261-287` (revert `:269-272`) runs only for *unstamped* manual subscriptions while the store is gateway-managed — it is the conversion path, not a replacement for the one-time fallback.

On the not-yet-succeeded confirmation path, `recordManualRenewal()` at `Confirmations.php:343` is called for renewal orders with a local subscription (`:321-325`), without a `collection_method` or `$subscriptionData` guard. It first fetches `subscriptions/{vendor_subscription_id}` (`:328`), including an attempted `subscriptions/` lookup when the vendor ID is empty. **Current response handling:** `API::getPaddleObject()` preserves the API envelope, but this confirmation reads root-level `next_billed_at` (`:337`); resync correctly reads `data.next_billed_at` in `PaddleHelper.php:526`. The map must not imply the renewal-confirmation lookup reliably updates that date. Core `SubscriptionService::recordManualRenewal()` gates its renewal-event dispatch on `usesRenewalEngine()` (`fluent-cart/app/Modules/Subscriptions/Services/SubscriptionService.php:573`).

Conversion: `convertManualSubscription()` `Paddle.php:293-308`.

### 5.5 `collection_method` sites

Only four, all in `Paddle.php`: `:261` read, `:270` **WRITE** `'manual'` (rollback), `:295` read, `:303` **WRITE** `'automatic'`. `Confirmations.php` has zero — the asymmetry behind §5.4.

### 5.6 Quirks

- **`PaddleReconciler` is MoR amount reconciliation, not a resync** — `PaddleReconciler.php:13-42` (doc), `reconcile()` `:66-78` splits same-currency (`:75`) vs cross-currency (`:78`); `reconcileFromTransaction()` `:86` replays from stored `paddle_totals` meta. Call sites: `Confirmations.php:235`, `:276`, `IPN.php:205`, `PaddleSubscriptions.php:117`, `:178`, `:191`.
- Webhook verification has distinct modes: with verification enabled, an invalid/missing signature can enter API recovery, controlled by `fluent_cart/paddle/webhook_auto_recover_enabled` (default true). Recovery re-fetches the entity and validates its state against the claimed event (`IPN.php:75-110`, helpers `:548`/`:582`). If `isWebhookVerificationDisabled()` is true, the entire signature-and-recovery block is skipped (`:64`); the API recovery validation is not a universal webhook safeguard.
- Cross-currency self-heal on admin order view: `Paddle::maybeNormalizeCrossCurrencyOrder()` (`Paddle.php:116`, filter registered `:82`).
- When Paddle reports no discount and the local order has a discount, local discounts are zeroed and `AppliedCoupon` rows deleted **unless this is a simulated-trial subscription** (`Confirmations.php:253-270`).
- **Dead code:** `PaddleGateway/SubscriptionsManager.php` (class `:14`) — `verifyPaymentMethod()` is a `return true;` TODO stub (`:39-43`); no instantiation anywhere in `app/` (only prose mentions in `fluent-cart-pro/app/Modules/SavedPaymentMethods/AddCardService.php:15`, `:24`, `:167`).

### 5.7 Refunds are adjustment requests and events

- Outbound: `Paddle::processRefund()` (`Paddle.php:315`) → `PaddleHelper::processRemoteRefund()` (`PaddleHelper.php:27`) → `POST adjustments` with `action=refund`, original transaction ID, full/partial selection and optional item amounts (`:95-151`). The request uses the transaction's payment mode. The helper returns the adjustment ID or `WP_Error` (`:153-172`); shared core `Refund::processRefund()` owns local refund creation.
- Inbound: `adjustment.created` → `IPN::handleAdjustmentCreated()` (`IPN.php:234`); only `action=refund` is processed. It finds the parent charge by `transaction_id`, calculates an amount from item totals using tax mode, applies a cross-currency ratio when applicable, and calls core `Refund::createOrRecordRefund()` (`:255-291`).
- Status mapping: `approved` → refunded, `pending_approval` → pending, `rejected` → failed; unknown → pending (`IPN.php:295-304`). `adjustment.updated` updates an existing local adjustment and dispatches `OrderRefund` when the mapped status is refunded (`:306-337`). This flow description is not a guarantee that every event order is reconciled correctly.
- Refund ceiling: `PaddleMoRHooks::register()` installs `fluent_cart/transaction/max_refundable_amount` (`PaddleMoRHooks.php:19-26`); `adjustMoRRefundable()` uses captured totals, currency and prior refunds (`:34-61`).

### 5.8 Cancellation, pause/resume, and payment-method updates

| Operation | Current code path |
|---|---|
| Cancel | `PaddleSubscriptions::cancel()` (`:225`) fetches the remote subscription, then posts `/cancel` (`:255`). Default `effective_from` is `next_billing_period`; an active remote subscription with scheduled cancellation is returned as locally canceled with the future effective date (`:267-272`). |
| Cancel webhook | `IPN::handleSubscriptionUpdated()` reroutes `scheduled_change.action=cancel` (`:489-490`); `handleSubscriptionCanceled()` saves local canceled state and dispatches `SubscriptionCanceled` (`:499-537`). |
| Pause | `PaddleSubscriptions::pauseSubscription()` (`:285`) posts `/pause` and returns an operation result containing the API response. |
| Resume | `resumeSubscription()` (`:313`) posts `/resume`; the separate `resume(Subscription, reason)` method (`:351`) used by the core service posts an immediate resume, updates local status/date and dispatches the resumed event. |
| Reactivation | Direct `reactivateSubscription()` returns unsupported (`:425`); replacement checkout is the Pro reactivation flow, not this method. `IPN::handleSubscriptionActivated()` saves replacement vendor state, then attempts immediate cancellation of a different previous vendor ID (`:437-469`). |
| Card update | Customer portal data gets a nonce-bearing AJAX URL (`Paddle.php:854`). `handleUpdatePaymentRedirect()` checks nonce, login and ownership, creates `customers/{id}/portal-sessions`, and redirects to the update-payment-method URL or portal overview (`:870-924`). |
| Direct gateway switching | `PaddleSubscriptions::switchPaymentMethod()` returns unsupported (`:414`). This is separate from the customer-portal card update. |

### 5.9 Metadata, API response contract, and checkout recovery

- `PaddleHelper::buildCheckoutCustomData()` (`PaddleHelper.php:267`) exposes `fluent_cart/paddle/checkout_custom_data`, sanitizes a flat scalar map and restores reserved `fct_` identifiers from local models (`sanitizeCustomData()`, `:295-323`). Catalog objects use product/variation IDs (`:241`), with best-effort metadata repair on existing objects (`syncCatalogCustomData()`, `:338`).
- `getOrderFromWebhookData()` (`PaddleHelper.php:566`) can resolve via a parent transaction when custom data is absent, `fct_order_hash`, or a known Paddle subscription ID. A subscription entity's own `sub_` ID is supported as a fallback (`:589-607`).
- `API::makeRequest()` returns the decoded response **with its `data` envelope**, or `WP_Error`; the convenience methods do not unwrap it (`API/API.php:29-90`, `getPaddleObject()`). Callers such as AJAX confirmation explicitly extract `data`; subscription state mapping expects the envelope.
- Checkout recovery (`Paddle.php:171-248`) handles `_paction=recovery&_ptxn=...`, resolves the order locally or via API, checks recovery access and redirects to a custom payment link or receipt. It does not itself settle a transaction. Guest recovery is allowed; logged-in access checks the owning customer or `manage_options` (`:214-227`).

### 5.10 Verification boundary

Verified by reading the current Paddle processor, confirmation, webhook, subscription, helper, API, price/product, MoR and checkout-JS implementations and relevant core renewal methods. The existing principal line references in §5 still matched; the updates above correct overbroad descriptions and add missing branches/contracts. No production code was edited and no Paddle API requests or gateway transactions were executed. A subsequent issue review should assess correctness independently of this flow map.

---

## 6. Reactivation, switching, and effects

The customer reactivation entry point is Pro's `app/Hooks/Handlers/SubscriptionRenewalHandler.php`, not a generic gateway `reactivateSubscription()` call. It verifies ownership, handles eligible future-dated store-billed subscriptions locally, and otherwise prepares a reactivation checkout tied to the existing subscription. Gateway confirmation and cart completion handle replacement vendor state and old-subscription cancellation.

A gateway's subscription module may contain methods that are not used by the customer UI. Eligibility comes from the core subscription model. In particular, store-billed subscriptions cannot use gateway switching; card updates are a separate flow. See [SUBSCRIPTION-LIFECYCLE.md](./SUBSCRIPTION-LIFECYCLE.md) for entry points, state changes, and downstream effects.

## 7. Source basis

Updated against the revisions above. The Pro-only absence claims do not cover sibling addons, including Paddle Classic. No live gateway transactions were run for this documentation update.
