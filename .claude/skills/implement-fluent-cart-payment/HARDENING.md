# Gateway Hardening — Rules From Real Incidents

Overrides `REFERENCE.md` where they disagree; `DECISIONS.md` overrides both. See also
`IDEMPOTENCY.md`. Run `scan-gateway.sh <addon dir>` before hand-over.

Every rule here came from a bug found in a shipped or audited gateway (PayPal, Stripe,
Mollie, Paddle, Authorize.Net, Square, bKash, Airwallex). Apply all of them to a new
gateway; check all of them in an audit. Each section ends with what to verify.

---

## 1. Money and currency

- **Storage is ×100 for every currency.** Only the wire formatter differs. Zero-decimal
  and three-decimal lists come from the **gateway's own docs**, never ISO:
  PayPal {HUF, JPY, TWD}; Mollie {ISK, JPY}; Authorize.Net {JPY}; Airwallex = its Billing
  supported-currencies doc.
- **Two core zero-decimal notions.** Rounding uses `Money::getDecimals()` (`locale-info.php`,
  ~45 currencies incl. ISK, TWD, IDR); `CurrenciesHelper::isZeroDecimal()` is a narrower
  Stripe-style wire list. Never hardcode a rounding list; a wire list needs the gateway doc URL on the line (D-22).
- **Supported-currency list** comes from the gateway's canonical KB, cross-checked against
  any processor matrix (Authorize.Net KA-04306 lists JPY — a processor page alone said no).
  Pin it in a test as an **exact-set** assertion.
- **Charged amount vs subscription:** compare against `recurring_total` (tax-inclusive, what
  goes on the wire), never `recurring_amount`. A helper parameter *named* `recurring_amount`
  may be fed `recurring_total` — check the caller.
- **MoR gateways (Paddle):** order/transaction totals stay gross. Net only via
  `Order::netAmount()` when comparing against a refund or captured figure; never inline the
  subtraction, never net due-amount checks.
- **Webhook amounts:** convert the gateway's units back (zero-decimal ×100; cross-currency
  via the charged-total ↔ recorded-total ratio, see Paddle `IPN.php` adjustment handling).

- TZS, YER, SLL are zero-decimal in core, 2-decimal in ISO. Flutterwave untested on them.

Verify: currency exact-set test; a zero-decimal round trip test; a taxed-subscription
renewal amount test.

## 2. Idempotency keys (`request_id`, `Idempotency-Key`)

- Derive from the **local entity** (transaction uuid, subscription uuid + purpose), never
  from time or random. Random loses retry dedup; time collides and drifts.
- Respect the provider's length limit (Airwallex `request_id` ≤ 64).
- Learn what a reuse returns: Airwallex answers `duplicate_request` 400 and does **not**
  return the original — resolve by listing (`GET pa/refunds?payment_intent_id=`) and
  matching our `request_id`.
- **Refund keys** (no operation id from core today):
  1. use core's `$args['idempotency_key']` if present (sanitize `^[A-Za-z0-9_-]{1,64}$`);
  2. else fingerprint = parent uuid + parent `meta.refunded_total` + amount, plus an
     attempt number claimed atomically (`add_option($key, '1', '', false)`);
  3. release the claim only when the outcome is **unknown** (no HTTP status, 5xx, 408,
     409, duplicate whose lookup failed); keep it on success, FAILED and other 4xx — a
     failed id reused returns FAILED forever.
  Known gap: a deliberate equal refund right after a timeout is treated as a retry until
  core sends a key. Say so in the PR.

- **Charge key** = `PaymentInstance::getIdempotencySeed()` (per checkout attempt), never the
  card token or nonce — tokens are minted per submit, so a token key double-charges on a
  resubmit (D-14). Store the first request body and replay it byte-identical. Unresolved
  outcome (no status, ≥500, 408/409/429, key reused on the same attempt) ⇒ replay; a definite
  4xx fails the attempt so core bumps `payment_attempt`. The seed ships in core 1.5.3, the addon's bootstrap gate (REFERENCE §1).
