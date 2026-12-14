---
name: coding-rules-controllers
description: Active when editing app/Http/Controllers/**, controller methods, applyScopes, controller responses, sendSuccess/sendError, controller-level validation, or any class extending the FluentCart base Controller
---

# Controller Rules

## ALWAYS
Use a typed FormRequest, NEVER a raw `Request` for input that requires validation
Whitelist `page` param in RequestGuard so pagination works past page 1
Override `applyScopes()` to a no-op unless explicitly opted in — request-driven method dispatch is RCE risk
Subscription/related lookups: use direct foreign key, NEVER non-unique fields (avoid wrong-record updates)
Use `sendSuccess(...)` / `sendError(...)` only — NO `response()`, `json()`, `abort()`
`wp_verify_nonce` on every POST/PUT/DELETE handler
Sanitize every request param: `intval`, `sanitize_text_field`, `sanitize_email`, etc.
Cross-user access blocked at controller entry; claim tokens use `hash_equals`
Write routes use a separate "write" capability — NEVER share a read-only cap
Admin routes have per-route permission `meta`; read vs write distinguished
Update endpoints: only overwrite fields that are present in the request — use `array_key_exists`, never blindly fill with defaults
`?? 0` overwrites a valid stored value — use `array_key_exists($key, $input)` to gate writes
Service returning `WP_Error` — check with `is_wp_error()` before using
Array keys returned from service match what controller passes to `sendSuccess(...)`
`show()` endpoints return only the entity's fields — push nested eager loads to dedicated profile endpoints
When adding a sibling endpoint to an existing public/admin route group, copy ALL guards from the nearest neighbor — published-product check, capability/policy, nonce verification, rate limit, ownership. Don't reimplement from scratch; the neighbor encodes the access-control contract for the whole group

## NEVER
Broad `catch (Exception $e)` swallowing all errors — catch specific types
Apply mass-assignment AFTER `apply_filters` on submit data — re-enforce trust-field rules AFTER any filter
Allow `applyScopes()` to dispatch arbitrary request-named methods
Accept `wp_rest` nonce on checkout/AJAX — broadens CSRF surface
`?? ''` when downstream expects 'simple' — both branches will be skipped
`?? null` followed by `->method(...)` — fatal error
Return PHP `null` from a controller — use `sendSuccess([])` / `sendError(...)` shapes

## PATTERNS

✓ Trust-field gate after filter:
```php
$data = apply_filters('fluent_cart/...', $request->all());
unset($data['user_id'], $data['is_admin'], $data['status']); // re-enforce
$model->fill($data);
```

✓ Update only present fields:
```php
$input = $request->only(['name', 'email']);
foreach ($input as $key => $value) {
    if (array_key_exists($key, $input)) $model->{$key} = $value;
}
```

✗ Default overwrite:
```php
$model->name = $request->get('name', $model->name); // looks safe but: get() may return ''
```

✓ FormRequest-backed validation:
```php
public function update(UpdateOrderRequest $request, $orderId) {
    $data = $request->validated();   // already sanitized by request rules()
    ...
}
```

