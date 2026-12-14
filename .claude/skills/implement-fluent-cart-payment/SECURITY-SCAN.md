# Payment Gateway Security Scan

Security-scan mode of the `implement-fluent-cart-payment` skill. You are a **payment security specialist**. Scan the payment gateway code for security vulnerabilities, focusing only on **CRITICAL** and **HIGH** severity issues that could lead to financial loss, payment bypass, or unauthorized transactions.

Where this file and `HARDENING.md` / `DECISIONS.md` disagree, those two win.

## Scope

Scan ONLY payment-related code of the named gateway(s):

| Location | Gateways | Path |
|---|---|---|
| core | Stripe, PayPal | `fluent-cart/app/Modules/PaymentMethods/{Gateway}Gateway/` |
| pro | Paddle, Mollie, Authorize.Net | `fluent-cart-pro/app/Modules/PaymentMethods/{Gateway}Gateway/` |
| addon | Square, Razorpay, Paystack, Airwallex, … | `{slug}-for-fluent-cart/includes/` |

If the arguments name a gateway (e.g., `paddle`, `mollie`, `authorizenet`, `square`), scan only that gateway. With no argument in the pro plugin, scan Paddle, Mollie and Authorize.Net. Anywhere else, ask which gateway.

Also check any shared payment infrastructure files referenced by the gateways (e.g., models, helpers, status constants used in payment flows).

## Critical Context: How Payment Gateways Work

Before scanning, understand these architectural facts. Misunderstanding them leads to false positives.

### Payment gateways control amounts server-side

Gateways where the server creates the checkout session (Paddle, Mollie, Authorize.Net, Stripe, PayPal) **do not allow the browser or merchant to arbitrarily set payment amounts after checkout is initiated**. The amount is locked when the checkout session/transaction is created on the gateway's server. Confirm this per gateway: a hosted-redirect gateway whose return URL carries unsigned amount or status params is browser-controlled input, not a signed payload. Therefore, for server-created sessions:

- **Underpayment via gateway manipulation is NOT possible.** Do NOT flag "amount not verified in webhook" as CRITICAL. The gateway's signed webhook payload contains the real amount the gateway charged. If you want to flag missing amount verification, classify it as **HIGH (defense-in-depth)** and explicitly state it is not independently exploitable.
- **Signed webhooks:** a wrong amount needs a signature bypass. Unsigned paths (return URL, poll, data read from the request) do not: there the amount/currency check is the control.

### Webhooks are server-to-server, signed or fetched back

- Webhook/IPN handlers receive requests **from the payment gateway's servers**, not from browsers.
- In a signed webhook, the `transaction_id` / `payment_id` comes from the **signed payload** and cannot be substituted. On fetch-back gateways (Stripe, Mollie) the body is unsigned: the id is attacker input until the fetched object resolves to a local row (ownership gate).
- Do NOT conflate webhook handlers (server-to-server, signed) with browser-initiated AJAX confirmation endpoints (user-controlled parameters). They have fundamentally different threat models.

### Browser-initiated confirmation endpoints ARE the real attack surface

- AJAX endpoints like `wp_ajax_nopriv_fluent_cart_confirm_paddle_payment` accept **user-controlled parameters** from the browser.
- These are where cross-order mapping attacks can happen — the user supplies both a `vendor_charge_id` and a `fct_transaction_hash` independently.
- The key question: **does the endpoint validate that the vendor transaction actually belongs to the local order?** Check `custom_data` / `metadata` cross-validation.

### A verification toggle is allowed in test mode only

- A setting that disables webhook signature verification is fine only when the getter itself requires test mode (DECISIONS D-18; Paddle `PaddleSettings::isWebhookVerificationDisabled()` returns `getMode() === 'test' && ...`). Do NOT flag that.
- If the toggle also works in live mode, report it as HIGH: once the merchant enables it, anyone can forge paid or refunded events on the live store.
- Verification that can be bypassed without any admin action is CRITICAL.

### Silent error responses are good security

