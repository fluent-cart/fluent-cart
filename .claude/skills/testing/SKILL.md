---
name: testing
description: The single skill for ALL FluentCart testing — the fast regression gate (tests/wp-cli/, run on every code change) and the behaviour suites (tests/codeception/ unit, integration, functional). Use it whenever the user asks to write, plan, implement, run, fix, or review tests of any kind — "unit test", "integration test", "functional test", "REST endpoint test", "controller test", "Cest", "permission matrix", "test coverage", "run the tests", "test this service/model/route", or a `tests/codeception/Cases/*.md` spec. Also use it after ANY code change, because running the gate is mandatory before reporting work done. The skill decides which suite each test belongs in — the user never has to pick a suite up front.
---

# FluentCart Testing

## 0. Before anything else: did you change code?

**Then run the gate. This is mandatory, and it comes before you report the work
done — not before the PR.**

```bash
npm test -- wp-cli        # ~20s, must exit 0
```

A change is not finished until this is green. If it fails, that is your problem
to investigate — a failing gate is never "unrelated". Every committed case passes on
`develop`; if it fails after your change, you broke something.

**Changed a route? You must also update the manifests** —
`tests/wp-cli/smoke/routes.manifest.php`, `tests/wp-cli/permissions/routes.manifest.php`, and
`tests/wp-cli/inventories/public.php`. They pin source locations by `file:line`, so even
shifting a line fails the lint. That is deliberate: it is what stops a route from
silently losing its coverage.

## Two test systems, split by database

Tests are NOT all in one place, and the split is not historical accident — it is
**which database they run against**, which decides what each is allowed to do.

| | `tests/wp-cli/`: the gate | `tests/codeception/`: behaviour suites |
|---|---|---|
| Database | the **real** dev store, row counts protected | **disposable**, rebuilt per run |
| Can it write/destroy? | No — read-mostly by necessity | Yes — that is the point |
| Good for | breadth: every route answers, permissions, route drift, raw-SQL prefix, strict-SQL, real query shapes | depth: checkout, payments, refunds, subscriptions, full lifecycles |
| Run | `npm test -- wp-cli` (~20s) | `npm test -- codeception` (destructive to the test DB) |

Neither replaces the other. A full comparison of ~4,700 cases found exactly
**one** true duplicate. Never delete a test in one because "the other covers it"
without checking — what looks like overlap is usually breadth vs depth.

Extending the gate has its own mechanics (manifest pinning, exact-ID fixture
ownership, protected-count rules). **Read `tests/wp-cli/README.md` before adding
to `tests/wp-cli/`.** This skill does not repeat it. `tests/README.md` is the
human-facing map of every module.

Everything below this line is the **`tests/codeception/` doctrine** — where new
behaviour tests go. That workspace has its own Composer setup (PHP 8.1+ allowed;
plugin runtime stays 7.4). Tests run on local machines only — no CI — so speed
and determinism are features: a slow or flaky suite silently stops being run.

You (the AI) route each test to a suite. The user describes behavior to test;
they never need to choose unit vs functional.

## Routing — decide the suite per test, not per request

First: is this **new behaviour** (→ `tests/codeception/`, below) or a **broad
regression check** (→ the gate, see `tests/wp-cli/README.md`)? New behaviour is the
common case. Then, per behavior, in order:

1. **Can the logic run without WordPress?** (no WP functions, no DB, no models
   — pure math/parsing/transforms) → **Unit** (`tests/codeception/Unit/`, PHPUnit,
   milliseconds).
2. **Is the entry point an HTTP route?** (anything under `/fluent-cart/v2/...`
   or a frontend/webhook route — status codes, JSON shape, permissions,
   request-level side effects) → **Functional** (`tests/codeception/Functional/`,
   Codeception Cest, dispatched via `rest_do_request()`).
3. **Otherwise** — the entry point is a PHP method that needs WP and/or the DB
   (models, services, events, listeners, migrations) → **Integration**
   (`tests/codeception/Integration/`, PHPUnit `WPTestCase`).

One user request routinely produces tests in several suites — e.g. "test
coupons" yields Unit (discount math), Integration (CouponHandler + events), and
Functional (REST CRUD + apply + permissions). Route each line where it belongs
and say which suite each file landed in.

Rules of thumb:
- A calculator with a pure core and a thin WP wrapper → Unit for the core,
  Integration for the wrapper. Extracting that pure core is encouraged when
  touching a calculator anyway. Don't stub WP functions to force code into
  Unit — that tests the stubs.
- Permission logic at the service level (capability grants) → Integration;
  permission enforcement on a route → Functional.
- `tests/codeception/Integration/Http/` and `tests/codeception/Integration/Resources/` predate the
  Functional suite. About 200 of their assertions (tax, email notification and
  payment method settings, review filters, product partial update, order save)
  have no Cest yet, so they stay. New REST tests go to Functional; move an Http
  test to a Cest when you touch it.

