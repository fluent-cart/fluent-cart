# Advanced Variations — Configuration

> Last updated: 2026-06-18

All configuration described here lives in the **free** plugin.

---

## 1. Variation type system

### `Helper::PRODUCT_TYPE_ADVANCE_VARIATION`

```php
const PRODUCT_TYPE_ADVANCE_VARIATION = 'advanced_variations';
```
(`app/Helpers/Helper.php:25`)

### `Helper::getVariationTypes($withLabel = true)`

Returns the variation-type map (or, with `$withLabel = false`, just the keys):

```php
[
    'simple'              => 'Simple',
    'simple_variations'   => 'Simple Variations',
    'advanced_variations' => 'Advanced Variations',
]
```

`advanced_variations` is registered **directly in the base array** and then re-broadcast through `apply_filters('fluent_cart/variation_types', $types)`. It is advertised in free so the variation-type dropdown can offer it — **there is no Pro gate**. `AdvancedVariationHandler` also re-adds the same key via the `fluent_cart/variation_types` filter, so it remains present regardless of which side registers first.

A product becomes an advanced-variation product when its `detail.variation_type === 'advanced_variations'`.

---

## 2. Attribute type + styling settings

Each attribute group row in `fc_atts_groups` carries a `settings` JSON column:

| Key | Values | Effect |
|---|---|---|
| `type` | `options` (default), `color`, `image` | Controls how the editor renders the term picker, and how the renderer paints terms (text chip / color swatch+dot / image thumbnail) |
| `styling` | `dropdown`, `button` (default) | Controls the storefront selector control — dropdown vs. swatch/button row |

How they flow:

- **Admin form** — `AddGroupModal` / `EditGroupModal` bind `el-select` directly to `settings.type` and `settings.styling`.
- **Term form** — `TermForm` reads `groupType` and switches its inputs: `color` shows swatch grid + `el-color-picker` + hex; `image` shows the WP media uploader + URL field; `options` shows title only.
- **Renderer** — `AdvancedVariationRenderer` branches on `type` × `styling`:
  - `color` + `dropdown` → color dropdown
  - `image` + `dropdown` → image dropdown
  - any + `dropdown` → plain attribute dropdown
  - else → attribute swatches

JSON encoding for these settings must use `JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES` to match the model mutators (the seeder hard-codes the same flags because bulk `insert()` bypasses mutators).

---

## 3. Attribute seeder — system groups

`database/Seeder/AttributeSeeder.php`, run via `add_action('fluent_cart/after_migrate', [AttributeSeeder::class, 'seed'])`.

### Shipped system groups (`is_system = 1`)

The seeder ships **8** system groups (the in-code comments reference "10 canonical" templates, but the row array defines 8):

| Slug | `settings.type` | Sample terms |
|---|---|---|
| `color` | `color` | Red `#ef4444`, Blue `#3b82f6`, Green `#22c55e`, Yellow `#eab308`, Black `#000000`, White `#ffffff`, Grey `#6b7280`, Gold `#d4af37`, Silver `#c0c0c0`, Beige `#f5f5dc` |
| `size` | (default `options`) | XS, S, M, L, XL, XXL |
| `material` | `options` | Cotton, Polyester, Silk, Wool, Leather, Linen, Nylon, Wood, Metal, Plastic |
| `storage` | `options` | 64 GB, 128 GB, 256 GB, 512 GB, 1 TB, 2 TB |
| `memory` (Memory (RAM)) | `options` | 4 GB, 8 GB, 16 GB, 32 GB, 64 GB |
| `weight` | `options` | 100 g, 250 g, 500 g, 1 kg, 2 kg, 5 kg |
| `style` | `options` | Classic, Modern, Vintage, Minimalist |
| `pattern` | `options` | Solid, Striped, Checked, Floral, Geometric |

Only the `color` group ships a `settings` JSON (`{"type":"color"}`); the rest default to `options` (stored `NULL`). Color terms store their hex in `term.settings.color` so the swatch renderer can read it. Each term gets a sequential `serial` (1..N) used as the sort key.

### Slug-idempotent behaviour

Idempotency is **slug-based, not table-emptiness-based**. The seeder:

1. Computes `$systemSlugs` (its 8 canonical slugs).
2. Selects which of those slugs already exist (`AttributeGroup::whereIn('slug', $systemSlugs)`).
3. Inserts only the **missing** canonical slugs.

It never touches merchant-created rows (which are `is_system = 0` and have non-canonical slugs), and never duplicates a system row. A merchant upgrading from an older build that already created some groups still gets the missing canonical templates backfilled.

### Transaction + in-transaction re-check

The group insert + per-group term inserts run inside a single DB transaction (`beginTransaction` / `commit` / `rollBack`). A partial failure would otherwise leave some groups seeded and others empty — and because the guard is slug-based, the next activation would treat the partially-seeded slugs as "already present" and skip them, leaving their terms permanently missing.

Inside the transaction the seeder **re-computes the missing-slug set** before inserting, closing the race window between the pre-flight check and `beginTransaction()` — if a parallel activation inserted any of the slugs meanwhile, the `slug` UNIQUE constraint can't trip. Any throw rolls back and rethrows so the activation surfaces a visible failure rather than committing a half-seeded state.

---

## 4. `ProductDetail.other_info` → `attribute_config`

The selected attribute structure for an advanced-variation product is stored in `ProductDetail.other_info['attribute_config']`:

```php
[
    ['group_id' => 12, 'variants' => [101, 102, 103]],  // term IDs chosen for group 12
    ['group_id' => 18, 'variants' => [201, 202]],
    // …
]
```

- **Written by** `AdvancedVariationService` after the cartesian variant sync. It stores the **DB-derived** real-group structure (read back from `AttributeRelation`), not the caller-supplied input — so a caller passing wrong group_ids can't persist its lie into `other_info`.
- **Read by** the storefront renderer (`AdvancedVariationRenderer`), the gallery handler (`fluent_cart/product/gallery_variation_data` — extracts `group_id`s and the primary visual group's term IDs), and the JS selector. `VariationSelector.vue`'s `groupOrder` prop is the `group_id` sequence from this config.

---

## 5. Asset page types

Default set gating storefront selector assets (`advanced-variations.scss`, `advanced-variation-public.js`):

```php
['single_product', 'shop', 'product_taxonomy']
```

Filterable via `fluent_cart/advanced_variation/asset_page_types`. Compared against `TemplateService::getCurrentFcPageType()` in `wp_enqueue_scripts`.

**Intentionally excluded** (to avoid paying the asset weight where no advanced-variation selector renders): cart, checkout, receipt, login, registration, customer dashboard. (Product purchase surfaces that aren't one of the three page types — carousels, related products, quick-view, etc. — pull the assets on demand via the `fluent_cart/advanced_variation/enqueue_assets` action instead.)

---

## Common pitfalls

- **Never remove `is_system` from `AttributeGroup`'s fillable-exclusion (guarded) list.** If `is_system` becomes mass-assignable, the attribute group API would let any update flip a seeded group's `is_system` flag, breaking the seeder's slug-based idempotency guarantees and the system-row protections.
- **Never set `variation_type = advanced_variations` without first calling `syncVariantOption`.** The renderer reads `attribute_config` from `other_info`; if you flip the type but skip the sync, `attribute_config` stays empty, `render()` no-ops (returns `false`), and the storefront shows no selector.
