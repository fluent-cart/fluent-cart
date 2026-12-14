# Permissions Matrix

The permissions matrix is the single largest leverage point in the functional suite. One file (`SuperAdminMatrixCest.php` etc.) can cover hundreds of role × action combinations.

The case file follows the same plain-English rule as every other functional case file: each checkbox is a sentence describing what a given role can or cannot do. The role × action grid lives **above** the checkboxes as a quick-scan table for human readers; the checkboxes themselves drive the Cest methods.

## How permissions are declared

In `app/Http/Routes/api.php`, every protected route attaches policy + capability metadata:

```php
$router->get('orders', [OrderController::class, 'index'])
    ->withPolicy('OrderPolicy')
    ->meta(['permissions' => ['orders/view']]);

$router->post('orders/{id}/refund', [OrderController::class, 'refund'])
    ->withPolicy('OrderPolicy')
    ->meta(['permissions' => ['orders/refund']]);
```

`OrderPolicy::hasRoutePermissions()` reads the `permissions` array and checks the current user's caps.

**The trust-boundary rule (read this before extracting anything):** the same
`meta(['permissions'])` the extractor reads is what the runtime policy
enforces. Expected allow/deny outcomes must therefore NEVER be generated from
it — a route with missing or overly permissive metadata would generate a
matching permissive expectation, and the authorization regression would pass
its own test. Expectations come exclusively from the independently reviewed,
human-authored security contract `tests/codeception/Cases/permissions-contract.md`
(kanban TC-600): one allow/deny row per route × role, written from what each
role SHOULD be able to do, approved by a human in its own PR. Extraction
supplies only (a) the endpoint inventory and (b) failing conditions — a
privileged route with no policy or no permissions metadata fails the matrix
run, and an inventoried route with no contract row fails it too. Runtime
behavior (actual per-role dispatch results) is then asserted against the
contract, so metadata drift in EITHER direction — too strict or too loose —
surfaces as a red test instead of self-certifying.

## Extracting the route inventory

Generate the INVENTORY (which routes exist, what metadata they carry) from the
route definitions, then commit the result. Do not generate expectations from
it — those are hand-authored in the contract, per the trust-boundary rule
above.

### Approach 1 — Runtime extraction (recommended)

Boot WordPress + FluentCart inside a one-off script and ask the router for its registered routes:

```php
$routes = fluentCart('router')->getRoutes(); // adjust to actual API
foreach ($routes as $route) {
    $method      = $route->getMethod();
    $uri         = $route->getUri();
    $perms       = $route->getMeta('permissions') ?? [];
    $permsType   = $route->getMeta('permissions_type') ?? 'all';
    // emit one row per route
}
```

Output format: one row per route — method, URI, policy, declared permissions.
Save to `tests/codeception/Cases/Functional/_routes.generated.md` — the underscore prefix
marks it as generated. This file is the inventory the contract is checked
against for completeness; it carries no expected outcomes.

### Approach 2 — Static extraction

If runtime extraction is awkward, parse `app/Http/Routes/api.php` with PHP's `token_get_all()` looking for `meta(['permissions' => ...])` calls. Less robust because string literals can be split across lines. Prefer Approach 1.

## The contract file format

`tests/codeception/Cases/permissions-contract.md` (the human-authored security contract)
has two parts. Both are AUTHORED, not generated: the extractor's inventory
tells you which routes need rows; a human decides — and a human reviewer
approves — what each role gets.

### Part 1 — Quick-scan grid (reference only, not driven by tests)

A table that lets a human see the whole permission landscape at a glance. ✓ = allowed, ✗ = denied, — = not applicable / no auth needed.