## Suites at a glance

| Suite | Boots | Format | Base |
|---|---|---|---|
| `Unit` | Plugin autoloader only | `*Test.php`, `test_snake_case` methods | `Codeception\Test\Unit` |
| `Integration` | WP + plugin + MySQL, per-test transaction | `*Test.php`, `test_snake_case` | `WPTestCase`; schema tests `Tests\Support\DatabaseTestCase` (all DB helpers live there) |
| `Functional` | WP + plugin + MySQL | `*Cest.php`, `camelCase` methods | plain class + `FunctionalTester` actor |

```bash
cd tests/codeception
node bin/run-suite.mjs Unit                     # case-sensitive suite names
# Integration/Functional destructively reset the tests/codeception/.env DB (Integration
# truncates fct_*; Functional snapshots/restores EVERY table, materializing
# zzfcsnap_* snapshot copies in the test DB — TC-048) and refuse to launch
# without the exact sacrificial database named:
FCT_TEST_DB_ALLOW="<host>:<database>" node bin/run-suite.mjs Integration Integration/Models/OrderTest.php
FCT_TEST_DB_ALLOW="<host>:<database>" node bin/run-suite.mjs Functional Rest/Orders/CreateOrderCest:adminCanCreateOrderWithValidItems
vendor/bin/codecept build                       # after changing the actor/helpers
```

Prefer the `bin/run-suite.mjs` wrapper; bare `vendor/bin/codecept run` is also
guarded in-process since TC-047 (`DestructiveDbGuardExtension` aborts before
WPLoader connects unless `FCT_TEST_DB_ALLOW` names the exact host:database and
the loaded FluentCart copy is this repository).

Fresh machine: `composer install`, copy `tests/codeception/.env.example` → `tests/codeception/.env`
(DB credentials, `WORDPRESS_ROOT_DIR` — WPLoader uses the existing WP install),
create the test DB, `codecept build`. Integration bootstrap runs
`DBMigrator::migrate()` because activation hooks don't fire under WPLoader.

### Functional layout + actor

```
tests/codeception/Functional/Rest/{Domain}/      # admin REST, one Cest per use case (CreateOrderCest, not OrderControllerCest)
tests/codeception/Functional/Frontend/{Area}/    # public/customer routes
tests/codeception/Functional/Permissions/        # {Domain}PermissionsCest — split past ~300 lines
tests/codeception/Functional/Webhooks/           # gateway receivers (NOT YET BUILT — high priority)
```

Actor API (`tests/codeception/Support/Helper/Functional.php`): `loginAsSuperAdmin/Manager/
Worker/Accountant()`, `loginAs($role)`, `logout()`, `get/post/put/delete($route,
$data)` → `[status, body, response]`, `seeResponseCodeIs()`,
`seeResponseJsonMatchesSubset()`, `grabResponseJson()`. Since TC-048 the
module's own `_before` hook restores ALL state (DB snapshot, object cache,
runtime) before every test — new Cests do NOT call `resetFluentCartTables()`
(legacy Cests still may; it is a no-op while the snapshot is active). Routes
passed in full
(`/fluent-cart/v2/orders`). PHPUnit asserts in Cests: `use
PHPUnit\Framework\Assert;` + `Assert::assertX(..., 'message')` — `$I->assertX()`
does not exist. Cest skeleton: `references/cest-template.md`; full actor:
`references/helper-actor.md`.

## Specs — human-readable, one file per domain

Campaign specs live in `tests/codeception/Cases/{domain}.md` (legacy split under
`Cases/Integration/` and `Cases/Functional/` is archive — leave checked lines
alone). Every checkbox is one plain-English sentence a non-developer can read.
Implementation details (routes, columns, method signatures, status codes) stay
in the test body.

Tag each section heading with its routed suite so implementation is
deterministic while sentences stay readable:

```markdown
# Coupons

## Discount math (Unit)
- [ ] 1. A percentage discount never exceeds the order subtotal.

## Applying a coupon to an order (Integration)
- [ ] 2. Applying an expired coupon is rejected.
- [ ] 3. Applying a coupon records which order used it.

## Managing coupons from the admin (Functional)
- [ ] 4. Admin can create a coupon with valid input.
- [ ] 5. A worker without the "manage coupons" permission cannot create a coupon.
```

Functional sentences use human-role subjects (*Admin, Store manager, Worker,
Accountant, Customer, Logged-out visitor*) and outcome verbs (*can/cannot, is
rejected, is restocked, triggers a notification*). Unit/Integration sentences
describe system behavior. Worked functional example:
`references/case-template-orders.md`.