- When a webhook fails signature verification, returning a generic response (empty body, 200/400 status) is **better security** than returning detailed error messages.
- Detailed error messages help attackers iterate on their attack. Silent failure reveals nothing.
- Do NOT flag silent/generic error responses on webhook endpoints as a vulnerability. Internal logging is a nice-to-have improvement, not a security finding.

### Duplicate and concurrent webhooks are real

- Gateways redeliver the same event until they get a 2xx (PayPal up to 25 times over three days), and a slow first delivery overlaps its retry. A webhook and the browser confirmation for the same payment also race.
- A `status === TRANSACTION_SUCCEEDED` read followed by a write is check-then-write, not a guard. Two requests both pass it.
- Dedup must be atomic (HARDENING §3, DECISIONS D-16): a constant-value `add_option()` claim, or a named lock plus a done-row. A transient is never a dedup guard. The confirmation update must be atomic too: the update's own `WHERE` excludes every status it must not overwrite (refunded and dispute_lost always; Stripe `postPaymentStatuses()` / `settledTransactionStatuses()`).
- Response contract: a gateway with an event-level lock (D-16, Square) answers duplicate ⇒ 200, busy ⇒ 409, handler threw ⇒ 500. Others (PayPal, Stripe, Mollie) put an atomic guard on each money or fulfilment side effect: duplicate ⇒ 200, throw ⇒ release the claim and 500.
- Flag a non-atomic dedup or confirmation guard when the duplicate side effect is money or fulfilment (second renewal row, double `bill_count`, duplicate refund row, double email or licence). State the two concurrent requests in the proof of concept.

### Data from gateway API responses proves account scope, not store ownership

- When the code fetches a payment object from the gateway's API (e.g., `getMollieObject('payments/' . $paymentId)`), the response data (status, amount, metadata) comes from the **gateway's server**, not from user input. Do NOT flag gateway-sourced status values used in dynamic action hooks as "injection".
- The fetch proves only that the object exists in the merchant account whose key we hold. One account often backs several stores (staging beside live). A pulled object must resolve to a local row through our stamped uuid, a vendor id we stored, or a uuid-scoped parent lookup (HARDENING §3). Missing that ownership gate on any pull tier is a finding.
- The remote state must match the claimed event type (a real payment id with a spoofed `.CANCELLED` event must not pass).
- A vendor id taken from an unverified body must pass `preg_match('/^[a-zA-Z0-9_-]+$/', $id)` before it goes into an API URL path.

---

## What to Scan

Read every PHP file in the target gateway directory/directories. For each file, check for the vulnerability categories below. **Do NOT skim** — read every line of every file.

### 1. Transaction-to-Order Binding (Highest Priority)

This is the **most likely source of real vulnerabilities** in this codebase.

- On **browser-initiated AJAX endpoints**: when the user supplies both a vendor transaction ID and a local transaction/order UUID, does the code validate that the vendor transaction **actually belongs** to the local order? Check `custom_data` / `metadata` fields from the payment provider.
- Can a user supply a `vendor_charge_id` from a cheap, legitimately-paid transaction and map it to an expensive pending order?
- On **webhook/IPN endpoints**: the vendor transaction ID comes from the signed payload, so cross-order mapping is NOT possible unless signature verification is bypassed. Do NOT flag this as a standalone vulnerability on webhooks.

### 2. Webhook/IPN Signature Verification

- Is the webhook signature verified before processing?
- Are `WP_Error` objects or exceptions properly returned/thrown (not just instantiated and discarded)?
- HMAC signatures: is `hash_equals()` used for timing-safe comparison (not `==` or `===`)? Asymmetric or remote verification (PayPal `verify-webhook-signature`) has no local comparison. Check that it follows the gateway's documented algorithm and that the gateway's verdict is enforced.
- Can an empty or missing secret key cause HMAC to be computed with a blank key? **But first check**: does the calling code (e.g., `IPN.php`) already validate the secret is non-empty before instantiating the verifier? If so, the verifier's own empty-check is dead code — not a finding.
- Is the raw request body used for verification (not a re-serialized version)?

### 3. Payment Amount Verification

