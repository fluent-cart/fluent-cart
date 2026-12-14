# PayPal Zero-Payment Setup Flow (Vault v3 Setup Tokens)

How FluentCart takes a **system** (auto-charged, store-billed) subscription through PayPal checkout when **nothing is payable today** — a free trial with no signup fee, or a discount that zeroes the first payment. This is PayPal's implementation of the standard save-without-charge contract in `gateway-implementation-guide.md` → Step 2b (Stripe's SetupIntent flow is the other implementation).

PR: #2362. Files: `PayPalGateway/PayPal.php`, `PayPalGateway/Processor.php`, `PayPalGateway/API/API.php`, `resources/public/payment-methods/paypal-checkout.js`.

---

## Why the flow exists

PayPal vaults a buyer's account **during capture** (`vault_on_success` on the Orders v2 order) for positive-amount system checkouts. A $0 order has nothing to capture, so nothing could ever be vaulted — and a system subscription without a saved token can never bill. Before this flow, `SubscriptionGatewayGate` (then named `ZeroFirstPaymentGate`) therefore hid PayPal on every zero-first-payment subscription cart.

PayPal's Vault v3 **setup token** is the purchase-free alternative: the buyer approves saving their PayPal account in the normal popup, no money moves, and the approved setup token is exchanged server-side for a durable **payment token** — the same token `chargeVaultedRenewal()` already charges on renewal due dates.

## The flow, end to end

```
Page render
  PayPal::getEnqueueScriptSrc()
    isZeroPayableSetupCheckout()?           system checkout + payable-now <= 0
      API::getUserIdToken()                 oauth2 response_type=id_token (~15 min TTL)
      -> SDK script tag gets data-user-id-token   (vault buttons requirement)
      on failure: vaultSetupUnavailable flag  -> localized as vault_setup_unavailable

Payment method selected (AJAX)
  PayPal::getOrderInfo()
    getPayableNowTotal() <= 0 && system     -> intent.mode = 'setup'

Checkout JS (paypal-checkout.js)
  mode 'setup':
    vault_setup_unavailable? -> error + selector restored, no buttons
    informational disclosure (system_consent) rendered next to the button
    buttons with createVaultSetupToken/onApprove (no createOrder)

Buyer clicks PayPal button
  onClick: orderHandler() places the order
  Server: makePaymentFromPaymentInstance
    system && transaction->total <= 0
      Processor::handleSetupOnlyPayment()
        POST /v3/vault/setup-tokens          (no request id — reserves intent only)
        setup token id -> transaction meta paypal_setup_token_id   (the binding)
        response: { setupTokenId }
  createVaultSetupToken returns setupTokenId -> PayPal popup -> buyer approves

onApprove({ vaultSetupToken })
  AJAX fluent_cart_confirm_paypal_vault_setup (setup_token, ref_id = trx uuid)
  PayPal::confirmPayPalVaultSetup()
    binding pre-check: meta paypal_setup_token_id === setup_token
    GET_LOCK on TRANSACTION uuid             (not the token — see Guarantees)
      re-read transaction, re-check binding under the lock (stale token -> 422)
      Processor::confirmVaultSetup()
        already succeeded -> idempotent syncOrderStatuses() only (repair path)
        POST /v3/vault/payment-tokens        PayPal-Request-Id: fct_paypal_pt_<md5(setupToken)>
        persist subscription->vendor_customer_id (vault customer id)
        persist active_payment_method meta   { vendor_method_id: <payment token>, ... }
        mark $0 transaction SUCCEEDED
        StatusHelper::syncOrderStatuses()    -> completes order, activates trial
    release lock, respond redirect_url (receipt)

Trial end
  Invoice engine charges through the EXISTING Processor::chargeVaultedRenewal()
  (Orders v2 create with payment_source.paypal.vault_id) — nothing new here.
```

## Guarantees

