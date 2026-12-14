# Advanced Variations — Storefront JavaScript Selector

> **Last updated:** 2026-06-18
> **Status:** Fully in the free plugin (`resources/public/single-product/`).
> See [README.md](README.md) for the full file map.

---

## Files

| File | Role |
|---|---|
| `AdvancedVariationSelector.js` | ES6 class with private `#` fields; all selector logic |
| `advanced-variation-public.js` | Entry point; registers the class on the global controllers registry |
| `advanced-variation.config.js` | Config constants (CSS classes, selector strings, etc.) |
| `advanced-variations.scss` | Storefront pill/swatch styles |

---

## Registration

`advanced-variation-public.js` registers the controller:

```js
window.FluentCartVariationControllers.advanced = AdvancedVariationSelector;
```

The free core's `SingleProduct.js` reads `variation_type` from the product data and instantiates whichever controller is registered under that key:

```js
const ControllerClass = window.FluentCartVariationControllers[variationType];
if (ControllerClass) new ControllerClass().init(container);
```

---

## `init(container)`

1. Finds `.fct-advanced-variation-wrap` inside `container`.
2. Parses all `data-*` attributes: `variation-map`, `variant-data`, `attribute-config`, `primary-group-id`, `term-image-map`, `product-id`, `default-variation-id`, `selector-style`.
3. Builds internal state: `#selectedTerms` (Map: `groupId → termId`), `#variationMap`, `#variantData`, `#attributeConfig`, `#termImageMap`.
4. Wires all event listeners (swatch clicks, dropdown changes, keyboard events, cart button interactions).
5. Calls `#applyDefaultSelection()` to set the initial state.

---

## Default Selection Resolution Order

1. **Merchant's `default_variation_id`** — reverse-mapped to its term set via `#variationMap` (look up `variation_identifier` → parse back to `[termId, ...]`).
2. **First in-stock identifier** — iterates `#variationMap` in insertion order, picks the first where `stock > 0`.
3. **First identifier** — unconditional fallback.

---

## `variation_identifier` Matching

`#buildIdentifier()` collects one `selectedTerm` per group from `#selectedTerms`, numeric-sorts the IDs, joins with `_`.

This must match the PHP renderer's format exactly — both use `asort` then `_`-join on term IDs. Any divergence between PHP and JS breaks the `#variationMap` lookup.

If any group has no selected term, `#buildIdentifier()` returns `null` — no variant can be resolved until all groups have a selection.

---

## WAI-ARIA Keyboard Model

### Swatch / radiogroup mode

- Each group container has `role="radiogroup"`.
- **Roving tabindex**: only the currently selected pill has `tabindex="0"`. All others have `tabindex="-1"`.
- `ArrowRight` / `ArrowDown`: move focus to next pill, skipping `.disabled` swatches, with wrap-around.
- `ArrowLeft` / `ArrowUp`: move focus to previous pill, same rules.
- `Home`: focus first non-disabled pill.
- `End`: focus last non-disabled pill.
- Selection on `click` or `Enter`/`Space` keydown.

**Critical ordering:** `target.click()` is called **before** `target.focus()`. Reason: if focus fires first, the browser paints a focus ring on the newly-focused (but not-yet-selected) pill for one frame, then the click fires and the ring moves. The reversed order eliminates the visual flash.

### Dropdown / combobox mode

- Trigger element: `role="combobox"`, `aria-expanded="true|false"`, `aria-haspopup="listbox"`.
- Options list: `role="listbox"`.
- Each option: `role="option"`, `aria-selected="true|false"`.
- `Enter` / `Space`: select focused option, close listbox.
- `Escape`: close listbox without changing selection.
- `ArrowDown` / `ArrowUp`: navigate options.
- `focusout` on the combobox: close listbox.

---

## Progressive Narrowing

`#updateProgressiveNarrowing()` runs after every selection change.

Uses `data-attribute-config` (DB-authoritative group→term ownership) to determine which terms are reachable given current selections:

1. For each group, collect the set of term IDs that appear in at least one active `variation_identifier` compatible with the other groups' current selections.
2. Any term NOT in that reachable set gets disabled (`.disabled` class + `aria-checked="false"` + `tabindex="-1"` for swatches; `disabled` attribute for dropdown options).

This ensures a customer can never reach an impossible combination (e.g., "Red + Wool" if that variant doesn't exist).

---

## Cart Integration

On variant resolve, `#updateCartButtons()` mirrors the behavior of `SingleProduct.js#updateProductStatus`:

- Sets `data-cart-id="<variantId>"` on all Add-to-Cart and Buy-Now buttons.
- If variant is out of stock: replaces button text with the out-of-stock label, adds `disabled` attribute.
- If in stock: restores original button text, removes `disabled`.
- Buy-Now href: built as `?add-to-cart=<productId>&variation_id=<variantId>&quantity=<N>`.
- Hidden/visible state toggling on elements that should only show for specific variants.

The selector also calls `window.fluentCartSingleProduct?.selectVariation(variantId)` to notify the core product JS of the selection change.

---

## Events Dispatched

| Event | When | Detail |
|---|---|---|
| `fluentCartAdvVariationImageChanged` | When the resolved variant belongs to a different primary-visual-group term than the previous selection | `{ termId, imageUrl, productId }` |

> **Note:** `fluentCartSingleProductVariationChanged` is **not dispatched** by `AdvancedVariationSelector.js`. The core product JS is notified via `window.fluentCartSingleProduct?.selectVariation()` (a direct method call, not an event). Only `fluentCartAdvVariationImageChanged` is a `CustomEvent` dispatch from this file.

---

## SCSS Pill Styles

Unified pill shape: `rounded-md`, 35px height, for all three swatch types.

| State | Fill | Border |
|---|---|---|
| Resting | `bg-gray-100` | `1px solid transparent` (avoids black flash mid-transition) |
| Selected | `bg-white` | `1px solid` `gray-outline` color (raised appearance) |
| Disabled | `opacity-50` + `cursor: not-allowed` | — |

Per-type sub-elements:

| Swatch type | Sub-element | Visual |
|---|---|---|
| Color | `.fct-swatch-dot` | Round dot; inline `background-color` from `safeCssColor()` |
| Image | `.fct-swatch-thumb` | 24×24px square, `rounded-none` (no border radius on thumb) |
| Text/options | *(none)* | `.fct-swatch-text` label only |

`.fct-swatch-text` is always visible beside the dot or thumb, providing a text label even for color and image swatches.
