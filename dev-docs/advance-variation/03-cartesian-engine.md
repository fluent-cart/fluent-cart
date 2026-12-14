# Advanced Variations — Cartesian Engine & Bulk Update

> **Last updated:** 2026-06-18
> **Status:** Fully in the free plugin. No Pro dependency.
> See [README.md](README.md) for the full file map.

---

## Entry Point

`AdvancedVariationService::syncVariantOption(int $productId, array $data)` is **never called directly**. It is reached exclusively via the `fluent_cart/product/variant_option_sync` filter.

**Call chain:**

```
Admin UI saves product variants
  → POST /fluent-cart/v2/products/{id}/variant-options
  → ProductController::update()
  → api/Resource/ProductResource::syncVariantOption()
      apply_filters('fluent_cart/product/variant_option_sync', $payload)
          AdvancedVariationHandler (app/Hooks/Handlers/AdvancedVariationHandler.php:44-58)
              guards: variation_type === Helper::PRODUCT_TYPE_ADVANCE_VARIATION
              sets payload['handled'] = true
              sets payload['response'] = AdvancedVariationService::syncVariantOption($productId, $data)
```

The filter payload shape:
```php
[
    'handled'    => false,  // handler sets this to true
    'response'   => null,   // handler sets this to the sync result
    'product_id' => int,
    'data'       => array,  // full payload from request
]
```

If `handled` is still `false` after the filter, `ProductResource` runs its default (simple-variation) sync path.

---

## Sanitization and Cap Checks

`sanitizeSettings()` runs before any DB work:
- Whitelists payload keys (strips unknown fields)
- Merges duplicate group entries (last one wins)
- Returns the cleaned settings array

**Hard caps** (all constants on `AdvancedVariationService`):

| Constant | Value | Filter |
|---|---|---|
| `DEFAULT_MAX_COMBINATIONS` | 500 | `fluent_cart/advanced_variation/max_combinations` |
| `DEFAULT_MAX_GROUPS_PER_SAVE` | 10 | `fluent_cart/advanced_variation/max_groups_per_save` |
| `DEFAULT_MAX_TERMS_PER_SAVE` | 500 | `fluent_cart/advanced_variation/max_terms_per_save` |
| `VARIATION_IDENTIFIER_MAX_LENGTH` | 100 | *(no filter — runtime truncation guard)* |

Cap checks run in order: groups → terms → projected combination count. Failure at any point returns a `sendError()` response without touching the DB.

---

## Sync Flow (Transaction)

```
syncVariantOption($productId, $data)
  ├─ sanitizeSettings()
  ├─ cap checks (groups, terms, projected combinations)
  ├─ findMissingTermIds() — abort if any term ID is unknown in DB
  ├─ BEGIN TRANSACTION
  │   ├─ ProductDetail::lockForUpdate()       — serialize parallel saves
  │   ├─ syncVariantCombinations()            — cartesian engine (see below)
  │   ├─ persist attribute_config → ProductDetail.other_info
  │   └─ set variation_type = 'advanced_variations'
  └─ COMMIT
  do_action('fluent_cart/product/variants_updated', ['post_id' => $productId, 'variants' => $variants])
```

---

## `syncVariantCombinations()` — The Engine

### Anti-spoof design

Cartesian dimensions are derived from DB `term.group_id`, **not** from the caller-claimed group structure. A forged payload claiming wrong `group_id` values gets remapped to the real DB grouping. The caller's group ordering is used only for title composition (display order) — never for combination semantics.

### Concurrent deletion guard

After `lockForUpdate()`, terms are re-fetched from DB. If DB count ≠ payload count, a concurrent deletion happened between the cap check and the transaction — abort immediately.

### Combination generation

`generateVariationSets()` — iterative cartesian product:

```php
$result = [[]];
foreach ($groups as $termIds) {
    $newResult = [];
    foreach ($result as $combination) {
        foreach ($termIds as $termId) {
            $newResult[] = array_merge($combination, [$termId]);
        }
    }
    $result = $newResult;
}
```

### `variation_identifier` format

Term IDs numerically sorted (`asort`) then joined with `_`. Example: terms `[203, 142, 199]` → `"142_199_203"`. Deterministic regardless of payload order. Truncated to 100 characters if it exceeds `VARIATION_IDENTIFIER_MAX_LENGTH`.

The PHP renderer and `AdvancedVariationSelector.js` both use this exact format — they must stay in sync.

### Title composition

Term titles joined with `" / "` in the **merchant's configured group order** (not the numeric sort order). Example: `"Red / Cotton / XL"`. Snapshotted into `ProductVariation.variation_title` at save time so cart/order/receipt rendering reads a static string with no live join needed.

### Dirty check

Before calling `save()` on each variant, a dirty check compares the computed values against the existing DB row. No-op variants are skipped — avoids unnecessary UPDATE statements on large catalogs.

