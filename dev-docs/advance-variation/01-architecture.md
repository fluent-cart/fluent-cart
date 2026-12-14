# Advanced Variations — Architecture Overview

> **Last updated:** 2026-06-18
> **Status:** Fully in the free plugin. No Pro dependency. No `isProActive()` gates.
> See [README.md](README.md) for the full file map.

---

## What It Does

Advanced Variations is a product variation type that uses reusable **global attribute groups** (Color, Size, Material, etc.) and **terms** (Red, XL, Cotton, etc.) linked to product variants via a relation table. Instead of defining variation options per-product, merchants define a global attribute library once and reuse it across products.

The cartesian engine automatically generates all variant combinations from the selected group+term assignments, inheriting price/stock from the nearest existing variant when the combination matrix is reshaped.

---

## Everything Is in the Free Plugin

All code — DB schema, migrations, seeder, controllers, resources, services, storefront renderer, storefront JS, and admin Vue — lives in `fluent-cart` (free). There is no `isProActive()` gate anywhere in the advanced variation code path.

> **Note:** There is a stale comment in `Helper::getVariationTypes()` (lines 711–714) referencing a Pro crown lock. This comment is inaccurate — the runtime contains no such lock. The constant `Helper::PRODUCT_TYPE_ADVANCE_VARIATION = 'advanced_variations'` and the type registration are unconditional.

---

## Key Files

| File | Role |
|---|---|
| `app/Models/AttributeGroup.php` | ORM for `fct_atts_groups` |
| `app/Models/AttributeTerm.php` | ORM for `fct_atts_terms` |
| `app/Models/AttributeRelation.php` | ORM for `fct_atts_relations` |
| `database/Migrations/AttributeGroupsMigrator.php` | DDL for `fct_atts_groups` |
| `database/Migrations/AttributeTermsMigrator.php` | DDL for `fct_atts_terms` |
| `database/Migrations/AttributeObjectRelationsMigrator.php` | DDL for `fct_atts_relations` |
| `database/Seeder/AttributeSeeder.php` | Seeds 8 system attribute groups (slug-idempotent) |
| `app/Hooks/Handlers/AdvancedVariationHandler.php` | All variation hooks: sync, render, asset enqueue, gallery data |
| `app/Hooks/Handlers/AttributesHandler.php` | Attribute admin hooks: seeder trigger, menu, filter options |
| `app/Http/Controllers/AttributesController.php` | Groups + terms CRUD HTTP controller |
| `app/Http/Controllers/ProductVariationController.php` | Handles `variants/bulk-update` |
| `api/Resource/AttrGroupResource.php` | Group CRUD business logic |
| `api/Resource/AttrTermResource.php` | Term CRUD business logic |
| `app/Services/AdvancedVariationService.php` | Cartesian engine, sync, hydration |
| `app/Services/Renderer/AdvancedVariationRenderer.php` | PHP storefront renderer (emits HTML + data attributes) |
| `app/Services/Filter/AttrGroupFilter.php` | Admin table filter for groups |
| `app/Services/Filter/AttrTermFilter.php` | Admin table filter for terms |
| `app/Http/Routes/api.php` | Routes: `options/attr/…` (groups/terms) + `products/{id}/variants/bulk-update` |
| `app/Http/Requests/AttrTermRequest.php` | Request validation for term create |
| `app/Http/Requests/AttrTermUpdateRequest.php` | Request validation for term update |
| `app/Http/Requests/BulkUpdateVariantRequest.php` | Request validation for bulk variant update |
| `resources/public/single-product/AdvancedVariationSelector.js` | Interactive variation selector (ES6 class) |
| `resources/public/single-product/advanced-variation-public.js` | Registers the selector on `window.FluentCartVariationControllers.advanced` |
| `resources/public/single-product/advanced-variation.config.js` | Config constants for the JS selector |
| `resources/public/single-product/advanced-variations.scss` | Storefront pill styles |
| `resources/admin/Modules/Attributes/AttrGroups.vue` | Attribute Manager — main split-pane page |
| `resources/admin/Bits/Components/VariationSelector.vue` | Read-only variant label component (admin) |
| `resources/admin/Models/Product/ProductEditModel.js` | Product edit state: `default_variation_id`, compare-price validation, bulk update |

