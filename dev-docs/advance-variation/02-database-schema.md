# Advanced Variations — Database Schema

> **Last updated:** 2026-06-18
> **Status:** Migrations owned by the free plugin (`database/Migrations/`).
> See [README.md](README.md) for the full file map.

---

## Tables

Three tables, prefix `fct_atts_`. All use UTC datetimes.

---

### `fct_atts_groups`

| Column | Type | Notes |
|---|---|---|
| `id` | BIGINT UNSIGNED PK AUTO_INCREMENT | |
| `title` | VARCHAR(192) NOT NULL | Display name — "Color", "Size". Not globally unique. |
| `slug` | VARCHAR(192) NOT NULL UNIQUE | Global unique slug — "color" |
| `description` | LONGTEXT NULL | |
| `settings` | LONGTEXT JSON | `{"type":"color","styling":"button"}` |
| `is_system` | TINYINT(1) DEFAULT 0 | `1` = seeder-shipped; excluded from `$fillable` — not API-writable |
| `created_at` | DATETIME | UTC |
| `updated_at` | DATETIME | UTC |

**Indexes:** UNIQUE on `slug`.

**Migrator self-heal (`migrated()` in `AttributeGroupsMigrator`):**
- Dedupes duplicate `slug` values (loop-capped at 50 iterations)
- Drops a legacy single-column UNIQUE index on `title` (titles are no longer globally unique)
- Ensures the `slug` UNIQUE index exists

---

### `fct_atts_terms`

| Column | Type | Notes |
|---|---|---|
| `id` | BIGINT UNSIGNED PK AUTO_INCREMENT | |
| `group_id` | BIGINT UNSIGNED NOT NULL | App-enforced FK → `fct_atts_groups.id` |
| `serial` | INT UNSIGNED DEFAULT 10 | Display order; drag-reorder writes this column |
| `title` | VARCHAR(192) NOT NULL | "Red", "XL" |
| `slug` | VARCHAR(192) NOT NULL | Unique **within group** (composite UNIQUE below) |
| `description` | LONGTEXT NULL | |
| `settings` | LONGTEXT JSON | `{"color":"#ef4444"}` or `{"image":"https://..."}` |
| `created_at` | DATETIME | UTC |
| `updated_at` | DATETIME | UTC |

**Indexes:**
- `fct_attt_group_id_idx (group_id)`
- UNIQUE `fct_attt_group_slug_unique (group_id, slug(192))`

**Migrator self-heal (`migrated()` in `AttributeTermsMigrator`):**

Runs multi-step data repair before adding the composite UNIQUE:
1. Deletes orphan terms (no matching `group_id` in `fct_atts_groups`)
2. Repoints duplicate `(group_id, slug)` relations to the survivor (keeps the term with the lowest `id`)
3. Dedupes the terms themselves
4. Adds temporary supporting indexes to avoid full-table-scan timeouts on large datasets
5. Adds the composite UNIQUE index

---

### `fct_atts_relations`

| Column | Type | Notes |
|---|---|---|
| `id` | BIGINT UNSIGNED PK AUTO_INCREMENT | |
| `group_id` | BIGINT UNSIGNED NOT NULL | |
| `term_id` | BIGINT UNSIGNED NOT NULL | |
| `object_id` | BIGINT UNSIGNED NOT NULL | = `fc_product_variations.id` (variant ID, not product ID) |
| `created_at` | DATETIME | UTC |
| `updated_at` | DATETIME | UTC |

**Indexes:**
- Individual index on each of `group_id`, `term_id`, `object_id`
- UNIQUE `(object_id, group_id, term_id)`

**Row semantics:** One variant with two attributes (Red + Cotton) produces **two rows** sharing `object_id`. Any row referencing a group or term blocks its deletion (403 "already in use").

**Migration order constraint:** Groups migrator → Relations migrator → Terms migrator. The terms migrator INNER-JOINs relations for cleanup, so relations must exist first.

**Migrator self-heal (`migrated()` in `AttributeObjectRelationsMigrator`):** Ensures all three single-column indexes and the composite UNIQUE exist; adds any missing ones without data loss.

---

## `ProductVariation` Columns (advanced-variation additions)

These columns live in `fc_product_variations`, not `fct_atts_*`. They are written by the cartesian engine.

| Column | Purpose |
|---|---|
| `variation_identifier` | Numerically `asort`'d term IDs joined with `_`. VARCHAR(100). Example: `"142_199_203"`. Used as the JS lookup key. |
| `variation_title` | Term titles joined with `" / "` in merchant group order. Snapshotted at save time — no live join needed for display. Example: `"Red / Cotton / XL"`. |

Self-heal for legacy rows: if `variation_title` is blank on load, the service re-composes it from the relation table.

---

## `ProductDetail.other_info` → `attribute_config`

The `attribute_config` key inside `ProductDetail.other_info` (stored as JSON in the `other_info` column of `fc_product_details`) encodes which group+term combinations form each variant for this product.

**Shape:**
```json
[
  { "group_id": 12, "variants": [101, 102, 103] },
  { "group_id": 7,  "variants": [44, 45] }
]
```

- Written by `AdvancedVariationService` after every successful cartesian sync.
- Group order in this array is the merchant's configured order — used for title composition and the JS selector's display order.
- Read by: `AdvancedVariationRenderer` (PHP storefront), `AdvancedVariationHandler::gallery_variation_data` (gallery swap), `AdvancedVariationSelector.js` (progressive narrowing), `VariationSelector.vue` (admin read-only).
- Group structure here is DB-derived (anti-spoof) — the cartesian engine re-derives group ownership from `term.group_id`, ignoring caller-claimed values.

---

## Attribute Seeder

File: `database/Seeder/AttributeSeeder.php`  
Triggered by: `do_action('fluent_cart/after_migrate')` → `AttributeSeeder::seed()` (registered in `AttributesHandler`).

**8 system groups** (`is_system = 1`), seeded with canonical slugs:

| Group slug | Type | Sample terms |
|---|---|---|
| `color` | color | Red (#ef4444), Blue (#3b82f6), Green (#22c55e), Black, White |
| `size` | options | XS, S, M, L, XL, XXL |
| `material` | options | Cotton, Polyester, Wool, Silk, Linen |
| `storage` | options | 128 GB, 256 GB, 512 GB, 1 TB |
| `memory` | options | 8 GB, 16 GB, 32 GB, 64 GB |
| `weight` | options | Light, Medium, Heavy |
| `style` | options | Casual, Formal, Sport, Business |
| `pattern` | options | Solid, Striped, Checked, Floral, Geometric |

**Idempotency:** Slug-based — backfills only missing canonical slugs, never touches merchant rows. Runs inside a transaction with an in-transaction re-check to close parallel-activation races. If any group already exists (any group, not just system groups), the seeder early-returns entirely.

> **Correction:** Some older planning docs referenced 10 system groups (including "License Type" and "Billing Period"). The actual seeder defines 8. The 2 extra were removed before shipping.