| Concern | Mechanism |
|---|---|
| CSRF / IDOR | The setup-token↔transaction binding is the access control: confirm requires an unguessable, PayPal-approved, single-use `setup_token` that matches the id stored on the transaction. A forged request cannot supply it, and no nonce is used (guest checkout runs on cached pages where a baked-in nonce would be stale) |
| Consent | PayPal's own approval popup carries the explicit save agreement; the checkout shows an informational disclosure (`system_consent`) beside the button |
| Approval ↔ transaction binding | Setup token id stored on the transaction at creation; confirm endpoint rejects a token that does not match — re-checked **under the lock** so a resubmission-replaced token cannot confirm stale |
| Concurrent confirmations | `GET_LOCK` keyed on the **transaction uuid** — serializes old-token and new-token confirmations alike (a token-keyed lock would not) |
| Replacement vs in-flight confirm | The binding **write** in `handleSetupOnlyPayment` takes the same transaction-uuid lock (`Processor::acquireVaultTransactionLock`), so a resubmission's token replacement queues behind a running confirmation instead of interleaving with it |
| Double vaulting | Payment-token exchange keyed `PayPal-Request-Id: fct_paypal_pt_<md5(setupToken)>` — a replay returns the original token |
| Partial confirmation | If a prior confirm died after marking the transaction succeeded but before the order sync, the next confirm re-runs the idempotent `syncOrderStatuses()` (atomic pending→paid claim makes re-running safe) |
| Setup-token creation idempotency | Deliberately **no** request id — it reserves intent only and expires; keying it would replay dead tokens (same rule as PayPal order-create, see `payment-idempotency.md`) |
| Id-token failure | Logged, flagged via localized data; JS shows an error, restores the payment-method selector, fires `loading_failed` — never a dead button |
| Buttons render failure | `finalizeButtonsRender()` catch → same recovery, in all three flows |
| Token freshness at charge time | Renewal charges read `active_payment_method` at fire time (never snapshotted) — unchanged engine behavior |

## Why existing flows are not affected

Every change is gated behind conditions no existing flow satisfies:

| Flow | Gate that keeps it untouched |
|---|---|
| One-time payment (no subscription) | `isZeroPayableSetupCheckout()` short-circuits on `!$hasSubscription`; `makePaymentFromPaymentInstance` final branch unchanged; JS `payment` mode → `onetimePaymentHandler` |
| Gateway-managed (automatic) subscription | `shouldRenderAsSubscriptionMode()` true → subscription SDK branch (setup additions live in the capture branch); server subscription/conversion branches unchanged |
| Manual subscription | `collection_method === 'manual'` branch unchanged |
| System subscription with a positive first payment | `total > 0` → existing `vault_on_success` capture path; the disclosure stays an informational paragraph in both cases |
| Renewal charging / reconciliation | `chargeVaultedRenewal` / `reconcileVaultedRenewal` not modified |

Additive-only surface changes:

- `getOrderInfo()` sets `intent.mode = 'setup'` only on zero-payable system checkouts. The `$totalPrice` computation moved verbatim into `getPayableNowTotal()` — zero logic change, verified line-for-line.
- SDK tag gains `data-user-id-token` **only** on zero-payable system checkouts; all other page loads produce identical tags.
- New AJAX action is unreachable from normal flows; called against a normal transaction it 422s (no `paypal_setup_token_id` meta to match).
- JS consolidation (`sendConfirmationRequest`, `finalizeButtonsRender`) is behavior-preserving for success paths; the confirm request now also reports network errors in the one-time and subscription flows (previously a stuck loader).

## Operational notes

- **Merchant prerequisite**: "Save PayPal payment methods" (vault) approval on the merchant account — the same prerequisite the positive-amount `vault_on_success` flow already has. No new onboarding.
- **Checkout-mode scope**: `supportsSetupWithoutCharge()` is true only for the smart-buttons (`paypal_pro`) mode. Other modes keep the pre-feature behavior: PayPal hidden on zero-payable system carts (same pattern as Stripe hosted mode).
- **No webhook counterpart**: setup approval confirms via AJAX only. If the buyer closes the tab between approval and confirmation, nothing was charged; resubmitting the cart mints a fresh setup token that replaces the stored binding, and the stale approval can no longer confirm.
- **Abuse surface**: a zero-value vault approval verifies wallet validity only, not funds — identical to Stripe SetupIntent trials.

## Test checklist

- [ ] Zero-payable system cart → PayPal visible, informational disclosure rendered beside the button
- [ ] Approve popup → receipt page; order completed; subscription `trialing`, `collection_method = system`; `active_payment_method.vendor_method_id` + `vendor_customer_id` set
- [ ] Trial-end invoice → charged off-session via the saved token (`chargeVaultedRenewal`)
- [ ] Double-click / replayed confirm → one payment token, one meta row, one log entry
- [ ] Resubmit checkout, then confirm with the OLD approval → 422 stale token
- [ ] Id-token generation failure → error message, payment-method selector visible
- [ ] Regression: paid-first-payment system, gateway-managed subscription, and plain one-time checkouts unchanged
