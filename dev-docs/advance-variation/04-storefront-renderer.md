# Advanced Variations — PHP Storefront Renderer

> **Last updated:** 2026-06-18
> **Status:** Fully in the free plugin (`app/Services/Renderer/AdvancedVariationRenderer.php`).
> See [README.md](README.md) for the full file map.

---

## Entry Point

`ProductRenderer::renderVariationDisplay()` fires `apply_filters('fluent_cart/product/render_advanced_variation', $context)`.

`AdvancedVariationHandler` listens and delegates to `AdvancedVariationRenderer::render($selectorStyle = 'auto')`.

**Return value:** `bool` — `true` only when markup was actually emitted. `false` on every early bail (product not configured, no active variants, empty `attribute_config`, etc.). The handler propagates this bool into `$context['rendered']` so the core product template knows whether to skip its default variation block.

---

## Render Flow

1. Load the product's active variants with `attrMap` (eager-loaded `AttributeRelation` with term and group) and `media` (variant thumbnail).
2. Read `attribute_config` from `ProductDetail.other_info` — early bail if empty.
3. Resolve all term IDs and group IDs from `attribute_config` in **batched queries** (one for terms, one for groups) — no N+1.
4. Build `$variationMap`: for each active variant, numerically sort its term IDs, join with `_` → `variation_identifier`; map identifier → `variantId`.
5. Build `$variantData`: `variantId → {stock, title}`. Title is the raw `variation_title` value — `esc_attr` on the JSON handles the attribute context; JS renders via `textContent` to avoid double-encoding.
6. Build `$attrConfigForJs`: re-encodes `attribute_config` as `{groupId: [termId, ...]}` for the JS selector's `data-attribute-config` attribute.
7. Detect **primary visual group**: first group in `attribute_config` with `settings.type === 'color'` or `'image'`. Stores its `$primaryGroupId`.
8. Build `$termImageMap`: for each term in the primary group, find the first active variant whose `variation_identifier` contains that term's ID, then take `variant.media[0].url`. Maps `termId → imageUrl`.
9. JSON-encode all maps with `?: '{}'` fallback to guard against empty arrays producing invalid output.
10. Read `default_variation_id` from `ProductDetail`.
11. `safeCssColor()` — called on every `settings.color` value before emitting any inline `background-color`. Whitelists hex, `rgb()`, `rgba()`, and CSS named colors. Returns empty string on anything else, preventing CSS injection via stored term settings.
12. Emit `.fct-advanced-variation-wrap` div with all data attributes, then render each group.

---

## Emitted Data Attributes

All on the `.fct-advanced-variation-wrap` element:

| Attribute | Value shape | Purpose |
|---|---|---|
| `data-variation-map` | `{"142_199_203": 88, "142_199_204": 89, ...}` | Identifier string → variant ID; JS lookup key |
| `data-variant-data` | `{"88": {"stock": 5, "title": "Red / Cotton / XL"}, ...}` | Per-variant stock + display title |
| `data-attribute-config` | `{"12": [101, 102, 103], "7": [44, 45]}` | DB-authoritative group → term ownership; used by progressive narrowing |
| `data-primary-group-id` | `12` | First color/image group ID; triggers gallery swap events |
| `data-term-image-map` | `{"101": "https://cdn/.../red.jpg", ...}` | Term ID → image URL for the primary visual group |
| `data-product-id` | `42` | |
| `data-default-variation-id` | `88` or `0` | Merchant's configured default variant |
| `data-selector-style` | `"auto"` \| `"pill"` \| `"dropdown"` | Override for all groups; `"auto"` = per-group `settings.styling` |

---

## Four Render Modes Per Group

Chosen by `settings.type` (on the `fct_atts_groups` row) + `settings.styling`:

| Group type | Styling | Method | What it renders |
|---|---|---|---|
| `color` | `dropdown` | `renderColorDropdown` | Combobox/listbox with color swatches in dropdown options |
| `image` | `dropdown` | `renderImageDropdown` | Thumbnails in dropdown options |
| any | `dropdown` | `renderAttributeDropdown` | Plain `<select>` with text options |
| any | `button` (default) | `renderAttributeSwatches` | Radiogroup of radio-button pills |

`data-selector-style = "auto"` lets each group use its own `settings.styling`. Setting it to `"pill"` or `"dropdown"` forces all groups into that mode regardless of their `settings`.

---

## Accessibility

**Swatch / radiogroup mode:**
- Container: `role="radiogroup"` with `aria-label` = group title
- Each pill: `role="radio"`, `aria-checked="true|false"`, `tabindex="0|−1"` (roving tabindex), `data-term-id`, `data-group-id`
- Pill sub-elements by type:
  - Color: `.fct-swatch-color` > `.fct-swatch-dot` (round; inline `background-color`) + `.fct-swatch-text`
  - Image: `.fct-swatch-image` > `.fct-swatch-thumb` (24×24, `rounded-none`) + `.fct-swatch-text`
  - Text/options: `.fct-swatch-label` (bare title only)

**Dropdown mode:**
- Wrapper: `role="combobox"`, `aria-expanded`, `aria-haspopup="listbox"`
- Options list: `role="listbox"`
- Each option: `role="option"`, `aria-selected`, `data-term-id`, `data-group-id`

---

## Hooks Fired

Both fired inside the group render loop — one array payload per hook (per hook rules):

| Hook | Type | When | Payload |
|---|---|---|---|
| `fluent_cart/product/single/before_variant_item` | action | Before rendering each group's swatches/dropdown | `[product, group, terms, attribute_config, scope: 'attribute_selector_group']` |
| `fluent_cart/product/single/after_variant_item` | action | After rendering each group's swatches/dropdown | Same |

---

## Asset Enqueue

**Page-level enqueue** (fires on `wp_enqueue_scripts`):

Page types gated (filterable via `fluent_cart/advanced_variation/asset_page_types`):
- `single_product`
- `shop`
- `product_taxonomy`

Excluded intentionally: cart, checkout, receipt, login, registration, customer dashboard.

Handles:
- `fluent-cart-advanced-variation-style` → `public/single-product/advanced-variations.scss`
- `fluent-cart-advanced-variation-public` → `public/single-product/advanced-variation-public.js`

**On-demand enqueue** (fires on `do_action('fluent_cart/advanced_variation/enqueue_assets')`):

Fired from multiple Gutenberg blocks, the quick-view modal, and any product purchase surface. A static guard (`static $enqueued = false`) ensures the assets are registered exactly once per request regardless of how many times the action fires.