---

## Ancestor Inheritance (Reshaping Variants)

When the merchant adds or removes attribute groups, combination identifiers change. The engine inherits price/stock/status/thumbnail from the nearest existing variant to avoid losing data on reshape.

### ADD group

For each new combination, the engine probes every **(k−1)-subset** of the new term set as a direct identifier lookup against existing variants. The first match wins.

### REMOVE group

The engine builds an inverted index: `term_id → [variantIds]`. Picks the shortest posting list (tightest match candidate). Finds the strictest strict superset among existing variants.

---

## Bulk Relations Write

After the cartesian engine produces the variant set:

1. Preloads **all existing** `AttributeRelation` rows for the product's variants in a single query.
2. Computes the set of missing `(object_id, term_id)` pairs.
3. Bulk-inserts all missing pairs in **one statement**.

Replaces the old N×M `firstOrCreate` pattern. For a product with 50 variants × 3 attributes, the old pattern issued 150 queries; the new pattern issues 2 (one read, one write).

---

## Bulk Variant Update

**Route:** `POST /fluent-cart/v2/products/{id}/variants/bulk-update`  
**Handler:** `ProductVariationController::bulkUpdate` (`app/Http/Controllers/ProductVariationController.php:169`)  
**Request:** `BulkUpdateVariantRequest` (`app/Http/Requests/BulkUpdateVariantRequest.php`)

Note: this is **not** a separate `AdvancedVariantController`. The bulk update route is registered in `app/Http/Routes/api.php:242`, before the `{variantId}` catch-all, so it always wins the routing race.

### Validation (`BulkUpdateVariantRequest`)

| Field | Rule |
|---|---|
| `updates` | Required array |
| `updates[*].id` | Required integer |
| `updates[*].item_price` | Optional; rejected if negative |
| `updates[*].compare_price` | Optional; rejected if negative |
| `updates[*].item_status` | Optional; must be `active` or `inactive` |

Cap: `MAX_UPDATES_PER_REQUEST = 500` (matches `DEFAULT_MAX_COMBINATIONS`).

### Execution flow

```
BulkUpdateVariantRequest validates + sanitizes
  → ProductVariationController::bulkUpdate()
      ├─ merge updates targeting the same variant ID (last write wins)
      ├─ BEGIN TRANSACTION
      │   ├─ lockForUpdate() on all target IDs
      │   ├─ scope check: all IDs must belong to the same product (403 if not)
      │   ├─ prices → Helper::toCent()
      │   ├─ compare_price invariant: compare_price ≥ item_price, or both zeroed
      │   └─ batch UPDATE
      └─ COMMIT
  do_action('fluent_cart/product/variants_updated', [...])
```

The same-product scope check prevents a cross-product side-channel: an attacker cannot update another product's variant prices by knowing their IDs.

---

## Resource Layer: `AttrGroupResource` and `AttrTermResource`

Both live in `api/Resource/` and are called from `AttributesController`.

### `AttrGroupResource`

| Method | Key behavior |
|---|---|
| `create()` | Auto-generates unique slug from title if absent; catches UNIQUE violation → clean 422 |
| `update()` | Transaction + `lockForUpdate()`; system groups (`is_system = 1`) are **freely editable** (restriction removed) |
| `delete()` | 403 if any `fct_atts_relations` row references the group; 404 on missing |
| `get()` | `withCount(['terms','usedTerms'])`; default sort `title ASC`; paginated (`per_page=10`) |
| `getLibrary()` | Two-pass: capped 200 groups + batched `terms_count`; terms fetched on expand |

### `AttrTermResource`

| Method | Key behavior |
|---|---|
| `create()` | Bulk insert; one batched query fetches all colliding slugs; resolves unique slugs in-memory via `resolveUniqueSlugFromSet()` — no per-term round-trip |
| `update()` | Transaction + lock; auto-regenerates slug if cleared; strips `group_id` (prevents reparenting); pre-checks composite UNIQUE `(group_id, slug)` |
| `delete()` | 403 if any `fct_atts_relations` row references the term |
| `reorder()` | Caps 500 IDs; verifies all belong to the group (403 otherwise); `batchUpdate()` of `serial` values in a transaction |

### Common pitfalls

- **Never call `create()` with `group_id` in an `updateTerm` context** — the resource strips it on update to prevent reparenting, but a create call with a wrong `group_id` will silently persist wrong ownership.
- **`getLibrary()` caps at 200 groups** — a store with >200 attribute groups will see truncated results in the product editor's attribute picker. No pagination in library mode.
- **System groups are editable** — `is_system = 1` is excluded from `$fillable` so the API cannot write it, but a merchant can rename Color/Size. The seeder is slug-idempotent so re-seeding won't restore the original title.
