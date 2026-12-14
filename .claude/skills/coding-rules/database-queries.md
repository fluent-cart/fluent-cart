---
name: coding-rules-database-queries
description: Active when writing SQL — raw $wpdb queries, prepared statements, ORM where()/whereIn/with/join/groupBy/orderBy, paginate, builder chains, EXISTS/IN, indexes, GROUP BY, ORDER BY, or any query that hits the database
---

# Query Rules

## ALWAYS
Raw SQL uses `$wpdb->prepare(...)`; ORM uses parameterized builder (no string concat)
`hasIndex()` and similar helpers MUST receive raw column/index names — never SQL fragments concatenated unprepared
Every SQL must answer "what at 100K rows?" — bound in SQL, not PHP
Every SELECT has `LIMIT` or a `WHERE` that narrows BEFORE PHP gets the rows
Derived tables / subqueries scoped to current context (current product, current user)
Batch loads with `whereIn`; eager-load relations to avoid N+1 (`->with(...)`, `update_meta_cache`)
Every `WHERE` / `GROUP BY` / `JOIN ON` column has a usable index
`per_page` capped — frontend ≤ 50, admin ≤ 100
Every paginated/sorted query has a deterministic tie-breaker (`ORDER BY ..., id DESC`)
LEFT JOIN driven by the filtered outer query, not full-table scan
Cleanup queries: `LIMIT` in SQL, not just a PHP loop cap
IN/NOT IN against large tables → rewrite as correlated `EXISTS` / `NOT EXISTS`
Bulk ops collecting IDs: `pluck('id')` — never `get()` then `->id`

## NEVER
Allocate a model just to read its `$table` name in a hot path (use `(new Model)->getTable()` once and cache, or use the literal)
Correlated subquery executed per row → rewrite as JOIN or EXISTS
`GROUP BY` without verifying the paginator wraps a count query
Recompute invariant data inside a loop — hoist out
`count()` query when the model already has a persisted counter column
Eager-generate results that will be discarded — short-circuit early
Unindexed `meta_value` range scans in cleanup
Unbounded subquery on `wp_posts` for admin search
Nested per-row subqueries on a public page (e.g. `isVerifiedPurchase` style)
Live `GROUP BY` per page-load with no cache (rating summaries etc.)
Uncached raw SQL on every admin page load
`CAST(... AS DECIMAL)` in `ORDER BY` — kills index use
Aggregate subquery built BEFORE the date-range filter is applied
Filter rows in PHP after a full fetch — do it in SQL
Re-entrant getters (`getEstimatedTotal()` calling itself indirectly)
DB query inside renderer constructor on every page load
2–3 redundant SELECTs to resolve the same entry (`resolveEntryFromPayload` style)
Non-sargable `OR LIKE` on meta — restructure or index
`MutationObserver` with `subtree: true` running selectors → O(N²)
Per-class query fan-out on public checkout — collapse to single `whereIn`
Query INSIDE a foreach over groups — preload class methods + variations BEFORE the loop
Static cache without a "method changed" reset (`$lastMethodId`)
Unbounded UUID backfill — use chunked migrator helper
Eager-load unbounded child collection on a list/index endpoint — e.g. `$query->with(['replies' => fn($q) => $q->approved()])` on paginated parent rows. Response payload grows as O(parents × children_per_parent). Return only `count` + summary on the list, then fetch the full thread from a dedicated paginated endpoint when the user opens the detail (modal, drawer, expand)

## PATTERNS

✓ Bounded read with index-friendly WHERE:
```php
Order::where('customer_id', $customerId)
    ->where('status', 'paid')
    ->orderBy('id', 'desc')           // tie-breaker
    ->paginate(min((int) $perPage, 100));
```

✓ EXISTS over IN for large set:
```php
Order::whereExists(function ($q) use ($productIds) {
    $q->select(DB::raw(1))
      ->from('fct_order_items')
      ->whereColumn('fct_order_items.order_id', 'fct_orders.id')
      ->whereIn('fct_order_items.product_id', $productIds);
});
```

✓ Preload before loop:
```php
$classMethodsMap = ShippingMethod::whereIn('class_id', $classIds)->get()->groupBy('class_id');
foreach ($groups as $g) {
    $methods = $classMethodsMap[$g->class_id] ?? collect();
}
```

✗ Query inside loop:
```php
foreach ($groups as $g) {
    $methods = ShippingMethod::where('class_id', $g->class_id)->get(); // N+1
}
```