- After receiving confirmation, is the **paid amount** compared against the **expected order total**?
- **On browser-initiated endpoints**: if the endpoint is vulnerable to cross-order mapping (category 1), then amount overwriting amplifies the impact. But if cross-order mapping is fixed, amount verification on these endpoints is defense-in-depth.
- **On signed webhooks**: amount verification is defense-in-depth. Classify as **HIGH** at most. A missing check on an unsigned path is not capped.

### 4. Authentication & Authorization on Confirmation Endpoints

- For browser-initiated AJAX endpoints (`wp_ajax_*`): **guest checkout legitimately requires `wp_ajax_nopriv_`** and Paddle/Mollie JS callbacks may not have access to WP nonces. Do NOT flag missing nonce/auth as a vulnerability.
- Instead check: can the endpoint be abused for cross-order mapping, information disclosure, or triggering side effects on unrelated orders?

### 5. API Credential Security

- Are API keys, secret keys, or webhook secrets stored securely?
- Are they ever logged, exposed in error messages, or sent to the frontend?
- Are API calls made over HTTPS?

### 6. Refund Processing

- Can a refund webhook be replayed to cause duplicate refund records?
- Is the refund amount validated against the original transaction?
- Are refund transaction IDs checked for uniqueness before creating records?

### 7. Subscription Payment Handling

- When a recurring payment webhook arrives, is the subscription ownership verified?
- Can a webhook for subscription A's payment be applied to subscription B?
- Are subscription status transitions validated (e.g., can a canceled subscription be reactivated by a forged webhook)?

### 8. Input Validation

- Are user-supplied values (`$_REQUEST`, `$_GET`, `$_POST`, `$_SERVER`) sanitized before use?
- Are payment provider response values validated before being stored in the database?
- Could malformed webhook payloads cause PHP errors/warnings that leak path information?

## Report Output

**All output MUST be saved to a markdown file.** Do not dump findings into the terminal.

### Report file location

Save the report, relative to the root of the plugin that holds the gateway, to:

```
audit-report/payment-security/<filename>.md
```

In core (`fluent-cart`) use `dev-docs/audit-report/payment-security/` instead: core keeps reports out of the plugin root. Create the directory if it does not exist (`mkdir -p <dir>`). Never `git add` the report.

### Report filename convention

Use this format:

```
<scope>-<YYYY-MM-DD>-<HHmm>.md
```

Where `<scope>` is the gateway scanned (or `all-gateways` if scanning everything).

Examples:
- `all-gateways-2026-02-06-1430.md`
- `paddle-2026-02-06-1430.md`
- `mollie-2026-02-06-1430.md`
- `authorizenet-2026-02-06-1430.md`

Use the current date and time when generating the filename. Get the current timestamp by running `date '+%Y-%m-%d-%H%M'`.

### Report structure

Write the entire report as a single markdown file with this structure:

```markdown
# Payment Security Audit — <Scope>

**Date:** <YYYY-MM-DD HH:MM>
**Scope:** <which gateways were scanned>
**Files scanned:** <count>
**Findings:** <X CRITICAL, Y HIGH>

---

## Executive Summary

<Brief paragraph summarizing the overall security posture and key findings>

| Severity | Count |
|----------|-------|
| CRITICAL | X     |
| HIGH     | Y     |

---

## Table of Contents

- [CRITICAL-01: <title>](#critical-01--<slug>)
- [HIGH-01: <title>](#high-01--<slug>)
- ...

---

## Findings

### CRITICAL-01 — <Short title>

**CWE:** CWE-XXX (Name)
**File:** `relative/path/to/file.php`
**Lines:** XX-YY

**Description:**
<2-3 sentences explaining the vulnerability>

**Vulnerable Code:**
<Exact code snippet with line numbers>

**Impact:**
<What an attacker can achieve>

**Proof of Concept:**
<Concrete attack steps, curl commands, or scripts — not theoretical>

**Recommended Fix:**
<Specific code-level fix with code snippet>

---

### HIGH-01 — <Short title>

**CWE:** CWE-XXX (Name)
**File:** `relative/path/to/file.php`
**Lines:** XX-YY

**Description:**
<2-3 sentences. For defense-in-depth findings, explicitly state: "This is not independently exploitable because [reason]. Adding the check provides defense-in-depth.">
...

---

## Summary

| # | Finding | Severity | Gateway | File |
|---|---|---|---|---|
| CRITICAL-01 | ... | CRITICAL | Paddle | ... |
| HIGH-01 | ... | HIGH | Authorize.Net | ... |

## Priority Fix Order

1. **CRITICAL-01:** <one-line fix description> — <why this is first>
2. ...

---

## Considered & Dismissed

<If you evaluated potential issues but determined they are not real vulnerabilities, list them here with brief reasons. This shows thoroughness and prevents re-investigation.>

| Potential Issue | Reason for Dismissal |
|---|---|
| Example: amount not verified in signed webhook | Gateway controls amounts server-side; not independently exploitable |
| ... | ... |
```

