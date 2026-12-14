---
name: coding-rules-frontend-fetch
description: Active when calling backend APIs from frontend — fetch(), axios, jQuery $.ajax, FormData submission, X-WP-Nonce headers, POST/GET to /wp-json/, REST request handling in JS
---

# Frontend → Backend Fetch Rules

## ALWAYS
Every fetch chain has `.catch` — silent failure is unacceptable
Check `res.ok` (or status) BEFORE treating response as success
Show server-supplied error message to user when present (`err.message`)
Settings/data load failure surfaces a user-visible error path (banner, retry, toast)
Save path doesn't proceed if load failed — block save when prior fetch errored
`JSON.parse` user data wrapped in try/catch
Load failure → distinct error/retry UI, never an empty-state UI (which can be overwritten with destructive saves)
Never silently `.catch(() => {})` on data fetches — always surface or log+rethrow
Every fetch URL matches a registered route exactly (path, namespace `fluent-cart/v2`)
HTTP method matches route declaration
Send `X-WP-Nonce` for authenticated REST; `Content-Type: application/json` for JSON bodies
Body keys match what the controller `$request->get()` reads
`FormData` field names match `$request->files()` keys
Pick scalar OR array shape; don't conflate `media_ids` and `media_ids[]`
Read response with the correct keys (`data.helpful_count`, not `data.helpful`)
Data attributes (`data-rest-url`, `data-post-id`) are populated by the renderer, never null at runtime

## NEVER
Put success-only side effects in `finally` — `finally` runs after both success and failure. Rule: `finally` = cleanup only (reset `loading`/`busy`, clear timers). Side effects that should only happen on success (emit events, close modals, navigate, update list) belong in `.then`/`try` body only.
Status-mutating buttons firing concurrent requests — disable button while in-flight
Pagination requests without out-of-order protection (latest-only token / cancel token)
Submit form before in-flight uploads finish — uploads first, then submit with confirmed media_ids
Submit "bulk" actions with zero rows selected
Reference an undefined variable inside a template literal `${...}` — when removing or refactoring inline rendering blocks, grep the file for the removed variable name. A stranded `${viewRepliesHtml}` after deleting the block above it throws ReferenceError and breaks the entire render path silently in production

## EVENT DELEGATION FOR FRAGMENT-SAFE LISTENERS
Checkout and other fragment-based pages replace sections of the DOM via AJAX. Direct element binding (`.addEventListener` on a queried element) silently stops working when that element is re-rendered inside a fragment.

Use `document` event delegation for any input that might live inside a fragment-replaced region:
```js
// BAD — breaks when the element is inside a re-rendered fragment
const el = document.querySelector('input[name="ship_to_different"]');
el.addEventListener('change', handler);

// GOOD — survives fragment replacement
document.addEventListener('change', (event) => {
    if (!event.target.matches('input[name="ship_to_different"]')) return;
    handler(event);
});
```

Use `window` delegation only for elements rendered into replaced fragments (payment method radios, shipping radios).
Use `this.form` scope for fields that are always inside the static form and never fragment-replaced.

## PASS EVENT.TARGET, DON'T RE-QUERY
When a delegated event handler calls a method that needs the triggering element, pass `event.target` directly. Re-querying `document.querySelector(...)` for the same element is wasteful and silently breaks when multiple matching elements could exist:
```js
// BAD
document.addEventListener('change', (event) => {
    if (!event.target.matches('[data-toggle]')) return;
    this.handleToggle(event.target.checked); // handleToggle re-queries [data-toggle]
});

// GOOD
document.addEventListener('change', (event) => {
    if (!event.target.matches('[data-toggle]')) return;
    this.handleToggle(event.target.checked, event.target);
});
handleToggle(isOn, toggleEl = null) {
    const el = toggleEl || document.querySelector('[data-toggle]');
    // ...
}
```

## PATTERNS

✓ Robust fetch with error surface:
```js
async function save(payload) {
  try {
    const res = await fetch(`${restRoot}fluent-cart/v2/orders/${id}`, {
      method: 'POST',
      headers: { 'X-WP-Nonce': nonce, 'Content-Type': 'application/json' },
      body: JSON.stringify(payload),
    });
    if (!res.ok) {
      const err = await res.json().catch(() => ({}));
      throw new Error(err.message || `Save failed (${res.status})`);
    }
    return await res.json();
  } catch (e) {
    notify.error(e.message);
    throw e;
  }
}
```

✓ Concurrent-safe button:
```js
async function onClick() {
  if (busy.value) return;
  busy.value = true;
  try { await action(); } finally { busy.value = false; }
}
```

✓ Latest-only pagination:
```js
let token = 0;
async function loadPage(page) {
  const my = ++token;
  const res = await fetch(`...&page=${page}`);
  if (my !== token) return; // a newer request has been issued
  rows.value = await res.json();
}
```

