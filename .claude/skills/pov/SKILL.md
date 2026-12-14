---
name: pov
description: Give our point of view on a pasted finding (review comment, audit item, bug report, bot flag) read-only before fixing it. Verifies every claim against FluentCart source across both plugins, traces reachability, re-rates severity, and describes the minimal fix without applying it. Use when the user pastes a finding and asks "pov", "is this real", "check this finding", or before starting an issue fix.
user-invocable: true
argument-hint: [paste the finding]
allowed-tools: Read, Glob, Grep, Bash(git log:*), Bash(git show:*), Bash(git diff:*), Bash(git blame:*), Bash(git merge-base:*), Bash(git ls-files:*), Bash(git tag:*), Bash(gh pr view:*), Bash(gh pr diff:*), Bash(gh issue view:*), Bash(gh api:*), WebFetch, WebSearch
---

# POV — Check a Finding Before Fixing (read-only)

Prove or disprove a finding against the real code, rate what it actually is, and
describe the minimal fix. This is the step *before* an issue fix: its output decides
whether a fix is warranted and what shape it takes.

**Input:** the finding the user pasted with the invocation (`$ARGUMENTS` in Claude
Code; the user's message in Codex). If none was given, ask for it and stop.

## Hard constraints

- **Read-only.** Do not create, edit, move, or delete any file. Do not run anything that
  changes state: no installs, builds, tests, migrations, `wp` writes, or git writes. Do
  not open or comment on PRs/issues.
- Read with the file tools (Read/Grep/Glob, or `rg`/`sed -n` in Codex), never with shell
  redirection into a file, `sed -i`, or `find -delete/-exec`.
- **Do not apply the fix**, even a one-liner. Show it as a snippet in the reply.
- If the finding is urgent (unauthenticated, actively exploitable, destroys data or money),
  say so in the first line, but still do not act.

## 1. Pin down the claims

Split the finding into atomic, checkable claims: the sink, the missing guard, the
reachable entry point, the wrong value, the proposed consequence. The report's file
paths, line numbers, severity, and reasoning are hypotheses, not facts.

If a `.rag/` index exists in this plugin, check it first (`class-map.md`,
`method-index.md`, `route-map.md`, `hook-registry.md`); otherwise go straight to source.

## 2. Verify each claim against source

For every claim:

1. **Locate by symbol, not line number.** Open the file, confirm the code says what the
   report claims. Line numbers rot.
2. **Search both plugins.** Callers, listeners, and dispatchers routinely live in the
   other plugin. Grep the class name *and* its hook string:
   ```bash
   cd .. && grep -rn -e "ClassName" -e "hook_string" --include='*.php' \
     fluent-cart/app fluent-cart/api fluent-cart/boot fluent-cart-pro | grep -v /vendor/
   ```
   Never conclude "never called / nothing listens / unused" from one plugin.
3. **Trace reachability from the entry point outward.** For a UI path: JS call → literal
   URL → `app/Http/Routes/*.php` → controller → the *type-hinted* Request class (only its
   `rules()` run) → policy/`permissions` meta → Resource/Service → sink. For a webhook:
   IPN listener → signature/ownership check → handler. Note every guard on the way,
   including conditionally registered rules and earlier returns.
4. **Prove the bad input can arrive.** A hypothesized scenario must be reachable through
   the real gating (collection method, gateway, order mode, status). Unreachable ⇒ refuted.
5. **Check intent before calling it a bug.** `git blame` the flagged line and read the
   commit message. Behaviour that looks wrong is sometimes deliberate.
6. **Check the base branch.** Branches are cut from `develop`. Use `git show develop:<path>`
   to see what actually exists there; `git merge-base` before trusting a diff. An API
   that exists only on an unmerged branch does not exist.
7. **Check shipped vs unreleased.** For BC or deprecation claims, `git tag --contains
   <commit>` tells you whether a filter, method, or payload was ever released.
8. **Check the external contract.** For gateway behaviour (currencies, statuses, retry
   semantics, amounts), confirm against the gateway's official docs, not memory or a
   code comment.
9. **Check shared lineage.** Sibling gateways and copied helpers often carry the same
   shape. List where else it appears.

Mark each claim **confirmed**, **partly true**, or **refuted**, with the `file:line`
you verified it at.

### FluentCart traps that commonly make a finding wrong

- Tax-inclusive amounts: gateway charges compare against `recurring_total`, not `recurring_amount`.
- MoR orders keep gross ledger fields by design; net via `Order::netAmount()` only for refund/captured comparisons.
- Cron/scheduler code acts on local state. A harm that needs a missed webhook belongs to the IPN/resync path.
- Gateway cycle counters reset when the vendor subscription is replaced; local cycle is `Subscription::calculateBillCount()`.
- Transaction meta keys are gateway-prefixed; foreign keys are inert, not a leak.
- Gateway-module methods are internal; "BC break" on a rename is a question for the user, not a defect.
- A review bot's "must fix" is not evidence; neither is its suggested fix.

## 3. Re-rate it

State your own rating. The report's severity is an opinion.

- **Severity**: Critical / High / Medium / Low / Info / Not a bug, and why it differs from the report.
- **Preconditions**: unauthenticated, customer, admin, or needs a prior privileged action?
  Single step or chained? Practical, or theoretical (e.g. remote timing)? Concurrency
  required?
- **Blast radius**: what actually happens: wrong money, wrong status, data leak, fatal,
  cosmetic. Which stores: every store, only one gateway, only a given collection method.
- **Over/understated**: name exactly where the report is wrong (e.g. "needs admin first",
  "identifier isn't a secret", "path is unreachable for automatic subscriptions").

## 4. Minimal fix direction

- The smallest correct fix at the right layer (Service/Resource, not controller or model;
  Request class for input). Prefer a real fix over suppressing a warning.
- Show it as a short snippet. Respect PHP 7.4 (no `?->`, `match`, named args, union types).
- Implications: stored values, existing rows, released hooks/filters, REST payload shape,
  gate manifests (`tests/wp-cli/smoke/`, `tests/wp-cli/permissions/`) if a route changes.
- **The regression test** that would fail on current code: suite (Unit / Integration /
  Functional under `tests/codeception/`) and what it asserts. Describe it; do not write it.
- Siblings that need the same change, if the class of bug is wider than the instance.
  Only list siblings you verified, never "same shape probably affects X".

## 5. Report

Use this shape, terse:

```
Verdict: <real | partly real | not a bug> · <severity> · <fix now | fix later | drop>

Claims
1. <claim> — confirmed/partly/refuted — <file:line> — <one-line evidence>
...

Reachability: <entry point → guards → sink, or why it can't be reached>
Rating: <severity, preconditions, blast radius, where the report over/understates>
Fix: <snippet + where it goes>
Test: <suite + assertion that fails today>
Siblings: <verified list, or "none found">
Unverified: <anything you could not check and why>
```

Stop after the report. Do not offer to apply or ask to proceed: the user says "apply"
or "fix it" when they want changes, and the normal issue-fix workflow (failing test
first, then fix, then `npm test -- wp-cli`) takes over from there.
