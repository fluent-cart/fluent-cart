# Gateway Audit Workflow

Companion to `REFERENCE.md` (how to build) and `HARDENING.md` (rules from incidents).

Use for a security/correctness review of an existing gateway, or when fixing findings
from a reviewer (human or bot).

## Per finding

1. **Reproduce against the code path.** Read the handler, its callers, the resync path and
   existing tests. State: real / not real / real but intentional.
2. **Check intent before "fixing".** `git blame` the line; read the commit message. A
   "Must fix before merge" label is not proof (e.g. showing inactive gateways was
   intentional).
3. **Check what the other gateways do.** Grep the same concern across every gateway in
   both plugins and addons. If all gateways behave the same way, the fix belongs in core
   or the finding is a design decision — reply with the comparison table instead of
   inventing a gateway-only mechanism.
   ```bash
   cd wp-content/plugins
   grep -rn "<symbol or hook>" --include='*.php' fluent-cart/app fluent-cart-pro/app \
     *-for-fluent-cart/includes | grep -v /vendor/
   ```
4. **Prove reachability before guarding.** Trace how the feared input could arrive. A guard
   correlated with the failure it protects is worse than none.
5. **Design the fix from the code**, using the reviewer's suggestion as one input only.
6. **Regression test that fails on the old code** (wp-browser Integration). Pin status codes,
   not just bodies.
7. **Verify facts against provider docs/sandbox** and record them in the gateway's
   `dev-docs/<gateway>-api-facts.md` with the date verified.

## Claims that need a grep of BOTH plugins first

"Never dispatched", "nothing listens", "no caller", "unused". Search the event class name
**and** its hook string. For events, read `beforeDispatch()`/`afterDispatch()` too — an
event with `$listeners = []` can still act.

## Branch, commit, PR

- Base `develop` unless the user names another (audit chains branch from the previous
  unmerged audit PR of the same gateway).
- Stage explicit paths only. Never `config/app.php`, `vendor/composer/autoload_*.php`,
  `dev-docs/**`.
- Before push and PR: `git diff --name-only origin/develop...HEAD`.
- Pre-push PHPStan/PHPCS failure: fix the root cause, never `--no-verify`.
- Title: `[Gateway Audit] fix(<gateway>): <summary>` for every audit finding.
- PR reviewer notes: unreleased code ⇒ no migrations; list known gaps that need core
  (e.g. refund idempotency key, refund reversal) so bots stop re-flagging them.

## Replying to a reviewer

- Confirm or refute with the traced path.
- When intentional: name the shared contract and list how each other gateway behaves.
- State any remaining gap honestly and what would close it.
- Reply inline: `gh api -X POST repos/<org>/<repo>/pulls/<n>/comments/<id>/replies -f body=...`

## Audit checklist

Walk `HARDENING.md` sections 1–10 against the gateway:

- [ ] currency support exact-set + wire formatter per gateway docs
- [ ] amount comparisons use `recurring_total`; MoR uses `netAmount()`
- [ ] idempotency keys derived from local entity; refund key scheme
- [ ] webhook: `$_SERVER` headers, signature, envelope shapes, re-fetch, state-matches-event
- [ ] ownership gate on every pull tier; vendor id sanitized
- [ ] dedup: atomic constant claim, duplicate ⇒ 200, release on throw, immutable key, no TTL
- [ ] lock scope matches mutated row
- [ ] refund contract: id/WP_Error only; webhook via `createOrRecordRefund`; failed ⇒ log
- [ ] subscription: no remote cycle counter; status classification; EOT; activation dispatch
- [ ] mode: existing object uses own mode
- [ ] settings: decrypt only encrypted fields; sandbox credential check
- [ ] confirmation: final status only; amount/currency/uuid check; zero-due setup guarded
- [ ] customer text: `invoice_no` only
- [ ] subscription guards accept `[pending, intended]` (DECISIONS D-09)
- [ ] charge-first: create failure keeps the money, cron retry with search-and-adopt, no refund (D-05, D-06)
- [ ] Charge-first: `vendor_subscription_id` written last, under a lock (D-08)
- [ ] crash between charge and create resumes on redelivery or sweep (HARDENING §5a)
- [ ] Credentials tested once against the real sandbox; `pre_http_request` mocks cannot catch
      request-body bugs.
- [ ] Real sandbox/browser QA before release.
- [ ] No-sandbox gateway: offline round trip (signed, unsigned, wrong serial, stale, tampered,
      502), test-connection on save, redacted API log.
- [ ] Paddle-style gate: unsigned `transaction.paid` in live mode ⇒ 401.
- [ ] Fixtures go through checkout, relative dates, real-shaped ids; unique ids per test
      (`'SUB_'.wp_generate_uuid4()`).
- [ ] Test output redirected to a file; failure names compared against the baseline.
- [ ] No live credentials in a ticket or email.
- [ ] `scan-gateway.sh <addon dir>` clean, or each hit marked `scan-ok: <reason>`

## Learn from every run

A refuted finding, a user correction, or a design choice made during the audit goes into
`DECISIONS.md` (next number) in the same task. A pattern a grep can catch goes into
`scan-gateway.sh` instead.
