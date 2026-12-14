---
name: coding-rules-traceability
description: Active when wiring features that span layers — adding a route + controller + service + DB, adding a frontend form that hits a new endpoint, fetch URL ↔ route ↔ controller chain, integrating new components into existing flows
---

# End-to-End Wiring Rules

When a feature crosses layers (frontend → REST → controller → service → DB), every hop must line up. Skipping verification creates "looks-good-locally, breaks-in-prod" bugs.

## ALWAYS — Frontend → API (H1)
Fetch URL exactly matches a registered route (path + namespace `fluent-cart/v2`)
HTTP method matches route declaration
Headers match what the controller reads (`X-WP-Nonce`, `Content-Type`)
Body keys match `$request->get(...)` keys
`FormData` field names match `$request->files()` keys
Hidden form input names match the hook handler's `$request->get()`
Don't conflate scalar `media_ids` with array `media_ids[]`
JS reads response with the keys the controller actually returns
Error response shape is honored — JS reads `err.message` from a structured failure
Renderer populates `data-*` attributes; never null at runtime

## ALWAYS — Route → Controller (H2)
Route param `{name}` matches controller method param `$name`
Route `.int()` constraint matches controller `intval()` cast
Route policy/middleware matches the action's permission tier

## ALWAYS — Controller → Service (H3)
Argument types match service signature
Argument order matches (no swapped params)
Null return checked before use
`WP_Error` return checked with `is_wp_error()`
Array shape returned matches what controller hands to `sendSuccess(...)`
Caught exception types match what service actually throws

## ALWAYS — Service → Database (H4)
Model `$table` matches migration table (with `fct_` prefix)
`$fillable` matches migration columns exactly
`$casts` types match column types
`create()` / `fill()` keys are all in `$fillable` — no extras, no missing required
WHERE columns match UNIQUE/INDEX columns in migration
Raw SQL column names match migration (`review_id`, not `reviewId`)
UNIQUE constraint catch matches the actual exception type the framework throws

## ALWAYS — Hooks → Handlers (H5)
Handler method param count = `do_action`/`apply_filters` arg count
Hook priority doesn't collide with another handler doing the same job
`$review->id` works (model accessor maps `comment_ID`, not raw `WP_Comment`)
Handler class is autoloaded — registered + file exists

## ALWAYS — Database → Response (H6)
Null/empty DB result still produces a valid response (`COALESCE`, `?: 0`, `?? []`)
Batch results keyed correctly (`by_id`, `by_review_id`, etc.)

## ADMIN-AJAX CSRF — NOT AUTO-VERIFIED
The REST API (`/wp-json/`) automatically verifies `X-WP-Nonce` against the `wp_rest` nonce. Admin-ajax.php (`admin-ajax.php?action=...`) does NOT. Any `wp_ajax_*` or `wp_ajax_nopriv_*` handler that changes state must call `wp_verify_nonce()` explicitly at the top of the handler before dispatching to any sub-action. Missing this makes every sub-action (coupon apply, address save, payment method change, etc.) CSRF-vulnerable.

## DEAD HANDLER METHODS ARE INVISIBLE AT RUNTIME
A public method on a handler class is only reachable if it is registered via `add_action`/`add_filter` in `register()` or wired to a route. A method that exists but is never registered produces no error — it simply never runs. Before shipping a handler method:
- Confirm `register()` adds the corresponding `add_action` or `add_filter`
- Or confirm a route maps to it via a controller
- Grep the file for the method name to ensure no duplicate/dead sibling exists

When removing a method, check if any hook registration still points to it — the missing method throws a fatal on first invocation, which may be rare (a cron, a webhook) and missed in testing.

## VERIFY THE WHOLE CHAIN

Before declaring done, walk a request from button click to DB row and confirm every hop:

```
[click] → fetch URL → route → middleware/policy → controller → request validation
       → service → model query → DB row
       ← response array → JSON → fetch.then → render
```

Each arrow is a contract. Break one and the feature looks broken in production while passing every unit test.

