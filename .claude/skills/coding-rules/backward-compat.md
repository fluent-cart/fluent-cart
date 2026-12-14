---
name: coding-rules-backward-compat
description: Active when removing code, renaming methods/columns/hooks/filters, refactoring large commits (10+ files), changing method signatures, removing apply_filters/do_action, removing static methods, modifying API response shape, changing storage formats
---

# Backward Compatibility Rules

When removing or renaming ANYTHING that could be called from outside the change set, this file is mandatory.

## STOP AND INTERVIEW — Mandatory Before Writing Code

If your change falls into any of these categories, **do not write code yet**. Present the developer with concrete options and wait for a decision. FluentCart has 10k+ active users — silent backward compat breaks have real-world consequences.

**Triggers (stop and interview):**
- Moving `add_action`/`add_filter` listener to a different hook name (re-wiring)
- Removing a `do_action` or `apply_filters` call site
- Removing or renaming a public/static method, class, or Gutenberg block
- Changing an API response shape (removing/renaming keys)
- Changing the semantics of a hook without renaming it

**How to interview — hook re-wiring:**

> "Moving the `[old-hook]` listener to `[new-hook]` will silently break any third-party code that calls `[old-hook]`. FluentCart has 10k+ users. Which option do you want?"
>
> **Option 1 — Keep both (zero BC break):** Register on BOTH hooks. The listener fires for old callers AND new callers. No deprecation notice needed.
>
> **Option 2 — Formal deprecation (planned BC break):** Keep the old registration, add a `_deprecated_hook_name` or shim notice, plan removal in the next major version. Must ship a changelog entry.
>
> **Option 3 — Remove with changelog (hard BC break):** Only if `grep -r 'old-hook'` (across pro plugin + docs) confirms zero external consumers. Must ship a changelog entry and upgrade notice. Cannot be silent.
>
> **Option 4 — Don't re-wire:** Keep the old hook name. Introduce the new hook as an ADDITION only.

**How to interview — removing a Gutenberg block:**

> "The `fluent-cart/[block-name]` block is placed in existing checkout templates. Removing it silently produces an empty wrapper or a broken render. Choose:"
>
> **Option A:** Deprecate the block — keep the render callback but output a visible admin notice directing users to replace it.
>
> **Option B:** Keep the block as a render pass-through to the new location (backward compat wrapper).
>
> **Option C:** Ship a migration notice in the changelog with a minimum one-release grace period.

---

## ALWAYS — Before Removing Anything
Run `git diff | grep "^-"` and trace EVERY deleted line — what called this?
Big refactors (30+ files): grep the diff for removed `apply_filters(`, `do_action(`, `function `, `public function `, `static function`
Check pro plugin / external integrations for hooks named in the deletion
If removing `apply_filters_deprecated(...)`, the new-prefix consumer ALREADY migrated — verify with grep

## ALWAYS — Before Renaming Anything
Hook contracts unchanged: name, arg count, arg order, priority
API responses are ADDITIVE — never remove or rename keys
Method signature parameter changes (added/removed/reordered) require updating EVERY caller
Removing a static helper (e.g. `getApplicableForCountry`) requires a backward-compat wrapper that proxies to the new implementation

## ALWAYS — Domain Pitfalls
Filter handlers return the correct type (don't return `null` from a filter expected to return `string`)
License downgrades: change status only, NEVER deactivate excess seats silently
`upgraded_from` / `upgraded_to` markers must be cleared on BOTH sides
`fluent_cart_add_log` must check entity exists before logging
Don't silently flip first-win → last-win semantics (fee dedup, etc.)
`StatusHelper` early-return guards: changing one changes the failed-payment flow
Legacy sort hooks are still consumed by admin lists — preserve them
Shared date filter: keep time-level (HH:MM) control across all consumers
Default for the simple-filter case must remain — legacy semantics depend on it
Legacy query params must thread through the new filter chain
Advanced-filter payload is read at the resource hook — don't drop it earlier in the chain
Saved-view params must reach the list query
`orderBy` chain not lost in refactors → undefined sort order
Bundle-product flag missing → don't drop bundle children
Additional item IDs (upgrades, discounts) appended on every checkout pass
Legacy fallback paths still respect bounded reads

## NEVER
Remove a hook without checking for external consumers
Rename a public method without keeping a deprecated wrapper for one release
Drop response keys — add `null` placeholders if values truly went away
Delete `apply_filters_deprecated` until the new hook has shipped at least one release ago

## PATTERNS

✓ Deprecation wrapper:
```php
class TaxClass {
    public static function getApplicableForCountry($country) {
        _deprecated_function(__METHOD__, '1.4.0', __CLASS__ . '::resolveForCountry');
        return self::resolveForCountry($country);
    }
}
```

✓ Bridge between old and new filter names:
```php
$value = apply_filters('fluent_cart/new_filter_name', $value, $context);
$value = apply_filters_deprecated('fluentcart_old_filter_name', [$value, $context], '1.4.0', 'fluent_cart/new_filter_name');
```