---

## Entry Points

### Admin save path

```
AddGroupModal.vue → POST options/attr/group/
  → AttributesController::createGroup()
  → AttrGroupResource::create()
  → fct_atts_groups INSERT

ProductEditModal.vue saves variants → POST products/{id}/variant-options
  → ProductController::update()
  → ProductResource::syncVariantOption()
      apply_filters('fluent_cart/product/variant_option_sync', $payload)
          AdvancedVariationHandler checks variation_type === 'advanced_variations'
          sets payload['handled'] = true
          calls AdvancedVariationService::syncVariantOption($productId, $data)
              cartesian engine → fct_product_variations + fct_atts_relations
              persists attribute_config → ProductDetail.other_info
              do_action('fluent_cart/product/variants_updated', [...])
```

### Storefront render path

```
Single product page request
  → ProductRenderer::renderVariationDisplay()
      apply_filters('fluent_cart/product/render_advanced_variation', $context)
          AdvancedVariationHandler delegates to:
          AdvancedVariationRenderer::render($selectorStyle)
              loads variants + attrMap + media (batched)
              reads attribute_config from ProductDetail.other_info
              emits .fct-advanced-variation-wrap with 8 data-* attributes
              renders swatches/dropdowns per group render mode
              returns true (emitted) or false (bailed)

Page load → advanced-variation-public.js
  → window.FluentCartVariationControllers.advanced = AdvancedVariationSelector
  → free core instantiates: new AdvancedVariationSelector().init(container)
      parses data-* attributes
      wires listeners + WAI-ARIA keyboard model
      applies default selection (default_variation_id → in-stock → first)
```

### Asset enqueue path

```
// Page-level enqueue (single_product, shop, product_taxonomy)
wp_enqueue_scripts
  → AdvancedVariationHandler checks TemplateService::getCurrentFcPageType()
  → Vite::enqueueStyle('fluent-cart-advanced-variation-style', ...)
  → Vite::enqueueScript('fluent-cart-advanced-variation-public', ...)

// On-demand enqueue (Gutenberg blocks, quick-view, etc.)
do_action('fluent_cart/advanced_variation/enqueue_assets')
  → static guard (enqueues once per request maximum)
  → same Style + Script handles above
```

---

## Key Classes

| Class | Path | Role |
|---|---|---|
| `AdvancedVariationService` | `app/Services/AdvancedVariationService.php` | Cartesian engine + variant sync + data hydration |
| `AdvancedVariationRenderer` | `app/Services/Renderer/AdvancedVariationRenderer.php` | PHP storefront HTML renderer |
| `AdvancedVariationHandler` | `app/Hooks/Handlers/AdvancedVariationHandler.php` | Wires all variation filters and actions |
| `AttributesHandler` | `app/Hooks/Handlers/AttributesHandler.php` | Wires attribute admin hooks, seeder trigger |
| `AttributesController` | `app/Http/Controllers/AttributesController.php` | HTTP layer for groups + terms CRUD |
| `AttrGroupResource` | `api/Resource/AttrGroupResource.php` | Group business logic (create, update, delete, get, library) |
| `AttrTermResource` | `api/Resource/AttrTermResource.php` | Term business logic (bulk create, update, delete, reorder) |
| `AttributeSeeder` | `database/Seeder/AttributeSeeder.php` | Seeds 8 system groups; slug-idempotent |

---

## Common Pitfalls

- **Never remove `is_system` from `$fillable` exclusion** — `AttributeGroup::$fillable` deliberately omits `is_system`. If it were included, the API could overwrite the system flag on seeded groups.
- **`fluent_cart/product/variant_option_sync` must set `handled = true`** — if a custom handler forgets this, the default simple-variation sync also runs, corrupting the variant table.
- **`variation_identifier` format must match between PHP and JS** — both use numerically sorted, `_`-joined term IDs. Any divergence breaks the JS → variantId lookup.
- **Stale comment in `Helper::getVariationTypes()`** — the comment references a Pro crown lock that does not exist at runtime. Ignore it.
