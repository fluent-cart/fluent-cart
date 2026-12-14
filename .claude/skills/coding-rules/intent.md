---
name: coding-rules-intent
description: Active when implementing a feature, fixing a bug, refactoring user-visible behavior, wiring buttons/forms/actions, or whenever the question "does this code do what the user actually asked?" matters more than "does this code compile cleanly?"
---

# Intent Rules

Code that runs is not the same as code that does what the user asked. Catching the second kind of bug needs a different reflex than catching syntax errors.

The bug is rarely "this line is wrong." It's "this line is right, but it serves the wrong purpose."

## ALWAYS

Before writing, restate the goal in one sentence: what user-visible outcome must this change produce, observable where?
Read the existing function/button/route/handler you're touching. Does its NAME match what it actually does? If not, the bug is the mismatch — fix the mismatch, don't paper over it with a new layer.
Match the verb to the operation. `edit`/`update` ⇒ UPDATE existing row by id. `create`/`add` ⇒ INSERT new row. `delete`/`remove` ⇒ DELETE/soft-delete. `toggle` ⇒ flip persisted state, not just UI.
After writing, walk the user-visible chain end-to-end: click → request → handler → DB row → response → re-render. At each hop, confirm the user's goal still happens.
When fixing a bug, reproduce it FIRST. The fix is verified by removing that exact reproduction, not by "the code now looks correct."
When refactoring, the user-observable behavior must be IDENTICAL before and after. If output changes, that's a feature change, not a refactor — surface that distinction.
When wiring a frontend control to a backend handler, verify the handler does what the control's label promises. "Edit" calling `create()` is the bug, not a stylistic choice.

## NEVER

Verify only the happy path — trace the failure path too: what happens when the API returns an error? Does the modal close? Does a success event fire? Does state reset? Side effects that should be success-only must not appear in `finally`.
Edit/update button that calls a create/insert handler — wrong write semantic.
Update endpoint that ignores the entity ID and inserts a new row when the row exists.
"Save" action that only mutates local UI state and never sends to the server — refresh wipes the change.
"Delete" that hides the row in UI but leaves the DB row alive.
Toggle that flips local state but never persists — refresh resets the user.
Status change that emits an event but doesn't persist the new status.
Refactor that changes user-visible behavior under the label "no functional change."
"Fix" that suppresses the error message or empty state but doesn't fix the underlying cause.
Adding a feature flag, setting, or option that no consumer reads.
Adding a UI affordance (button, menu, route link) for a backend that does not yet support it.
Returning success when the operation actually refused or no-op'd — caller cannot distinguish.
Fixing the symptom in a downstream consumer when the upstream producer is wrong.

## PATTERNS

✓ Restate the goal before writing:
```
User said: "Add an edit button on the orders table."
Goal: clicking Edit on row N opens a form prefilled with order N's current values, and saving UPDATES order N (not creates a new one).
Observable: same row id stays, fields change in DB, table re-renders new values.
```

✓ Verify the verb-operation match:
```php
// route says "update", controller method named "update", service method "updateOrder"
public function update(UpdateOrderRequest $r, $orderId) {
    $order = Order::find($orderId);                  // ✓ existing
    if (!$order) return sendError(['order' => ...]);
    $order->fill($r->validated())->save();           // ✓ UPDATE
}
```

✗ Verb-operation mismatch:
```php
public function update(UpdateOrderRequest $r, $orderId) {
    Order::create($r->validated());                  // ✗ INSERTs a duplicate
}
```

✓ Bug-fix: reproduce, then prove gone:
```
Reproduce: open order #42, click Apply Coupon, see total stay same.
Diagnose: coupon rows saved, but recalculate() not called.
Fix: dispatch CouponApplied event, listener recalculates.
RE-reproduce: open order #42, click Apply Coupon, total now changes.
```

✓ Wiring check after building:
```
Click "Delete" on row #5
  → DELETE /orders/5
  → OrdersController@destroy
  → OrderService::softDelete($id)
  → Order::find(5)->update(['deleted_at' => now()])
  → 200 { success: true }
  → list re-fetches, row #5 gone
DB row 5 still exists with deleted_at set ✓ matches "soft-delete" label
```

## VERIFY

After writing, run this mental check:

If a user does THIS exact action, does THIS exact outcome happen, observable in THIS exact place?

If any answer is "I think so" or "the code looks right" — you haven't verified, you've inferred.

Trace the change end-to-end through real state, not through hope:
Inspect the DB row / settings option / cache key after the action.
Re-fetch the page / response and confirm the new value comes back.
For bug fixes: re-trigger the exact reproduction. Is it gone?
For refactors: diff the before/after observable behavior. Is it actually identical?

If you can't run it (no dev server, no DB access), say so explicitly. Do not claim a feature works because the code "should" work.

**Failure-path checklist** — run this for every async action (save, delete, submit):
- Does the modal/dialog stay open on error so the user can retry?
- Does a success-only event (`whenXDone`, `@saved`, `@created`) stay silent on error?
- Does the loading/busy flag clear regardless? (yes — `finally` is correct for that)
- Does the row/list NOT update until the server confirms success?
If any answer is "I think so" — trace the `.catch` branch in code, not in imagination.