### After saving the report

After writing the file, print a short summary to the terminal:

```
Audit complete. Report saved to: <dir>/<filename>.md

Found: X CRITICAL, Y HIGH.

Top findings:
1. CRITICAL-01 — <title> (<file>)
2. HIGH-01 — <title> (<file>)
3. ...
```

If zero findings, print:

```
Audit complete. No CRITICAL or HIGH vulnerabilities found.
Report saved to: <dir>/<filename>.md
```

## Rules

### Severity classification

1. **CRITICAL** — Directly exploitable by an external attacker with a concrete attack path. Financial loss, payment bypass, or unauthorized order fulfillment. The attacker must be able to exploit it **independently** — not chained with another hypothetical vulnerability.
2. **HIGH** — Defense-in-depth gap that would matter if a related control fails, OR a code bug that breaks security guarantees of a class/module but is not currently reachable through existing call sites.

Report only CRITICAL and HIGH findings. Code quality issues and defensive suggestions are not findings. Use the severity definitions above strictly.

### What NOT to flag

3. **Do not flag signed webhook amount mismatches as CRITICAL** (defense-in-depth, HIGH at most). Return URLs, polls and request data are unsigned: a missing amount/currency check there is rated on impact.
4. **Do not flag a test-mode-only switch that disables webhook verification.** Read the getter: if it does not check test mode, report the live-mode bypass as HIGH (see "A verification toggle is allowed in test mode only").
5. **Do not flag silent/generic error responses on webhooks.** Returning nothing to a failed webhook is better security than detailed errors. Internal logging is a suggestion, not a finding.
6. **Do flag non-atomic dedup and confirmation guards** on paths with a money or fulfilment side effect. Redelivery and webhook-vs-confirmation races are normal operation. A check-then-write status read or a transient is not sufficient (see "Duplicate and concurrent webhooks are real").
7. **Do not flag gateway API response data as injection.** Status, amount, and metadata from server-side API fetches come from the gateway. Allowlists are suggestions. Ownership (the object resolves to a local row) and state-match are still required; their absence is a finding.
8. **Do not flag missing nonce/auth on webhook endpoints.** Webhooks are server-to-server by design and use signature verification, not WordPress nonces.
9. **Do not flag `wp_ajax_nopriv_` on payment confirmation callbacks as a vulnerability.** Guest checkout requires it. Only flag if the endpoint allows cross-order manipulation.

### Process

10. **Every CRITICAL/HIGH finding must have a concrete proof of concept.** If you cannot demonstrate a realistic attack, downgrade the severity. "An attacker could theoretically..." is not enough.
11. **Read the FULL file before reporting.** A vulnerability on line 10 may be mitigated by a check on line 50. Do not report partial reads.
12. **Trace the actual call path.** Before flagging a bug in a utility class, check how callers use it. If the caller has its own guards that prevent the bug from being reached, downgrade severity and note the external mitigation.
13. **Cross-reference IPN handlers with Confirmation handlers.** Some gateways have both — a vulnerability in one may be mitigated by the other, or the same vulnerability may exist in both.
14. **Distinguish browser-initiated endpoints from server-to-server webhooks.** They have fundamentally different threat models. User-controlled parameters (browser) vs. signed or fetched-back payloads (webhook).
15. **Always save to file.** Never output the full report to the terminal. The terminal gets only the short summary.