**Method ↔ sentence round-trip** (how "which method tests what" stays visible):
method name restates the sentence — `test_snake_case` for PHPUnit
(`test_applying_an_expired_coupon_is_rejected`), `camelCase` for Cests
(`workerWithoutManageCouponsPermissionCannotCreateCoupon`) — and the docblock
quotes the sentence verbatim with its `[N]`:

```php
/**
 * Spec: Cases/coupons.md [2]
 *   "Applying an expired coupon is rejected."
 */
```

Spec lifecycle: checkbox flips `[x]` only on a green, unskipped test; skipped/
tagged lines keep `[ ]` with the reason appended; a finished domain's spec is an
archive with no sync duty; small one-off tests need no spec at all.

## Coverage buckets for HTTP surfaces

When a domain has routes, walk these while drafting the spec (skip a bucket
only with an inline `<!-- skipped: reason -->`): **CRUD contract** (status
codes, shape, required-field rejection, filters, pagination) · **Authorization**
(each protected route × each role; the ROUTE INVENTORY comes from
`meta(['permissions' => ...])` extraction, but the EXPECTED allow/deny per
role comes exclusively from the independently reviewed, human-authored
contract `tests/codeception/Cases/permissions-contract.md` (not yet authored — writing
it, with human review, is the first deliverable of the permissions-matrix
campaign; do not write matrix tests before it exists) — never derived from the
metadata itself, which the runtime policy also enforces: deriving
expectations from it would self-certify missing or overly permissive
metadata. A privileged route missing policy/metadata, or missing a contract
row, is itself a failing test. Method in
`references/permissions-matrix.md`) · **Side effects**
(DB rows, events, activity, stock — assert response AND DB) · **Frontend/
public** (cart, checkout, customer area; webhooks must cover idempotency) ·
**Edge cases** (pagination bounds, cents rounding, GMT) · **Negative/security**
(injection-shaped input, nonce, cross-tenant access) · **Configuration matrix**
(one case per validator `in:` enum value, per `conditions.*` field, per
sanitized-field round-trip — grep `app/Http/Requests/{Domain}Request.php`
mechanically; this catches sibling enums human reading misses).

## Factories and shared setup

Factories in `tests/codeception/Support/Factory/` (27+ — check before creating), flow
builders in `tests/codeception/Support/Traits/`.

| Setup repeats | Lives |
|---|---|
| Once | Inline in the method |
| 2–3× in one file | Trait (or factory) in `tests/codeception/Support/` — never a private method; test files stay pure (owner rule 2026-07-16) |
| 2+ files, one object | Factory |
| 2+ files, multi-step flow | Trait |
| Factory exists | Call it — never duplicate or wrap |

Factories: immutable (`withAttributes()` clones), minimal defaults, cents via
`Helper::toCent()`, WP objects via WP factories, no events fired unless asked.
Traits build via factories (never via HTTP), return the object, carry no
assertions. **Never call another test method as setup** — tests are not
fixtures.

## Universal conventions

- Cents at the DB boundary (`Helper::toCent()`/`toDecimal()`, assert integers);
  GMT timestamps (`DateTime::gmtNow()`).
- Isolation: every test runnable alone, any order. Integration = transaction
  rollback; Functional = automatic committed-state snapshot/restore in the
  module `_before` (TC-048) — every table, object cache, runtime state; proven
  order-independent under Codeception `shuffle`. No per-Cest reset calls
  needed. Committed state is deliberate: webhook tests dispatch handlers in a
  separate PHP subprocess that cannot see parent-transaction fixtures.
- Real DB, no DB mocks. External HTTP always mocked via the `pre_http_request`
  filter (`references/external-http-mocking.md`) — never at SDK level, never a
  real gateway.
- Assert response AND DB on writes. Every assertion carries a message. Use the
  dedicated assertion (`assertContains`, `assertCount`, `assertArrayHasKey`,
  `assertStringContainsString`) — no reinvented `!== false` checks.
- Test files are PURE. Allowed members, exhaustively: test methods; the
  suite's lifecycle hooks (`setUp()`/`tearDown()` and
  `setUpBeforeClass()`/`tearDownAfterClass()` in the PHPUnit-based
  Unit/Integration suites; wp-browser's static
  `wpSetUpBeforeClass`/`wpTearDownAfterClass` in Integration only — they are
  `WPTestCase` fixtures and do not exist in the Unit suite; `_before`/`_after`
  in Cests and `Codeception\Test\Unit` classes); and `@dataProvider` methods, which must
  return literal data arrays with no logic. Nothing else — no helper or
  private methods of any kind; base class, factory, or trait per the table
  above, even for setup used only within one file. Keep files under
  ~500 lines (Integration) / ~300 (Cests); split by behavior, don't grow
  monoliths.
- Don't test WordPress itself.

## Skip policy — skips are forbidden (owner rule 2026-07-20)