```markdown
# Permissions

## Quick-scan grid

| Action                         | Admin | Store manager | Worker | Accountant | Guest |
|--------------------------------|:-----:|:-------------:|:------:|:----------:|:-----:|
| List orders                    |   ✓   |       ✓       |   ✗    |     ✗      |   ✗   |
| View a single order            |   ✓   |       ✓       |   ✗    |     ✗      |   ✗   |
| Create an order                |   ✓   |       ✓       |   ✗    |     ✗      |   ✗   |
| Update an order                |   ✓   |       ✓       |   ✗    |     ✗      |   ✗   |
| Delete an order                |   ✓   |       ✗       |   ✗    |     ✗      |   ✗   |
| Refund an order                |   ✓   |       ✗       |   ✗    |     ✓      |   ✗   |
| List products                  |   ✓   |       ✓       |   ✓    |     ✗      |   ✗   |
| Create a product               |   ✓   |       ✓       |   ✗    |     ✗      |   ✗   |
| ...                            |       |               |        |            |       |
```

### Part 2 — Cases (drive the Cest methods)

One sentence per role per action. Reads naturally. These are the lines the Cest methods correspond to.

```markdown
## Orders
- [ ] 1. Admin can list orders.
- [ ] 2. Store manager can list orders.
- [ ] 3. Worker cannot list orders.
- [ ] 4. Accountant cannot list orders.
- [ ] 5. Logged-out visitor cannot list orders.

- [ ] 6. Admin can create an order.
- [ ] 7. Store manager can create an order.
- [ ] 8. Worker cannot create an order.
- [ ] 9. Accountant cannot create an order.

- [ ] 10. Admin can delete an order.
- [ ] 11. Store manager cannot delete an order.

- [ ] 12. Admin can refund an order.
- [ ] 13. Accountant can refund an order.
- [ ] 14. Store manager cannot refund an order.
- [ ] 15. Worker cannot refund an order.

## Products
- [ ] 16. Admin can list products.
- [ ] 17. Worker can list products.
- [ ] 18. Accountant cannot list products.
- [ ] 19. Admin can create a product.
- [ ] 20. Worker cannot create a product.
...
```

## Driving Cest from the contract

Each role gets one Cest. The Cest's `_before` logs in as that role, and each method asserts one of the role's allowed/denied actions in plain language.

```php
<?php

namespace Tests\Functional\Permissions;

use Tests\Support\FunctionalTester;

class WorkerMatrixCest
{
    public function _before(FunctionalTester $I): void
    {
        $I->resetFluentCartTables();
        $I->loginAsWorker();
    }

    /**
     * Spec: Cases/Functional/permissions.md [3]
     *   "Worker cannot list orders."
     */
    public function workerCannotListOrders(FunctionalTester $I): void
    {
        [$status] = $I->get('/fluent-cart/v2/orders');
        $I->seeResponseCodeIs(403);
    }

    /**
     * Spec: Cases/Functional/permissions.md [8]
     *   "Worker cannot create an order."
     */
    public function workerCannotCreateOrder(FunctionalTester $I): void
    {
        [$status] = $I->post('/fluent-cart/v2/orders', [
            'customer_id' => 1,
            'items'       => [],
        ]);
        $I->seeResponseCodeIs(403);
    }

    /**
     * Spec: Cases/Functional/permissions.md [17]
     *   "Worker can list products."
     */
    public function workerCanListProducts(FunctionalTester $I): void
    {
        [$status] = $I->get('/fluent-cart/v2/products');
        $I->seeResponseCodeIs(200);
    }
}
```

If the grid grows past ~50 actions per role, switch the role Cest to a Codeception data provider so the table doesn't sprawl. The data provider rows stay paired 1:1 with checkbox numbers in the spec — keep the docblock citation in either form.

## Maintenance rule

Whenever `app/Http/Routes/*.php` is edited, re-run the inventory extractor and diff the result against `_routes.generated.md`. Any added/removed route or changed `permissions` meta must be reflected in:

1. A human-authored contract row per new route × role (never copied from the
   metadata — decided from what the role should get, reviewed like the
   original contract).
2. The quick-scan grid.
3. The per-role checkboxes.
4. The role-specific Cests (or their data providers).

All four updated in the same PR. A route present in the inventory with no
contract row fails the matrix run — that is the enforcement that keeps the
contract complete; the grid + checkbox redundancy is intentional — humans
read the grid, machines run the checkboxes, and discrepancies between them
surface in code review.
