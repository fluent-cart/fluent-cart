---
name: coding-rules-services
description: Active when editing app/Services/**, business logic services, calculators (TaxCalculator, ShippingCalculator), api/Resource/**, event listeners, hook handlers, or any class implementing domain operations
---

# Service / Business Logic Rules

## ALWAYS
Single source of truth — same data computed the same way everywhere
All queries reading the same concept use the same WHERE predicate
Cache invalidation fires on create, update, delete, bulk, AND WP-native triggers
Hook signatures: arg count in `add_filter`/`add_action` matches `do_action`/`apply_filters`
Bulk ops wrapped in a transaction so partial failure rolls back
`is_wp_error()` triggers ROLLBACK, not silent skip
Rate limit: `wp_cache_incr` for object cache; document transient TOCTOU limitation explicitly
Rate limit: userId first, IP fallback; early return when both empty
Locks/incentives have a TTL or release path — they cannot outlive a failed run
Reminder/cleanup state cleared ONLY when the triggering operation succeeded
Skip writes when value unchanged — dirty-check before UPDATE

## NEVER
Catch by error code 1062 — use `UniqueConstraintViolationException`
Dedupe guards keyed by string-typo'd relation names — verify the relation exists
Restore matches `product_id` only when entitlement is per-variation — match `variation_id` too
Mutate dates in place before save — clone first, then save (UTC corruption risk)
Date format mismatch between model and picker — round-trip drift
Store path normalizes differently from consume path
Bulk raw SQL bypassing model hooks and `updated_at`
Non-atomic counter via read-modify-write — use `DB::raw('col + 1')` or transaction
Two-step save for `is_verified` / `is_admin_reply` — combine or wrap in transaction
Trust client-side dedup — add DB-level UNIQUE constraint
Locked-order paths that desync `fee_total` from underlying fee rows
Fee recalculation that ignores the selected payment method
Selection-type changes that leave zone-dependent method states stale
Returning success when the activation/operation actually refused
Partial settings save that overwrites global module settings
Collect a field (e.g. `tax_id`) but never persist it — write path missing
Silently remove a domain event (`OrderDeleting` etc.) — pre-delete listeners depend on it

## STATIC CACHE FOR SETTINGS METHODS CALLED MULTIPLE TIMES PER REQUEST
Settings accessors that rebuild arrays via `wp_parse_args()` or `array_merge()` on every call should use a `static` variable to cache the result for the lifetime of the request. The option DB read may already be cached, but the PHP merge work repeats on every invocation:

```php
// BAD — full merge reconstructed on every call; if called 7× per render, 7 merges happen
public static function getSettings(): array
{
    $defaults = [...];
    $saved    = fluent_cart_get_option('my_option_key', []);
    return wp_parse_args($saved, $defaults);
}

// GOOD — merge once per request, return cached result on subsequent calls
public static function getSettings(): array
{
    static $cached = null;
    if ($cached !== null) {
        return $cached;
    }
    $defaults = [...];
    $saved    = fluent_cart_get_option('my_option_key', []);
    return ($cached = wp_parse_args($saved, $defaults));
}
```

Apply this to any static settings method that is called from multiple sibling helpers or inside a render loop.

## PATTERNS

✓ Atomic counter:
```php
DB::transaction(function () use ($id) {
    Model::where('id', $id)->update(['count' => DB::raw('count + 1')]);
});
```

✓ Dirty-check write:
```php
if ($model->status !== $newStatus) {
    $model->status = $newStatus;
    $model->save();
}
```

✓ Single-source helper:
```php
class TaxScope {
    public static function applicable(Builder $q): Builder {
        return $q->where('is_active', 1)->whereNull('deleted_at');
    }
}
// every consumer: TaxScope::applicable(...)
```

