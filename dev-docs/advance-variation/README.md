# Advanced Variations — Developer Reference Index

> **Last updated:** 2026-06-18
> **Implementation status:** Fully shipped in the free plugin. No Pro dependency. All code in `fluent-cart` (free).

---

## File Map

| File | What it covers |
|---|---|
| [01-architecture.md](01-architecture.md) | Overview, free-plugin statement, key files, three entry-point diagrams (admin save / storefront render / asset enqueue), key classes |
| [02-database-schema.md](02-database-schema.md) | All three tables: `fct_atts_groups`, `fct_atts_terms`, `fct_atts_relations` — columns, indexes, migrator self-heal logic, `attribute_config` shape, `variation_identifier` format, seeder inventory |
| [03-cartesian-engine.md](03-cartesian-engine.md) | `AdvancedVariationService` — entry point, sanitization + caps, sync transaction, cartesian algorithm, ancestor inheritance, bulk relations write, bulk variant update, `AttrGroup`/`AttrTerm` resources |
| [04-storefront-renderer.md](04-storefront-renderer.md) | `AdvancedVariationRenderer` — render flow, 8 data attributes, 4 render modes, ARIA roles, hooks fired, asset enqueue |
| [05-storefront-js.md](05-storefront-js.md) | `AdvancedVariationSelector.js` — registration, `init()`, default selection, identifier matching, WAI-ARIA keyboard model, progressive narrowing, cart integration, events, SCSS pill styles |
| [06-admin-ui.md](06-admin-ui.md) | Attribute Manager Vue SPA — split-pane layout, group form, term form, drag-reorder, `VariationSelector.vue`, `ProductEditModel.js` state, admin menu |
| [07-hooks.md](07-hooks.md) | All registered hooks table, payload shapes, common pitfalls |
| [08-configuration.md](08-configuration.md) | Variation type system, `settings` JSON (type/styling), seeder, `attribute_config`, asset page types |

---

## Quick Reference

### Key Classes

| Class | Path | Role |
|---|---|---|
| `AdvancedVariationService` | `app/Services/AdvancedVariationService.php` | Cartesian engine, sync, data hydration |
| `AdvancedVariationRenderer` | `app/Services/Renderer/AdvancedVariationRenderer.php` | PHP storefront HTML renderer |
| `AdvancedVariationHandler` | `app/Hooks/Handlers/AdvancedVariationHandler.php` | All variation filters + actions |
| `AttributesHandler` | `app/Hooks/Handlers/AttributesHandler.php` | Attribute admin hooks, seeder trigger |
| `AttributesController` | `app/Http/Controllers/AttributesController.php` | HTTP layer for groups + terms CRUD |
| `AttrGroupResource` | `api/Resource/AttrGroupResource.php` | Group business logic |
| `AttrTermResource` | `api/Resource/AttrTermResource.php` | Term business logic |
| `AttributeSeeder` | `database/Seeder/AttributeSeeder.php` | Seeds 8 system groups; slug-idempotent |

### Key Methods

| Method | What it does |
|---|---|
| `AdvancedVariationService::syncVariantOption($productId, $data)` | Entry point for cartesian sync — called only via `fluent_cart/product/variant_option_sync` filter |
| `AdvancedVariationService::hydrateProductData($product)` | Attaches `attr_map` to each variant for storefront display |
| `AdvancedVariationRenderer::render($selectorStyle)` | Emits `.fct-advanced-variation-wrap` HTML; returns `true` if markup was emitted |
| `AttrGroupResource::getLibrary()` | Two-pass: up to 200 groups + batched term counts; for product editor picker |
| `AttrTermResource::create()` | Bulk insert with in-memory slug dedup (no per-term round-trip) |

### Common Pitfalls

- **`fluent_cart/product/variant_option_sync` must set `payload['handled'] = true`** — forgetting this causes the default simple-variation sync to also run
- **`variation_identifier` format must match between PHP and JS** — both use numeric `asort` + `_` join; any divergence breaks the JS lookup
- **`attribute_config` in `ProductDetail.other_info` is DB-derived, not caller-trusted** — the cartesian engine re-derives group ownership from `term.group_id` even if the payload claims different groups
- **`fluentCartSingleProductVariationChanged` is not a CustomEvent** — it's a direct method call to `window.fluentCartSingleProduct?.selectVariation()`. Only `fluentCartAdvVariationImageChanged` is a dispatched `CustomEvent`
- **`getLibrary()` caps at 200 groups** — stores with >200 attribute groups see truncated results in the product editor picker; no pagination in library mode
