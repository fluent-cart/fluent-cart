# Gateway Decisions — Settled, Do Not Re-decide

Each entry was argued out with the user on a real gateway. Apply it as written. Reopen one
only when the user says so; never because a reviewer, a sibling gateway, or an earlier
draft of this skill says otherwise. On conflict: **DECISIONS > HARDENING > REFERENCE**.

Format: **Decision** · Rejected · Why · User (quote, date) · Code · Status.

---

## Model and scope

### D-01 Charge-first only when the gateway cannot express the first-order amount
- **Decision:** native (gateway-created sub) when the gateway can express signup fee,
  trial + fee, first-order coupon, shipping and tax on the first invoice. Otherwise charge
  `$transaction->total` first, save the card, create the sub with a future start date.
- **Rejected:** sub-first on Square (only plain sub and fee-less trial fit).
- **Why:** Square sub API has no signup fee, no one-time line, no first-only discount, no
  shipping, flat tax only; phases are immutable.
- **Code:** Stripe `add_invoice_items`, PayPal TRIAL tenure R+fee, Paddle second price;
  Square `SquareSubscriptionSetup`.
- **Status:** settled.

### D-02 Always prefer core over addon code
- **Decision:** before writing a helper, check the core API table (`REFERENCE.md` §18).
  Bill count, EOT cancel, intervals, collection method, refund rows, renewal recording all
  exist in core.
- **Rejected:** addon-specific bill count (+1 by hand), addon EOT cancel listener, flat-day
  intervals.
- **User (2026-11):** "always prioritize core then having addon specific code" /
  "fix the bill count calc in this pr, use core's one".
- **Code:** Square PRs #35, #37, #38.
- **Status:** settled.

### D-03 One addon per brand family; no core promo for a new addon
- **Decision:** one addon (`china-payments-for-fluent-cart`), one gateway class per brand,
  no shared layer until a second brand ships. No core promo class unless the gateway was
  already promised. A third-party addon (not built by FluentCart) never gets a core promo.
- **User (2026-10-27):** "one addon for chinese payments, first we chat only" / "promo are
  for those which payment were already promised to be shipped".
- **Status:** settled. bKash is the precedent.

### D-04 Subscriptions are qty 1
- **Decision:** never list "quantity > 1" as a gap, test case or sync risk.
- **User (2026-10-29):** "we do not have subscription quantity > 1".
- **Code:** `ProductVariation.php` / `OrderService.php` / `CartResource.php` gates.
- **Status:** settled.

---

## Charge-first lifecycle

### D-05 Succeeded transaction ⇒ order paid; subscription setup is background work
- **Decision:** once the charge succeeds the order is marked paid, whatever happens to the
  subscription create. The subscription stays in its setup status until created.
- **Rejected:** holding a paid order pending on a resync/create error (0eee2a7, reverted).
- **User (2026-11):** "if transaction succeded, i want order should be paid and
  subscription retry on failed is abackground process".
- **Code:** Square 391f7d1, 9b064c9 (webhook path too).
- **Status:** settled.

### D-06 Create fails after charge ⇒ keep the money, retry by cron, never auto-refund
- **Decision:** log code/detail/payment id/"attempt N of 5", write a retry marker, retry
  from `fluent_cart/scheduler/five_minutes_tasks`. Each retry searches the gateway and
  adopts before creating. After the last attempt, one search-only check, then a terminal
  marker and an admin log. No refund, no 422 to the buyer.
- **Rejected:** auto-refund on create failure (commit 3b588cf cases A–D); Action Scheduler
  action (sweep kept); copying Authorize.Net's 12 tries.
- **Why:** refunds add failure modes of their own; admin can act on the log.
- **User (2026-11):** "yes, keep the money, on sub fail logs, make 3-5 try cron schedule,
  ... admin can handle rest ... refund adds extra complexity" / "authorize have 12 it's
  needed but not for sqaure" / "Keep the sweep".
- **Code:** `SquareSubscriptionSetup::sweep()` / `finalize()`, PR #33. Precedents: Mollie
  `maybeRecoverMissingSubscription()`, Authorize.Net `authorize_arb_retry`.