- **A changed key needs a reason in the key.** When a retry must send a different body (new
  customer after a stale one), append what changed to the key (`..._{newCustomerId}`); the
  old key already holds the failed request.

- Lost response, then the cart changed: replay the old body first. If it succeeded, refund it
  (it has no local row), then charge the new total [5167949].
- Per-transaction lock `GET_LOCK('fct_sq_txn_'.id, 0)`, reload the row under the lock. Busy ⇒
  409 `square_attempt_busy`. Already paid ⇒ `square_already_paid`; `chargeFromNonce` returns
  COMPLETED plus `vendor_charge_id` so setup still runs [aec6dac].
- A non-JSON non-2xx reply (502) means "maybe created". Mark NOT_SENT only for config errors,
  an invalid id, or cURL 6/7/35/60. Timeout (28) and receive errors (52, 56) are possibly sent.
- A Square refund retried with a different `reason` under the same key ⇒ KEY_REUSED.

Verify: concurrent equal operations get different keys; retry after 5xx reuses; retry after
4xx gets a new key; retry after the row is recorded gets a new key.

## 3. Webhooks

- **Signature:** read headers from `$_SERVER['HTTP_...']`, never `getallheaders()` /
  `apache_request_headers()` (absent on CGI/LiteSpeed/CLI).
- **Envelope shape differs by family** (Airwallex: payments in `data.object`, billing in
  `data`). Read both.
- **Re-fetch and act on live state.** Ordering and per-event idempotency are not guaranteed.
  After the pull, assert the entity status matches the event type
  (`entityStateMatchesEvent()` in Paddle, `remoteStateMatchesEvent()` in PayPal) — a real id
  with a spoofed event type must not pass.
- **Ownership gate on every pull tier.** Account scope ≠ store scope (staging and live often
  share credentials). Resolve the entity to a local row by our stamped uuid
  (`custom_id`/`reference_id`/metadata hash) → persisted vendor id → uuid-scoped parent, and
  gate the **merged** result, not one branch. Grep where the identifier is stamped first —
  some creation paths don't set it.
- **Sanitize vendor ids** before URL interpolation: `preg_match('/^[a-zA-Z0-9_-]+$/', $id)`.
  Widen the class to the gateway's real id format (Square invoice ids are `inv:...`, so
  `[a-zA-Z0-9:_-]`). A too-strict regex silently drops genuine events.
- **Dedup claims:** atomic `add_option()` with a **constant** value (a timestamp value makes
  both racers win). `autoload` as bool `false`. `fct_meta` has no unique index — never claim
  there. Check and claim against the **same** store.
- **Duplicate ⇒ 200.** Losing the claim to a concurrent delivery ⇒ 200. Non-2xx means
  "retry", and PayPal retries 25× over 3 days.
- **Release the claim if the guarded work throws** (`try { dispatch } catch { delete_option;
  throw; }`). State the direction: at-least-once for customer notices.
- **No claim around `SubscriptionService::recordRenewalPayment()`.** It already dedupes on
  `vendor_charge_id` under `GET_LOCK('fc_webhook_{id}')`. A permanent claim of your own
  survives its `WP_Error` (`lock_failed`, `parent_order_not_found`) and turns a transient
  failure into a renewal that is never recorded. Treat `transaction_exists` as done; throw
  on any other error so the event claim is released.
- **Alternative when a throw must redeliver:** `GET_LOCK('<prefix>_evt_'.md5($id), 0)` +
  constant done-row written after the handler. Busy ⇒ 409, done ⇒ 200, handler threw ⇒ 500
  with no done-row. Only retryable errors throw (D-16, Square `9e0135d`).
- **Key claims on immutable gateway ids** unique to the unit of work (invoice id, event id),
  never on `calculateBillCount()` or other mutable counters. A gateway that re-posts one id
  per status change (Mollie payment id) gets no permanent claim on that id.