Every committed test passes. `markTestSkipped` is not an accepted end state —
"covered by manual QA / code inspection / duplicate avoided / deferred" are
invalid forever. When a test can't pass as written, the fix is one of:

1. **Untestable production code is a testability bug — add the seam, same
   change.** Additive-only, no behavior change: runtime-cache reset methods
   for function/class statics (model: `CustomerResource::
   resetCurrentCustomerRuntimeCache()`, `TaxCalculator::resetCache()`),
   validation-injection filters for external services (model:
   `fluent_cart/tax/validate_eu_vat_number`). A seam unblocks whole
   families — always prefer it over deleting.
2. **External services are mocked, never skipped** — `pre_http_request` for
   HTTP, the service's injection filter for SOAP/SDK paths.
3. **`wp_send_json` / `wp_die` exit paths are testable** — the WP test suite
   converts `wp_die` to a `WPDieException`; buffer output, catch, assert on
   the JSON. Output-rendering paths: `ob_start()` capture.
4. **Order-dependent flake = isolation bug** — find the leaking state and add
   its reset seam (rule 1). Never skip, never `@runInSeparateProcess` around it.
5. **Spec sentence describes behavior that doesn't exist** — fix the spec and
   the test to the actual (correct) behavior, renaming the method to keep the
   name ↔ sentence round-trip, or delete the test honestly.
6. A genuine production bug is never papered over with a skip. The test stays
   red and the owner decides between a fix PR and deleting the test (see
   Failure triage).
7. **A test that needs a plugin to be absent asserts it** — the Integration
   suite loads only FluentCart, so `assertFalse(defined('FLUENTCRM'), ...)`
   holds unless another test leaks the constant. Model:
   `FluentCRMConnectTest`, `PermissionManagerTest::requireProAbsent()`.

## Failure triage

Red → investigate the TEST first: route path/verb vs route file; role vs
`meta(['permissions'])`; cents not dollars; GMT not local; `_before` ran;
factory fields complete; external HTTP mocked; right response key; re-run in
isolation (passes alone = isolation bug). Only when every rule-out fails, the
production code is wrong. Do not skip, tag, or loosen the test. Report the
symptom, the mechanism and the production `file:line` to the owner; the fix
lands in its own PR, or the owner deletes the test. Never auto-fix production
code from a test failure.

**Do NOT file GitHub issues without being asked.** A triage run once auto-filed
45 issues on the public tracker and they all had to be closed again — issues
notify people and are awkward to undo. Tell the user what you found and let
them decide what gets a ticket. Same rule for any outward-facing action:
pushes, PRs, comments, releases.

## Review gate — one pass per batch

After a domain/PR is green+triaged: run `/code-review` on the diff (or a
`codex:codex-rescue` review if available; neither → note "review pending", don't
block). Priorities: false positives (would it pass if production broke?),
missing side-effect asserts, wrong auth, any `markTestSkipped`, assertions
loosened to pass. Apply blocker findings once, re-run, done — no iteration
loops. Disagreement after one round → `CODEX-REVIEW-NEEDED:` note for a human.
Reviewers never propose production changes, style, architecture, or perf.

## Priorities (current gaps)

1. **Checkout + Cart depth.** `Frontend/Checkout/PlaceOrderCest.php` and
   `Frontend/Cart/PublicCartIngressCest.php` now exist — the ingress is covered,
   the matrix is not. Missing: validation shapes, guest-vs-user, double-submit
   idempotency, coupon interaction.
2. **Webhook ingress.** `tests/codeception/Functional/Webhooks/` is still empty. The gate
   tests Stripe/PayPal handler methods with canned payloads, but no Functional
   test dispatches a real webhook request. Note the gate already parked a
   finding here: Stripe accepts absent/wrong/malformed signatures.
3. Unit suite build-out (nearly empty — extract pure cores from calculators).
4. Tax → Reports/Settings/Email/Activity/Integrations.
5. **Port `Integration/Http` to Functional.** About 200 route assertions there
   (tax, email notification and payment method settings, review filters,
   product partial update, order save) have no Cest yet.

## References

`tests/codeception/` doctrine (this skill's subject):

- `references/cest-template.md` — Cest skeleton, naming round-trip examples
- `references/helper-actor.md` — full actor implementation
- `references/case-template-orders.md` — worked functional spec
- `references/permissions-matrix.md` — route × permission extraction
- `references/external-http-mocking.md` — `pre_http_request` patterns

Read these before you add to the gate:

| File | What |
|---|---|
| `tests/README.md` | the map: which module, which command, where a test goes |
| `tests/wp-cli/README.md` | tiers, filters, proof-of-catch commands, rules for a new gate case |

Terminal shortcut: `npm run test:help` prints every command and which suite it
belongs to.
