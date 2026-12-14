# Functional Helper Actor

API reference for `Tests\Support\Helper\Functional` — the Codeception module
exposing `$I->...` methods inside Cests. It wraps `rest_do_request()` with
auth + nonce + per-dispatch cleanup.

**Source of truth: `tests/codeception/Support/Helper/Functional.php`.**
This doc used to embed the full implementation; it drifted, so now it states
the contract only — read the source for bodies.

## Per-test isolation (TC-048) — automatic, no Cest code

The module's `_before` hook runs ahead of every test method and every Cest's
own `_before`:

- First call in the process: seeds the five standard users
  (`fc_func_super_admin`, `fc_func_customer`, `fc_func_manager`,
  `fc_func_worker`, `fc_func_accountant`), then captures the baseline —
  every DB base table copied to `zzfcsnap_*` tables (after truncating
  `fct_*` / `actionscheduler_*` leftovers) plus a warm object-cache copy
  (`Tests\Support\Isolation\DbStateSnapshot` / `ObjectCacheSnapshot`).
- Every later call: restores any table whose batched `CHECKSUM TABLE` or
  auto_increment counter drifted (WordPress core tables included), restores
  the object cache, and resets runtime state (`WpRuntimeReset`:
  superglobals, `WP_Roles`, current user, plugin request-memos).

Restoration is committed-state (no transactions) so future webhook tests can
dispatch handlers in a separate PHP subprocess. Order-independence is proven
by shuffled runs; user and row IDs are deterministic across any order.

`resetFluentCartTables()` still exists for the ~118 legacy Cests that call it
in `_before`, but it is a no-op while the snapshot is active — new Cests do
not call it.

## Auth

| Method | Contract |
|---|---|
| `loginAsSuperAdmin(): int` | WP administrator (`fc_func_super_admin`); returns user id |
| `loginAsManager() / loginAsWorker() / loginAsAccountant(): int` | Subscriber + `_fluent_cart_admin_role` meta + FluentCart admin cap |
| `loginAs(string $fcRole): int` | Any of `super_admin`, `customer`, `manager`, `worker`, `accountant` |
| `logout(): void` | `wp_set_current_user(0)` + FluentCart user-cache refresh |

Logins are pure reads (users pre-seeded in the baseline). Each login also
refreshes `Helper::getCurrentUser(true)`.

## REST dispatch

| Method | Contract |
|---|---|
| `get/post/put/delete(string $route, array $params = []): array` | Returns `[status, body_array, response_object]`; route passed in full (`/fluent-cart/v2/orders`) |

Every dispatch simulates a fresh HTTP request: resets the WPFluent request
instance, clears nonce globals, clears the WPFluent route-parameter cache
(TESTABILITY-DEBT #3 workaround), and calls
`CustomerResource::resetCurrentCustomerRuntimeCache()` (the TC-048 seam for
TESTABILITY-DEBT #2). Authenticated mutating requests get a fresh
`X-WP-Nonce` automatically.

## Assertions / response access

| Method | Contract |
|---|---|
| `seeResponseCodeIs(int $expected)` | Includes response body in the failure message |
| `seeResponseJsonMatchesSubset(array $subset)` | Recursive subset match with path-aware messages |
| `grabResponseJson(): array` / `grabResponseStatus(): int` | Last dispatch's decoded body / status |

Everything else asserts via `PHPUnit\Framework\Assert` inside the Cest —
`$I->assertX()` does not exist.

## DB helpers

| Method | Contract |
|---|---|
| `resetFluentCartTables()` | Legacy; no-op under snapshot isolation (see above). Fallback path re-checks `DestructiveDbGuard` then truncates `fct_*` |
| `purgeFluentProductPosts()` / `countFluentProductPosts()` | fluent-products CPT rows in `wp_posts` |
| `countProductDetails()` / `countProductVariants()` | Row counts in `fct_product_details` / `fct_product_variations` |

## Stock listeners

`armStockListeners()` / `disarmStockListeners()` — bypass the boot-time
`stock_management` module gate for a single test; always pair arm in the test
with disarm in `_after`. See the source docblocks for the full rationale.