- **No TTL / cron sweep on replay guards** — that turns them into rate limiters. Place the
  claim after the re-fetch so forged ids write nothing.
- **Empty webhook secret for the mode ⇒ reject**, never skip verification.
- **Lookups by vendor id are scoped to this gateway** (`payment_method`); an empty id matches nothing.
- **Object not created yet** (webhook beat our write) ⇒ non-2xx so the gateway redelivers.
- **Lock scope = the row being mutated** (`fc_sub_history_{subscription_id}` for a
  subscription meta blob), not the triggering event. Never hold two lock domains in
  different orders.

- Core Stripe webhook re-fetches the event with its own keys, so events from another Stripe
  account fail. `canMigrate()` only checks Stripe is active (`Webhook/IPN.php:508`).
- Signature test on save: verify signed non-2xx replies too and expose `verified`. Otherwise a
  save-time test passes with a wrong key.
- PayPal `custom_id` uuid fallback: every PayPal sub made for one FC sub carries the row uuid,
  so CANCELLED/SUSPENDED/EXPIRED of an old sub cancelled the switched row.
  `IPN::getUnlinkedSubscriptionByUuid` returns the row only when `vendor_subscription_id` is
  empty. ACTIVATED and recurring-payment keep their fallbacks on purpose [#3510].
- Renewal dedup is an `OrderTransaction` lookup by subscription_id + vendor_charge_id (= PI id)
  + status != failed. Copy the source `pi_` id into `vendor_charge_id` so webhook and resync
  dedup agree (`Webhook.php:325`, `SubscriptionService.php:58`).
- A webhook for an unresolved sub/order logs "not found" and returns 200, so the gateway never
  retries. A renewal that lands before the sub exists, or inside an uncommitted transaction, is
  lost (`Webhook.php:314`, `IPN.php:538`).
- PayPal `IPN::$webhookRetryError` ⇒ 500 so PayPal redelivers. `isRetryableRemoteError` acks
  only RESOURCE_NOT_FOUND and INVALID_RESOURCE_ID. ACTIVATED has no event-id dedup.

Verify: replay test (second delivery is 200 and no-op), concurrent delivery test, throw-
then-redeliver test, foreign-store entity test, spoofed-event-type test.

## 4. Refunds

Contract (copy it, don't invent):

- **Admin refund (`processRefund`)**: call the provider; return the vendor refund id on any
  non-failed status, `WP_Error` otherwise. Never create, reserve or reverse local refund
  rows. A gateway refund ledger check (D-19, Square `SquareRefund.php`) may read them and stamp
  transaction meta. Gateway-side `pending` is success.
- **Webhook refund**: resolve parent, then
  `\FluentCart\App\Services\Payments\Refund::createOrRecordRefund([...], $parent)`
  (PayPal `IPN.php`, Paddle `IPN.php`). It matches by vendor id, adopts a vendor-id-less row
  of same total/parent, or creates + dispatches. No gateway-specific bookkeeping, no extra
  `OrderRefund` dispatch.
- **Refund that fails later** (async `refund.failed`): pass it to `Refund::createOrRecordRefund()`
  with the failed status; core moves a pending row to failed (`advanceRefundStatus()`,
  `Refund.php:637`). A row already `refunded` stays; log an `error` order activity. Reversing a
  completed refund is a core operation that does not exist yet.
- Core today is **local-first** (row + `refunded_total` before the gateway call); the
  remote-first branch records after success. Gateway code must work with both.

- Mark "refunding" with `UPDATE ... WHERE status != SUCCEEDED` before the refund call. Record
  refunded ids in `square_refunded_charges` and clear `vendor_charge_id`.
- Square sends `payment.updated` before `refund.updated`: never confirm a refunded payment.
  `handleRefundUpdated` acts only on COMPLETED and needs an unpaid-parent guard (open).
- Square `refunded_money` and the RefundPayment cap count COMPLETED only; `refund_ids` lists
  all. A pre-check is needed for PENDING ones.
- Square refund ledger [PR #27]: key = payment + amount + count of same-amount refunds Square
  lists. Adopt an unrecorded COMPLETED refund, block on PENDING, fail closed. Send
  `payment_version_token`. An empty refund id is an error. Save the marker before the request.
- `matchOrInsertRefund` order: same vendor_charge_id ⇒ `advanceRefundStatus`; else a local row
  with no vendor id and the same charge + amount; else insert. Past over-refunds came from the
  cap, not from dedup.

Verify: refund returns id/WP_Error only; webhook-before-response adopts instead of
duplicating; pending refund then refund.failed ends failed.

## 5. Subscriptions

- **Never key cycle logic on the gateway's cycle counter** — it restarts on plan switch,
  reactivation, re-subscribe. Use `Subscription::calculateBillCount()` for counts. Tell the initial payment from a
  renewal by the order's initial transaction (vendor charge id or its pending row), never by
  the count: it is still 1 when the first renewal arrives. Charge-first: every remote payment
  is a renewal.
- **Classify statuses before a create-guard:** live (`active`, `trialing`) → block;
  self-healing (`past_due`) → block; recoverable only by action (`unpaid`) → branch to
  recovery (pay open invoice), don't hard-block.
- **Access** = `hasAccessValidity()`: `canceled` keeps access until `next_billing_date`;
  only `expired`/`intended`/`pending` deny. Read it before claiming a status change is
  harmless.
- **End of term:** `SubscriptionEOT::beforeDispatch()` already cancels the remote
  subscription. Don't add a gateway listener for it.
- **`syncSubscriptionStates()` never dispatches `SubscriptionActivated`.** First-order
  pattern: sync, then dispatch `SubscriptionActivated` explicitly
  (`AuthorizeDotNetProcessor.php`).
- **Finite plans** (installments): either send `duration`/`ends_at` or rely on core EOT —
  record which in the gateway's facts doc ("Forever" on the provider dashboard is expected
  with the EOT approach).
- **Trials and anchors (charge-first):** compute from the agreed local `next_billing_date`,
  never `created_at + N days` (pending orders re-submitted days later get short trials).
  A keyed native create anchors on `transaction->created_at` instead (IDEMPOTENCY).
- **Zero-due setup intents** must not satisfy a priced transaction: check amount and
  currency against the transaction before confirming.
- **Setup statuses are `[pending, intended]`.** Core moves the sub to `intended` before the
  gateway call (`CheckoutApi.php`). A `=== 'pending'` guard charges and never creates.
  Build test fixtures through checkout, not by setting `pending` (D-09).
- **Store-billed subscriptions charge as one-time**: core `shouldChargeSubscriptionAsOneTime()`
  (`AbstractPaymentGateway.php:324`) decides; never create a remote subscription for them.
- **Unknown remote status ⇒ pending, never active** (Paddle `PaddleHelper::transformSubscriptionStatus()`).
- **Status-change sync can fire on every resync** — any method assigning
  `payment_status` must handle paid, fully refunded and partially refunded.
- **Plan upgrade/downgrade is core's (pro `UpgradeHandler`); the gateway adds nothing.** The new
  plan is an ordinary one-variant checkout. The proration credit and path discount sit on the
  order header (`CheckoutProcessor.php:1184`) and in core's first-cycle pricing (`:998`). Charge
  `$transaction->total` and build the subscription from core's values, like a first-order
  coupon (D-01). Core cancels the old remote subscription via `cancelRemoteSubscription()`
  → `cancel()` (`UpgradeHandler.php:371`). The target can be a one-time product.
- **Subscriptions are always quantity 1** (`ProductVariation.php:340`, `OrderService.php:195`,
  `CartResource.php:692`). Never send a quantity or add quantity handling to a plan, price or renewal.
- **Renewals charge in the subscription's stored currency**, never the store base or visitor
  currency (`CurrencySettings::get()`). Create the remote subscription in the order's currency
  (Stripe `Processor::handleSubscription()`); charge with `$transaction->currency` (Stripe
  `chargeRenewal()`); pass the paid currency to `recordRenewalPayment()`, which snapshots from
  `$subscription->currency` (`Subscription::getCurrencyAttribute()`). Convert amounts with
  that currency's decimals.

- Unknown interval: `getIntervalDays()` returns 0, so start = charge day = double charge.
  Normalize to monthly [632fa81].
- FC follows the Stripe price: `customer.subscription.updated` ⇒ `reSyncFromRemote` ⇒
  `getSubscriptionUpdateData()` sets `recurring_total = plan.amount` and the next date from
  `current_period_end`. Never push our price back.
- Stripe `incomplete` and `incomplete_expired` map to `intended`.
- A failed Square charge leaves the sub ACTIVE (no PAST_DUE) and Square emails its own pay
  link. Detect failure from `payment.updated` FAILED.
- Bill count: $0 cycles never count (keep a source count with `billed_cycles_offset`); a
  trial-start signup-fee charge is not a cycle (`isTrialStartCharge()`); a refunded charge
  still counts, so paid-row filters include refunded and partially-refunded.
- Stripe resync (`StripeSubscriptions.php:60-195`) matches vendor_charge_id in [pi, charge],
  then an empty vendor_charge_id with the same total, else records a NEW renewal (duplicate
  risk). It skips `amount_paid == 0`.
- `syncOrderStatuses` claims pending ⇒ paid atomically, but on a paid order it reopens
  canceled/on-hold to processing. Repairs skip missing, canceled, paid, partially_refunded,
  refunded (`StatusHelper.php:167-300`).
- Remote-cancel failures are silent in places (`UpgradeHandler.php:370-385`, SubscriptionEOT);
  `Subscription.php:1169-1172` returns WP_Error with no local cancel.
- `syncSubscriptionStates` marks completed at bill_count >= bill_times; one short shows the
  plan canceled/late.

## 5a. Charge-first lifecycle

- **Succeeded charge ⇒ order paid.** Subscription setup is background work (D-05).
- **Create fails after the charge:** keep the money, log, retry marker, cron retry on
  `fluent_cart/scheduler/five_minutes_tasks` (5 tries), each searching the gateway and
  adopting before creating; then one search-only check and a terminal marker. Never
  auto-refund. Retry window ends before the plan's start date (D-06, D-07).
- **Crash windows** (each needs a resume path): after charge / before create; after remote
  create / before our write (search + adopt); after our write / before activation; after
  activation / before order sync. One idempotent finalizer serves checkout, retry, sweep,
  webhook and resubmit.
- **Write order after create:** activation meta + `active_payment_method`, then
  `vendor_subscription_id` last as the done marker, under a per-sub lock, re-reading
  txn/order/sub inside it (D-08).
- **Already-succeeded redelivery reruns the order sync** — core pattern (Stripe
  `Confirmations.php`, PayPal `Processor.php`), no gateway helper (D-11).
- **Repair sweeps** cover marker and marker-less stuck rows, predicates in SQL before LIMIT.
  `syncOrderStatuses` reopens canceled/on-hold: skip those. Never rerun
  `recordManualRenewal` as repair (double `SubscriptionRenewed` emails).
- **Cached vendor customer ids** (`{gateway}_customer_id` meta) are not scoped to account or
  mode. Check the id exists (404 only ⇒ replace; a timeout keeps it) before charging with it
  (Square PR #40).
- **Start date:** real trial ⇒ after the trial; simulated trial
  (`is_trial_days_simulated`) ⇒ after one period (D-10). Use `addBillingInterval` for
  calendar months, never flat days.

- Marker `square_sub_create_retry` {transaction_id, payment_id, attempts, last_error,
  next_attempt_at, card_id, customer_id, plan_variation_id, card}. Carry every field forward on
  each attempt; dropping `card` skipped the final search [PR #33].
- Skip not-due markers before the tick cap (20). Count the attempt under the lock, before
  remote calls. A busy lock returns without counting.
- Stop when: order canceled/refunded; payment refunded/CANCELED/FAILED; start date passed; sub
  not in setup status; vendor id set; store-billed; renewal order.
- `calculateSubscriptionStartDate(..., ?int $from)` anchors on the original charge time.
- Recovery guards, re-read inside the lock: txn succeeded; non-renewal; order not
  canceled/refunded; sub in setup status, no vendor id, not store-billed; payment COMPLETED
  with no refund; start date in the future. `claimPendingSubscription` is an atomic
  `UPDATE ... WHERE status IN setup` [4d67106].
- `repairPaidTransactions` [PR #34]: pass 1 = succeeded txn, total > 0, last 7 days, order
  pending and not canceled, limit 20; pass 2 = marker-less pending subs. Predicates in SQL
  before LIMIT.

Verify: create-fail then sweep activates; crash after remote create adopts (no second sub);
`intended` fixture creates; stale customer replaced on 404 and kept on timeout.

## 5b. Payment-method switch and update

The methods below land with core PRs #3506 / #3510 (open on 2026-11-06); `method_exists`
before calling them from an addon.

- Capability lives on the gateway, default no: `canUpdateSubscriptionPaymentMethod`,
  `canSwitchSubscriptionPaymentMethod`, `getSwitchableSubscriptionPaymentMethods`. The model
  only delegates. No status lists or feature flags (D-23).
- Switch is automatic-only and free: trial days > 0 or block up front (D-24).
- Order: create new, verify, lock, write local, cancel old; old-cancel failure keeps the
  switch and logs via `cancelReplacedVendorSubscription` (D-25).
- Update by collection method is its own PR (D-27).

- Switch lock `GET_LOCK('fc_sub_switch_{id}', 5)` via lock/unlockPaymentMethodSwitch. Busy ⇒
  409 before any remote call. Re-read inside the lock; 409 if already switched [#3510: a
  double-click made two Stripe subs].
- Stuck-switch backfill: `DataBackfills`, `runKeysetChunks`, `markCompleted`,
  `stuck_switch_expire`. `incomplete_expired` cannot restart [#3520].
- `paymentMethodChangeTrialDays()` = ceil(days to next_billing_date) through
  `checkTrailDaysLoopHole`, shared with `hasPaidDaysLeft()`, so the button shows ⇔ the builder
  succeeds. `checkTrailDaysLoopHole` zeroes the trial when bill count lags age.
- On confirm, `canSwitchPaymentMethod($requirePaidDays = false)` once the new vendor sub
  exists.
- The controller gates on the real action, not the client `$reason`. `updatePaymentMethod`
  lacked a `canUpdatePaymentMethod()` gate.
- Replaced-agreement cancel retries hourly, gives up after 72. `cancelEarlierReplacements`
  cleans stray subs.
- Interface-only gateways fatal on abstract-only methods: guard with method_exists/instanceof.

## 6. Mode (test/live)

- An **existing** object (transaction, subscription, refund of a transaction) uses **its
  own** `payment_mode`, including writes. Only **new** objects use the store's current
  mode. Wrap provider calls in a `runInMode($mode)` style helper.
- Dashboard links read the object's mode: transaction `payment_mode`, subscription
  `$sub->order->mode` (no mode column). Mollie `MollieHelper::getTransactionUrl()`.

## 7. Settings and credentials

- Decrypt only the fields `beforeSettingsUpdate` encrypted — `Helper::decryptKey()` returns
  `false` for plaintext that happens to be valid base64. Keep an explicit field map.
- Verify credentials on save against the real sandbox once (`wp eval`); mocked HTTP can't
  catch a `false` serialized into a request body.
- Store per mode whatever the gateway verifies webhooks with (secret, PayPal `webhook_id`;
  none for Mollie's id-only re-fetch). Webhook URL format:
  `site_url('?fluent-cart=fct_payment_listener_ipn&method={slug}')`.

- PEM fields: private key as `password` (not sanitized), public key as `textarea`. A `text`
  field collapses newlines and breaks openssl.
- Stripe "apiKey should be a string" = empty publishable key for the active mode. Fixed in
  166015245f (1.3.26).

## 8. Checkout and payment confirmation

- Only the provider's final captured status is "paid" (Airwallex `SUCCEEDED`; not
  `REQUIRES_CAPTURE`).
- Confirm amount + currency + our uuid in metadata before marking a transaction succeeded.
- A 2xx whose body is not the expected shape is an error, never success.
- Re-submits reuse the draft order and its transaction meta; meta keys are gateway-prefixed,
  so never clear foreign keys on a method switch.
- Never set dynamic model attributes as a handoff (`$order->current_subscription = ...`) —
  re-query instead; a later `save()` binds the object as a column.
- Browser payment sheets (Apple Pay) need the user gesture preserved: no network round-trip
  between click and `show()`. Don't generalize to Google Pay/Link without a repro.

- Square webhook does not compare amount against total (open).
- Inbound `validateChargeCoversTransaction`: currency matches and paid >= stored total. Used on
  redirect verify, renewal webhook, refund webhook and resync.
- One confirm path: webhook, poll and return page call one confirm method under a per-txn lock,
  status re-checked inside.

## 9. Customer-visible text

- Only `invoice_no` appears in emails/subjects. Never `uuid` (bearer credential) or `id`
  (enumerable). No number when `invoice_no` is empty.
- Sanitize provider error messages before showing them to customers (strip URLs/ids).

## 10. Manual / offline modes

A manual mode (bKash personal wallet) is customer submits → admin reviews → mark as paid.
No gateway-API auto-verify bolted on.

## 11. Core defects that look like gateway bugs

The gateway charges whatever total core saved. Before blaming the gateway on an amount
mismatch, compare checkout total vs saved `order.total_amount` vs transaction vs remote.
Known core tax defects (2026-10 Airwallex release audit):
shipping tax follows product tax behaviour (C1), renewal copies parent tax rows (C2),
setup-fee discount reallocated after tax (C3). Report to core; don't patch in the gateway.

Open core and shared defects (do not copy these shapes into a new gateway):
- EOT remote cancel runs inside `recordRenewalPayment`'s open transaction. A rollback
  reverts local state while the gateway sub is already canceled. Cancel remote only after commit.
- Card update looks the sub up by the client-sent `vendor_subscription_id`
  (`UpdateCustomerPaymentMethod::update`). Use the verified subscription, never a request id.
- Authorize.Net's retry lock is a transient check-then-write, not atomic. Do not copy it;
  use an atomic constant claim (§3).
- Stripe `getSubscriptionUrl()` ignores `payment_mode`, so test links 404. Build dashboard
  links from the object's own mode (§6).
- `OrderService` sends `can_switch_payment_method` without the switchable-methods list.
  A new switch UI must read the gateway's switchable list, not the flag alone.

## 12. Locks, ORM and framework traps

- Lock order: webhook takes `fct_sq_evt_` then `fct_sq_sub_`. Checkout releases `fct_sq_txn_`
  before `fct_sq_sub_`. `$onFailure` cleanup runs under the sub lock.
- Import runs hold `GET_LOCK` around the whole run and recompute the page after locking. Reset
  decisions only at run start, inside the lock; use `forgetLogged()`.
- Reserve order ids with an auto-increment placeholder row, never max+1.
- WPFluent `where(col, null)` becomes whereNull and matches every NULL row
  (`Query/Builder.php:900`).
- SubscriptionMeta `[]` does not round-trip: delete the key instead.
- `AbstractPaymentGateway::has()` uses non-strict `in_array`.
- WPFluent: array meta is json-encoded; 0 affected rows can mean identical values;
  `affectingStatement` throws; single quotes in raw SQL; txn meta is JSON (`JSON_EXTRACT`, not
  LIKE); `whereIn` takes a subquery; no `when()`; `whereHas` is a correlated EXISTS.
- Classmap-authoritative autoloader does not load new class files in tests: dump autoload.