- **Status:** settled. Retry window must end before the plan's start date.
  Known hit, not fixed (2026-11-06): Square `handleSubscriptionFailure()` still refunds
  (also on origin/main). Own PR.

### D-07 A search error is not a create failure
- **Decision:** on a failed search, retry later. Never create or refund on it.
- **Status:** settled (PR #33).

### D-08 `vendor_subscription_id` is written last, after the remote create, under the lock
- **Decision:** order of writes after a successful create: activation meta and
  `active_payment_method`, then `vendor_subscription_id` as the done marker. A failed
  create writes nothing. Re-read txn/order/sub inside the lock.
- **Rejected:** writing a "done" marker before the create; meta saved without the vendor id.
- **User (2026-11):** "why would be done befor esubscription even created or tried
  creating?" / "how come vendor id empty, when meta get saved save vendor id also".
- **Status:** settled.

### D-09 Status guards accept both setup statuses
- **Decision:** guard on `SETUP_STATUSES = [pending, intended]`. Core moves the sub to
  `intended` before the gateway call.
- **Rejected:** `status === 'pending'` — charged and never created subs, silently.
- **Code:** `CheckoutApi.php` (pending → intended), Square PR #39. Fake tests missed it
  because fixtures set `pending` directly: build fixtures through checkout.
- **Status:** settled. Gate: `scan-gateway.sh`.

### D-10 Real trial starts after the trial; simulated trial starts after one period
- **User (2026-11):** "for real trial start days is after trial only, for simulated trial
  start date is after one period right?"
- **Code:** `Helper::calculateAdjustedTrialDaysForInterval`, `is_trial_days_simulated`.
- **Status:** settled. Not yet fixed in Square or Authorize.Net (open item).

### D-11 Already-succeeded redelivery reruns order sync — the core pattern, no new helper
- **Decision:** a webhook/return for an already-SUCCEEDED transaction calls the same
  order-sync the success path calls.
- **Rejected:** a gateway-specific `resumeOrderSync`.
- **User (2026-11):** "Yes, align to core" / "do we need resumeOrderSync why not complete
  core pattern".
- **Code:** Stripe `Confirmations.php`, PayPal `Processor.php`.
- **Status:** settled.

### D-12 Repair sweeps cover every stuck shape, not one path
- **Decision:** a repair cron covers both the marker path and marker-less stuck rows,
  with predicates in SQL before LIMIT.
- **User (2026-11):** "why marker-less sweep was needed in the fix, i do not want a partial
  fix?" (answer: it is needed; partial fixes are rejected).
- **Code:** Square `repairPaidTransactions`, PR #34.
- **Status:** settled.

### D-13 Fix onwards, no data repair, unless asked
- **User (2026-11):** "our intention not to repair, just fixing for onwards".
- **Status:** settled. A backfill is built only on request, from writers on
  `origin/develop` and the first shipped tag.

---

## Idempotency and webhooks

### D-14 Charge key comes from the checkout attempt, never the card token
- **Decision:** `PaymentInstance::getIdempotencySeed()`; store the first body and replay it
  byte-identical. Unresolved outcomes (no status, ≥500, 408/409/429, KEY_REUSED on the same
  attempt) replay; definite 4xx fail the attempt so core bumps `payment_attempt`.
- **Rejected:** token-derived key (tokens are minted per submit ⇒ double charge).
- **User (2026-11):** "first fix 1. double charge one retry, but we can't prevent
  legitimate retry".
- **Code:** Square PR #25. Gate: `scan-gateway.sh`. Known hit: `SquareConfirmations`
  legacy no-seed fallback (uuid + `source_id`, used only when `attemptKey()` is null).
- **Status:** settled.

### D-15 Duplicate charge detection logs only
- **Decision:** Layer 3 (webhook sees a second succeeded charge) logs for the admin; no
  auto-refund.
- **Status:** settled. Supersedes "auto-refund/cancel" in `IDEMPOTENCY.md`.

### D-16 Webhook event dedup = named lock + constant done-row; 409 / 200 / 500
- **Decision:** `GET_LOCK('<prefix>_evt_'.md5(id), 0)`, claim after the allowed-events
  check. Busy ⇒ 409. Done ⇒ 200. Handler throws ⇒ 500 (no done-row) so the gateway
  redelivers. Only retryable errors throw.
- **Rejected chain:** `add_option` claim (PR #26) → INSERT IGNORE + shutdown rollback →
  900 s stale takeover (bot rejected). "Double release is harmless" refuted.
- **Code:** Square 9e0135d, PR #29.
- **Status:** settled for gateways that need throw-and-redeliver. HARDENING §3 `add_option`
  rules still hold where a permanent claim is right.

### D-17 Gateway status lists come from that object's API reference
- **Decision:** cite the exact object (`PaymentRefund.status`, not `Payment.status`).
- **User (2026-11-04):** "how come APPROVED is a in progress refund state".
- **Status:** settled.

### D-18 A "disable webhook verification" toggle works in test mode only
- **User (2026-11):** "Gate to test mode".
- **Code:** Paddle `PaddleSettings.php`, `Webhook/IPN.php`.
- **Status:** settled.

---

## Refunds and amounts

### D-19 Refund in-progress block is gateway-specific
- **Decision:** block a new refund while the gateway lists one PENDING; adopt an
  unrecorded COMPLETED one. This is not an over-amount check.
- **Code:** Square refund ledger, PR #27.
- **Status:** settled.

### D-20 Admin refund pending at the gateway counts as refunded at once
- **Status:** settled (intended). Reversal on later rejection is a core gap.

### D-21 "Due" is gross `total_amount - total_paid`; never net the refund
- **Rejected:** `total - (paid - refund)`.
- **Code:** pro #549, `Order::netAmount()` only for refund/captured comparisons.
- **Status:** settled.

### D-22 Two zero-decimal lists, both from core
- **Decision:** rounding uses `Money::getDecimals()` (`locale-info.php`); wire format uses
  the gateway's own doc list (or `CurrenciesHelper::isZeroDecimal()` where it matches).
  Rounding never uses a hardcoded list. A wire list is allowed only with the gateway doc URL
  on the line or the 2 above.
- **Status:** settled. Gate: `scan-gateway.sh`. Known hits, not fixed (2026-11-06): Square
  `SquareHelper` `['JPY']` x2, pro Authorize.Net / Mollie helpers, core `PayPalHelper::ZERO_DECIMAL_CURRENCIES`
  — each needs its doc URL, or a `scan-ok` note.

---

## Payment-method switch and update

### D-23 The gateway decides; default is no
- **Decision:** `canUpdateSubscriptionPaymentMethod`, `canSwitchSubscriptionPaymentMethod`,
  `getSwitchableSubscriptionPaymentMethods` on `AbstractPaymentGateway`, returning
  false / []. Each supporting gateway overrides. The model only delegates.
- **Rejected:** model status lists, `has('card_update')` flags, reviewer's default-true.
- **User (2026-11-05):** "our plan was to gateway is the decider … default false".
- **Status:** settled.

### D-24 Switch is automatic-only and free
- **Decision:** `usesRenewalEngine()` ⇒ no switch. A switch never charges: trial days > 0 or
  block up front. Update is not bound by this.
- **User (2026-11):** "for stripe and paypal only auto subs are eligible not system or
  manauls, it is same for all".
- **Code:** core #3506, #3510 (open on 2026-11-06).
- **Status:** settled.

### D-25 Switch order: create new, verify, lock, write local, then cancel old; old-cancel failure keeps the switch
- **Decision:** log the old-cancel error with the old sub's dashboard link
  (`cancelReplacedVendorSubscription`).
- **Status:** settled (#3510).

### D-26 PayPal APPROVED = confirmed; no waiting for the webhook
- **User (2026-11):** "do not wait for webhook, in customer profile it is a single process
  by ux".
- **Status:** settled.

### D-27 Update by collection method is its own PR
- **User (2026-11-05):** "but isn't it out of scope of this pr?" / "go for the simple plan,
  paypal's system sub update will be dealt with later".
- **Status:** settled. PayPal system update via Vault = later PR.

---

## Upgrades and renewals

### D-28 Cancel the old plan only after the new subscription exists
- **User (2026-11):** "cancel the old plan only after the new subscription exists".
- **Code:** pro #564 (open).
- **Status:** settled direction; implementation open.

### D-29 Renew from a canceled PayPal sub: no suspend-first
- **Status:** settled (#3480 D4).

### D-30 `renewal_failed` email offers no pay-now
- **Decision:** see `.claude/rules/conventions.md` (failure email table).
- **Status:** settled.

---

## Process

### D-31 Fix PRs touch only the bug's path
- **User (2026-11-05):** "why we needed changes in pro?"
- **Status:** settled. List siblings under "Seen, not touched".

### D-32 Group core-reuse fixes into one PR; build on fresh develop, not stacked unapproved PRs
- **User (2026-11):** "make similar ones in one pr" / "from fresh develop implement this
  flow" / "it should be a proper subscription process done end to end".
- **Status:** settled.

### D-33 Every PR has a `## Scope` block
- **User (2026-11):** "mention the scope of the pr, so reviewer doesn't block for out of
  scope things".
- **Status:** settled.

### D-34 Smaller process rules (2026-11)
- Never `--no-verify`; pre-push is red on develop (PHPStan baseline, ESLint), so the user pushes.
- Before a push, `git fetch` and check no one else pushed to the branch (PR #38).
- A customer build is cut from a clean merged commit; verify against the released tag and
  ask for the file hash before calling a fix "tested".
- Never write "all practically reachable issues solved". List what was checked.
- No store or customer name in a PR.
- Test names in plain words. User: "make tests usefull not jurgons".
- Cut dead conditionals while touching a function; never add a guard that cannot fire.
- An importer inserts only, never edits existing FluentCart rows. User: "do not touch
  fluent-cart's existing records".
- Customer-facing credential docs: plain English, no formality.
- Nothing goes to a peer session unless the user permits it.
- **Status:** settled.

### D-35 A cached gateway customer id is checked, and replaced under a per-customer lock
- **Decision:** the saved customer id is not scoped to account or mode. GET it before use;
  only a 404 replaces it (a timeout keeps it). Replace under a per-customer lock, reread the
  meta inside the lock, reuse a replacement another request already made, and key the create
  on the replaced id plus name and email.
- **Rejected:** trusting the cached id (charge succeeds, card save fails CUSTOMER_NOT_FOUND,
  sub never created); replacing without a lock (concurrent repairs create duplicates).
- **Code:** Square PR #40.
- **Status:** settled.

### D-36 User corrections on subscriptions and refunds
- **Decision:**
  - The sub's dates must be right before `order_paid`. Pro `LicenseGenerationHandler` reads
    `next_billing_date` on `fluent_cart/order_paid`, then follows changes only through
    `fluent_cart/subscription/data_updated`. Refuted: "no license listens on order paid".
  - Pending refund rows are written by webhooks (Paddle `adjustment.*`, Mollie
    `embed=refunds`). Admin refunds always write `refunded`, so pending comes only from
    refunds started outside FluentCart.
  - PayPal day-count trial: the first charge may land up to 24h after the local date. Keep
    PayPal's `next_billing_time`; reject only when PayPal's day is earlier.
  - PayPal closed tab after approve: the ACTIVATED webhook finishes the pending switch
    (PR #3517). First held out of scope, later approved.
  - Upgrades stay blocked on migrated subs (no `variant_upgrade_path`).
  - Portal button: hide it when the customer can do nothing; show it disabled with a hint
    when they are stuck ("You can change your payment method after your next payment.").
  - Live credentials never go in a ticket or email. The merchant enters them.
- **Status:** settled.

### D-37 Working agreement for gateway tasks
- **Decision:**
  - Plan first; code only after an explicit "go". Solutions in short plain English.
  - No commit, push or PR without the user's say-so. Commit in the current tree; branch
    with `--no-track`. Never stage `config/app.php`, `vendor/composer/autoload_*`, a
    version bump, `.DS_Store`, `CLAUDE.md`, `tests/.env`, `tests/Integration.suite.yml`.
  - Stacked PRs: create, read the number, then edit. No placeholder in the same command.
  - PR body via the `pr-description` skill; fix PRs ~40 lines; reviewer-mindset pass first.
  - Opus reviewer after each change; every finding carries a reproducible path. A small
    fix with a red→green test skips the reviewer. A one-line guard gets a minimal test.
  - Show admin copy before editing it.
  - Before changing behaviour, `git show develop:<file>`: a gate absent on develop is a
    scope change, not a fix.
  - Build importers and migrators; never run them unasked.
  - Customer credential docs: plain English, no Chinese characters.
- **Status:** settled.

### D-38 Webhooks do not catch a charge-first sub up
- **Decision:** a Square sub created late starts next cycle; no webhook back-fills the
  first cycle. The create retry covers first orders only; the $0-trial path is unchanged.
- **Refuted:** "webhooks catch the subscription up".
- **Status:** settled.

### D-39 Adopted subs: the gateway account is the source of truth
- **Decision:** adopt by `vendor_subscription_id`; never re-subscribe or re-collect cards
  (`SubscriptionMigrator.php:356`). Cancel/update constraints on migrated subs are ignored.
- **Refuted:** "FC Connect manages FF-created subs" (a Connect platform cannot write another
  platform's subs, see project `conventions.md`); "only the other platform can end the fee"
  (`application_fee_percent` persists; the account's own key can clear it).
- **User:** "we have decided to ignore cancel or update constraints for existing migrated
  sub"; "if fee exists renewal will carry that".
- **Status:** settled. Open: `api_keys` cancel/update on a foreign sub is untested.

### D-40 `trial_end` is for price continuity only
- **Decision:** Stripe `trial_end` / PayPal trial only keep the next charge date. No proration.
- **Status:** settled.

### D-41 Reserve pending refunds; do not block per charge
- **Decision:** a pending refund reserves against its charge at once; overflow is flagged
  `exceeds_charge` with an order-log warning [PR #3471].
- **Rejected:** blocking a charge while a refund is pending. It fixes only "gateway pending,
  then local" and freezes the charge on a stuck row; "local first, then dashboard" can only
  be flagged.
- **Status:** settled. `total_paid` stays gross (D-21); `total - (paid - refund)` rejected
  (Paddle recovery double-subtracted, pro #549). Open: remaining net writers
  (`acceptDispute`, Stripe webhook, `updatePaymentStatus`), PR #3468.

### D-42 Failure email by collection method
- **Decision:** extends D-30. `renewal_failed` fires for automatic subs only; `charge_failed`
  (Pay Now) for system subs. PayPal automatic past its date says "contact store". Skip
  canceled/completed/expired subs; send an empty amount if missing [PR #36].
- **Status:** settled.

### D-43 EOT cancel belongs to core
- **Decision:** `SubscriptionEOT::beforeDispatch()` cancels remote immediately for every
  gateway (tags 1.3.0..2.3.0). Addons do not cancel on EOT; Square's duplicate was removed
  [PR #37].
- **Status:** settled.

### D-44 Imported item refund includes tax
- **Decision:** an imported item `refund_total` is capped at `OrderItem::chargedTotal`
  (tax included).
- **Refuted:** reviewer finding that an item refund including tax is wrong.
- **Status:** settled.

### D-45 Smaller gateway rules (2026-11)
- No shared lock helper; each gateway inlines `GET_LOCK`.
- Stripe `invoice.scheduled_charge_failed` is an official event (refuted "forum only").
- Paddle `verifyWebhookSignature` is dead code (pro `PaddleGateway/Paddle.php:855`; live check is `API::verifyWebhookSignature()`); remove the toggle (D-18
  gates it meanwhile).
- Fix a double charge without blocking a legitimate retry.
- Never rerun `recordManualRenewal` to repair a renewal.
- A staging site on a live Stripe account runs read-only tests only.
- **Status:** settled.

### D-46 Open product decisions
- Upgrade popup gross vs net; business info on webhook renewals; accounting export over-count.
- A fully refunded, partly paid order goes to the pay link.
- Admin rejection of a gateway-pending refund needs a core reversal; no admin clear for
  stuck pending refund rows.
- Admin partial refund leaves shipping ticked (core UI).
- PayPal reactivate alert double charge.
- **Status:** open.

---

## Learn from every run

A user correction, a refuted claim, or a choice between two designs during gateway work
adds an entry here (or a rule in `HARDENING.md` if it is a mechanical rule) **in the same
task**. Number it next in sequence. If it overturns text in `REFERENCE.md` or the wizard,
fix that text in the same edit.
