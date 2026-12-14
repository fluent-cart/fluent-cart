# Storefront Appearance — Spacing & Radius Tokens

> **Last updated:** 2026-10-01
> Status: **three radius tokens are printed** — `--fct-card-radius`, `--fct-btn-radius`, `--fct-input-radius` — from Settings → Appearance (see [Printed by FluentCart](#printed-by-fluentcart)). Every other token here is still a stylesheet contract only: nothing prints it.

---

## The Contract in One Line

Storefront radius, padding and spacing read a `--fct-*` token and fall back to the value the surface already had, the same way colours do ([04-stylesheet-contract.md](04-stylesheet-contract.md)):

```scss
border-radius: var(--fct-btn-radius, 8px);
```

With no token set, every fallback applies, and the storefront compiles to exactly the CSS it had before. To opt in, declare the token on `:root`, from a theme, from custom CSS, or later from an Appearance setting:

```css
:root { --fct-card-radius: 20px; --fct-btn-radius: 999px; --fct-grid-gap: 40px; }
```

Every token takes **one length** (`16px`, `1rem`, `0`). Many surfaces read a token into a single side (`padding-top`, `border-top-left-radius`), where a shorthand like `24px 20px` is invalid and the whole declaration is dropped.

A token set this way unifies every surface that reads it. Surfaces that used different literals (a 6px modal input and an 8px page input, say) all take the one value.

---

## Printed by FluentCart

`FrontendTheme::buildCss()` writes these three into the same `:root{}` block as the colours (`<style id="fluent-cart-storefront-colors">`, `wp_head` priority 100), after the colour declarations. The block prints when there are radii, colours or both.

| Role (`appearance_radius` key) | Token | Customize | Inherit from theme | Default |
|---|---|---|---|---|
| `card` | `--fct-card-radius` | Owner's px | What the theme states | not printed |
| `btn` | `--fct-btn-radius` | Owner's px | What the theme states | not printed |
| `input` | `--fct-input-radius` | Owner's px | What the theme states | not printed |

- **Customize:** the Border radius section stores one typed length per role. A bare number means pixels (`12` → `12px`); `px`, `rem` and `em` keep their unit (`1em`, `0.5rem`); any other unit is refused, in the field and on save. An empty input is unset and keeps the stylesheet fallback.
- **Inherit:** `ThemePalette::radii()` (site editor first, then the active theme's settings reader; filter `fluent_cart/theme/radius_roles`). A role the theme doesn't state is not printed.
- **Grammar:** one length — `0` or a non-negative number with `px`, `rem` or `em` (`RadiusPalette::sanitizeLength()`). `%`, negatives, `var()` and `calc()` are refused. Values are re-checked after the `fluent_cart/theme/storefront_radii` filter.
- The registry is `RadiusPalette::roles()`. It is not filterable: every role maps to a token the shipped stylesheets read.
- `--fct-container-radius`, `--fct-popup-radius`, `--fct-badge-radius`, `--fct-variant-radius` and all padding/spacing tokens are not printed by FluentCart.

---

## The Tokens

### Radius

| Token | Surfaces |
|---|---|
| `--fct-btn-radius` | Standard-size action buttons: add to cart, buy now, place order, view cart / checkout, portal and review action buttons. |
| `--fct-input-radius` | Text inputs, selects and custom select triggers, textareas, the coupon field, search fields, quantity boxes. Grouped inputs round only their outer corners, each corner reading the token. |
| `--fct-card-radius` | Product cards (grid, list, carousel, similar products) and their image corners (`calc(token - 1px)`). |
| `--fct-container-radius` | Content boxes: checkout sections and summary, payment-method boxes, receipt boxes, portal cards, review boxes, pricing-table cards, the product gallery, the media carousel, alerts. |
| `--fct-popup-radius` | Modals and dialogs, dropdowns, popovers, tooltips, the quick-view modal. |
| `--fct-badge-radius` | Badges, tags, chips, status and tax pills. |
| `--fct-variant-radius` | Variant option buttons, swatches and pills. |

### Padding

| Token | Surfaces |
|---|---|
| `--fct-btn-padding-y` / `-x` | The same buttons as `--fct-btn-radius`. |
| `--fct-input-padding-y` / `-x` | The same fields as `--fct-input-radius`. Sides reserved for an icon or an inline button (the search icon, the coupon Apply button, a select's arrow) keep their literal. |
| `--fct-card-padding` | Product cards' **horizontal** content padding (title, price, rating, excerpt). The card's outer `p-1` is cancelled by the image's negative margins, so it is not a token. |
| `--fct-container-padding-y` / `-x` | Inner padding of the containers above, one axis each, like the button and input tokens. Single-side rules read their axis (`padding-top` reads `-y`, `padding-left` reads `-x`). Shorthand rules read both: `padding: var(--fct-container-padding-y, …) var(--fct-container-padding-x, …)`, so a box that falls back to `24px 20px` keeps both values until the tokens are set. |

### Spacing

| Token | Surfaces |
|---|---|
| `--fct-section-spacing` | Vertical space between major blocks: checkout sections, product-page blocks (title, prices, excerpt, variants), portal sections, receipt sections. Used as margin, padding beside a divider, or gap. |
| `--fct-field-spacing` | Vertical space between form fields (login, registration, review and portal forms). |
| `--fct-grid-gap` | Gap between product cards in grids, lists and related / similar products. |

---

## Writing Rules

1. **Fallback is the value that compiles today**, in the same shorthand or longhand form. When the file's `@config` loads the shared scales (`resources/styles/tailwind/extends/spacing.js`, `borderRadius.js`), take an on-scale value from the scale rather than copying it:

   ```scss
   padding: var(--fct-btn-padding-y, theme('spacing.3')) var(--fct-btn-padding-x, theme('spacing[2.5]'));
   border-radius: var(--fct-btn-radius, theme('borderRadius.DEFAULT'));
   ```

   Tailwind resolves `theme()` at build time, so the compiled CSS is the same literal. Fractional keys need brackets (`spacing[2.5]`, not `spacing.2.5`, which fails the build). Radii read `borderRadius`, never `spacing`:
   - the shared keys: xs 4, sm 6, DEFAULT 8, lg 16, xl 18;
   - `[0.75]` 3, `[1.25]` 5, `[1.75]` 7, `[2.5]` 10, `[3]` 12 and `[5]` 20, added for these tokens and named like `spacing.js` (value ÷ 4);
   - Tailwind's own `md` (`0.375rem`) and `full` (`9999px`), which the configs keep because they `extend`.

   `spacing.js` gained `1.25` (5px), `1.75` (7px) and `3.75` (15px) for the same reason. No template uses those steps, so they generate no utilities.

   A stylesheet with no `@config` reads Tailwind's default scale, where `spacing.3` is `0.75rem`, not 12px. Such files therefore load one of two small configs:
   - `resources/styles/tailwind/scales.config.js` loads both shared scales. It is used by the media and product carousels, `confirmation`, `order-review` and `product-categories-list`, none of which use `@apply`.
   - `resources/styles/tailwind/radius.config.js` loads only the radius scale. It is used by the checkout `login` and `registration` forms. Their `@apply` spacing is Tailwind's default `rem` scale, and loading `spacing.js` would turn it into `px`, which differs whenever a theme changes the root font size. Their spacing fallbacks read that same default scale (`theme('spacing[2.5]')` is `0.625rem` there).

   The only literal left is reviews' `999px` tooltip pill, which isn't `full`.
2. **Replace in place.** A declaration stays in its rule, media query and gate block.
3. **Never declare a global token in a stylesheet.** That would restyle every surface that reads it and move the Default look.
4. **Scoped variables stay the fallback.** `checkout-iframe.scss` shares `--fct-modal-checkout-border-radius` across buttons, inputs and boxes. Each use reads its own token first: `var(--fct-btn-radius, var(--fct-modal-checkout-border-radius))`. The media carousel wires `--fct-carousel-border-radius: var(--fct-container-radius, theme('borderRadius[3]'))`.
5. **Leave it alone when it doesn't clearly fit.** This covers `0`, circles, icon-only and close buttons, negative margins, thumbnails, table cells, and dropdown option padding. A wrong mapping only shows up the day someone sets the token.

---

## Not Covered Yet

- **Block stylesheets** under `resources/admin/BlockEditor/**/style/` (31 files). Some load on the storefront (sale and sold-out badges, product image), and they still use literals.
- **Popup and drawer inner padding.** There is no popup-padding token.
- **Pill buttons whose padding compiles to one value** (`p-2`, `p-3`: the apply-filter, pricing-table and login submit buttons). A `y x` pair changes the compiled form, so only their radius is tokenised.
- **Review list gaps.** `--fct-grid-gap` is for product cards.

---

## Tests

No automated test covers the tokens. The Vitest source guard was removed because it read stylesheet text and could not prove the Default look is unchanged. That was proven when the tokens landed by compiling every storefront stylesheet (sass → Tailwind → autoprefixer) at `develop` and on the branch, swapping each token for its fallback, and diffing the effective declarations per rule. All files were identical. When you add a token use, check it the same way, or in the browser by comparing `getComputedStyle` with and without a token on `:root`. The card has `transition-all`, so read the value after 200ms.
