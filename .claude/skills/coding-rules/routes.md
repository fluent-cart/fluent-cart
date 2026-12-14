---
name: coding-rules-routes
description: Active when editing app/Http/Routes/** (api.php, frontend_routes.php, reports.php), Route::get/post/put/delete, route meta permissions, route param constraints, or any REST route registration
---

# Route Rules

## ALWAYS
Every route has a matching controller method — never register a route whose handler ships in a later PR
Use SEPARATE capabilities for read vs write (e.g. `orders/read` vs `orders/write`) — never share
Every admin route declares per-route `meta(['permissions' => ...])` — read vs write distinguished
Public/frontend routes that perform writes still enforce auth (nonce + capability where relevant)
Public endpoints expose ONLY the fields that callers need — never `->with(...)` whole relations
Route param names match controller method signature (e.g. `{order_id}` ↔ `$orderId`)
Route constraint `.int()` matches controller's `intval()` cast
Route middleware/policy matches the action's permission level
Menu/UI permission must match the policy on the route it links to (e.g. Taxes menu cap = taxes route cap)
Category/Brand-style links require plugin-level permission gating

## NEVER
Commit dev/faker routes that bypass auth
Frontend route pointing to a controller method that no longer exists
Sidebar/nav link pointing to a route not registered in this PR
Block/REST endpoint not registered → fetch chain breaks silently
Accept `wp_rest` nonce on checkout AJAX

## PATTERNS

✓ Read vs write capability split:
```php
$router->get('orders', [Ctl::class, 'index'])
       ->meta(['permissions' => ['orders/read']]);

$router->post('orders/{id}', [Ctl::class, 'update'])
       ->int('id')
       ->meta(['permissions' => ['orders/write']]);
```

✓ Type constraint + matching cast:
```php
// route:
$router->get('orders/{id}', [Ctl::class, 'show'])->int('id');
// controller:
public function show(Request $r, $orderId) {
    $orderId = intval($orderId); // matches .int() constraint
}
```

