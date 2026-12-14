# Storefront Appearance — The Stylesheet Contract

> **Last updated:** 2026-09-27
> See [README.md](README.md) for the full file map.

---

## The Contract in One Line

Every colour in a storefront stylesheet reads a palette global and falls back to the colour that surface already had:

```scss
color: var(--fct-primary-text-color, #2F3448);
```

With no palette printed, the fallback applies, and a Default store looks exactly as it did. With a palette printed, the global wins.

---

## Scoped Aliases

Most stylesheets alias the globals into a scope first, and read the alias:

```scss
:root {
  --fct-checkout-btn-bg-color: var(--fct-btn-bg-color, var(--fct-checkout-primary-bg-color));
  --fct-checkout-btn-text-color: var(--fct-btn-text-color);
}
```

Scopes in use: `checkout`, `modal-checkout`, `cart-drawer`, `card`, `direct`, `shop`, `single-product`, `carousel` (Media Carousel's `--fct-carousel-*`), `review` (product reviews' `--fct-review-*`, #2929) and `customer-dashboard` (the customer portal's `--fct-customer-dashboard-*`, #2930), both below.

A custom property resolves on the element that declares it. So an alias declared on `:root` resolves against `:root`, and one declared inside the gate resolves against `body`. When you add an alias, declare it in **every** block that declares its siblings. The hover pair (#2898) is declared beside each resting pair for this reason.

---

## The No-Colors Gate

```scss
body:not(.fluent-cart-no-colors) {
  /* colour declarations + FluentCart's literal fallbacks */
}
```

A declaration whose `var()` can't resolve **still wins the cascade** and computes to `unset`. It doesn't fall back to the theme's rule, because that rule was already discarded. The only way to let a theme style an element is for FluentCart's declaration not to exist, and the gate does that.

`fluent-cart-no-colors` is only set under `inherit_from_theme` when nothing could be read from the theme. In that state, gated surfaces take the theme's own styling.

Since #2884, the literal fallbacks live under the gate in all six storefront stylesheets. Customize mode with unset colours keeps FluentCart's defaults too. (Before that, the fallbacks keyed off `.fluent-cart-theme` and customize lost the Place Order background.)

### Inside or outside the gate?

| Put it… | When | Examples |
|---|---|---|
| **Inside** | Themes plausibly style the element themselves, so standing aside should hand it to them | Buttons, inputs, product cards, checkout, shop filter and price slider |
| **Outside** | FluentCart's own controls that no theme styles, where standing aside would leave them unstyled or leaking element-wide `button` rules | Shop view switcher, filter/sort toggles, sort dropdown, carousels (#2899), toasts (#2902) |

Outside the gate, every `var()` **must** carry a fallback. Nothing else will style it.

---

## Stylesheets Bound to the Palette

| Stylesheet | Surfaces |
|---|---|
| `resources/public/checkout/style/checkout.scss` | Checkout page, address popup |
| `resources/public/checkout/style/checkout-iframe.scss` | Modal checkout |
| `resources/public/cart-drawer/cart-drawer.scss` | Cart drawer |
| `resources/public/product-card/style/product-card.scss` | Product cards |
| `resources/public/product-page/style/shop-app.scss` | Shop grid, filters, price slider, paginator, view switcher |
| `resources/public/single-product/single-product.scss`, `advanced-variations.scss`, `similar-product.scss` | Single product, variation picker, similar products |
| `resources/public/buttons/direct-checkout/style/style.scss` | Buy Now |
| `resources/public/buttons/add-to-cart/style/style.scss` | Add to Cart (secondary) |
| `resources/public/carousel/products/style/product-carousel.scss` | Product Carousel (#2899) |
| `resources/public/carousel/media/style/media-carousel.scss` | Media Carousel (#2899) |
| `resources/public/lib/toastify/toastify.min-1.12.0.css` | Toasts (#2902). This is FluentCart's own fork, edited in place. |
| `resources/public/single-product/reviews.scss` | Product reviews: summary, bars, chips, sort, review cards, thread modal, Write a Review drawer / modal / standalone form, pager, slider pagination. Also loaded by the Order Review page and the customer dashboard's review form. (#2929) |
| `resources/public/customer-profile/style/*.scss` (+ `element-plus/`, `scss/` partials and the portal's Vue template classes) | Customer portal: sidebar, menu, tables, cards, fields, buttons, pager, dialogs, empty states, the logged-out Login button, the loading skeleton in `app/Views/frontend/customer_app.php` (#2930) |

---

## Product Cards (`--fct-card-*`)

`product-card.scss` keeps most colour rules inside the gate. Outside it:

- **Placeholder image (#2932).** A card with no product image shows the placeholder illustration, which has no backdrop of its own, so a rule separates it from the details: `.fct-product-card-image-wrap.is-placeholder { border-bottom: 1px solid var(--fct-card-border-color, #d6dae1) }`. It sits **outside** the gate, so under `fluent-cart-no-colors` (where `--fct-card-border-color` is unresolved) it relies on its own `#d6dae1` fallback.

**Product images have no background (#2934).** The image-only variation swatch dropped its `var(--fct-card-bg-color, #ffffff)` background (`advanced-variations.scss`), and the order-review item image dropped `background: #f1f5f9` (`order-review.scss`). An image, or the placeholder, now shows on whatever surface it sits on.

## Product Reviews (`--fct-review-*`)

`reviews.scss` follows the shop's shape with one difference: its **rules sit outside the gate**. Review chrome is FluentCart's own and no theme styles it, so the tokens are declared twice and every use carries today's literal again:

```scss
:root                            { --fct-review-text-color: var(--fct-primary-text-color); }
body:not(.fluent-cart-no-colors) { --fct-review-text-color: var(--fct-primary-text-color, #1f2937); }
.fct-review-modal-heading        { color: var(--fct-review-text-color, #1f2937); }
```

Default resolves the gated literal; under `fluent-cart-no-colors` the `:root` alias is unresolved and the use-site literal applies, so reviews look as they did in both.

Several tokens read the same global and differ only in their fallback (`--fct-review-text-color` #1f2937, `-body-text-color` #374151, `-label-color` #2F3448 all read `primary_text`). Each is the literal a group of rules already had, and merging them would move Default.

| Group | Tokens (`--fct-review-…`) | Globals |
|---|---|---|
| Names, titles, headings, body, labels | `heading-color`, `text-color`, `strong-text-color`, `body-text-color`, `label-color` | `primary_text` (the heading token goes through `--fct-single-product-primary-text-color` first, as the rule did) |
| Dates, meta, counts, hints, chip text, badge, avatar icon | `secondary-text-color`, `muted-`, `meta-`, `subtle-`, `note-`, `faint-text-color`, `caption-color`, `chip-text`, `badge-text`, `avatar-icon` | `secondary_text` |
| Testimonial body | `accent-color` | `--fct-accent-color` (never declared) → `primary_active_text` |
| Review card, modal, drawer, form modal, standalone form, controls | `card-bg`, `control-bg`, `pill-bg`; borders `card-border-color`, `panel-border-color`, `control-border-color`, `pill-border-color`; separators `divider-color`, `separator-color`, `soft-divider-color` | `card_bg`; borders `border`; separators `divider` |
| CTA bar, login box, tooltip, avatar and variation badge, `+N` tile | `cta-bar-bg`, `surface-alt`, `avatar-bg`, `badge-bg`, `tile-bg` (hover `tile-hover-bg` → `secondary_btn_hover_bg`) | `secondary_bg` |
| Rating-bar track | `bar-track` | `border` (not `divider`: palettes often set the divider to the card colour, and the empty track vanished into the summary card) |
| Filter chips | `chip-bg`, `chip-text`, `chip-border`, `chip-hover-bg`, `chip-active-bg`, `chip-active-text`, `chip-active-border` | `card_bg` / `secondary_text` / `border`; hover `secondary_btn_hover_bg`; active `secondary_bg` + `primary_text` + `active_border` |
| Sort select, form fields | `select-text`, `select-focus-border`, `input-bg`, `input-text`, `input-border`, `input-focus-border`, `input-placeholder` | `input_bg`, `input_text`, `border`, `input_placeholder`; focus `active_border` |
| Next / Submit, current page, active step, active dot | `btn-bg`, `btn-text`, `btn-hover-bg`, `btn-hover-text` | button pair; hover `btn_hover_*` → button → `#374151` / `#ffffff` |
| Write a Review | `cta-bg`, `cta-text`, `cta-border`; `cta-hover-bg`, `cta-hover-text` | secondary button at rest, button hover pair when hovered or focused |
| Back, page numbers, helpful votes | `secondary-btn-bg`, `-text`, `-border`, `-hover-bg`, `-hover-border`; `vote-text`, `vote-hover-bg`, `vote-hover-border` | `secondary_btn_*`; hover border `active_border` |
| Slider arrows, dots, segments, progress | `control-*`, `dot-color`, `dot-hover-color`, `indicator-color`, `indicator-mid-color` | `card_bg`, `border`, `secondary_text`, `btn_bg`; control hover `control-hover-bg` → `secondary_btn_hover_bg` (fallback `#F5F6F7`) |

Only while colours print (`body.fluent-cart-custom:not(.fluent-cart-no-colors)`):

- The sort select and form fields take `input_bg`. Default sets no field background, so the theme's field stays.
- The field text is set to `input_text` with `!important`, and the step question to `primary_text`. Some theme dark modes force field text with `!important` (Astra's `.astra-dark-mode-enable input[type=text]`), which put white text on the palette's white field. Pairs are owned together.
- The summary card wears `var(--fct-card-bg-color, transparent)`, as product cards do (rule 8). Default stays transparent.

**Fixed, never palette:**

- Stars: `--fct-review-star-color` `#f59e0b`, `--fct-review-star-empty-color` `#d1d5db`, and the idle picker star `--fct-review-star-picker-color` `#98A2B3`. A block's star colour still wins through `var(--fct-star-color, var(--fct-review-star-color, #f59e0b))`. `ProductReviewRenderer::DEFAULT_STAR_COLOR` / `DEFAULT_EMPTY_STAR_COLOR` are the same values, and a section left on the default prints no override. There is no Appearance picker: the store-wide pair is changed with `fluent_cart/reviews/star_colors` ([06](06-hooks.md)). `ReviewModule::printStarColors()` (`wp_head`, priority 101) prints only the changed values, as `:root:root{…}` in `<style id="fluent-cart-review-star-colors">`, so they beat the stylesheets' `:root` defaults whichever loads last. Review emails use the resolved hexes directly.
- Focus ring: `--fct-review-focus-ring`, which is `var(--fct-accent-color, #3b82f6)`. It is not tied to the palette accent, which may be pale.
- Status and semantic colours: the error state, form success/error messages, required asterisk, verified badge, store-reply green, the rating tooltip's danger/warning/info/success variants and the completed step.
- Overlays: modal and drawer backdrops, shadows, the loading veil, and text or badges over a photograph (the backdrop card's scrim and white text, the video play button, the `+N` badge over a photo).

Product cards (`product-card.scss`) read the same two star tokens (declared there too, since the shop does not load `reviews.scss`). Their review count moved under the gate as `--fct-card-rating-count-color` (`secondary_text`, fallback `#ADB5C2`, which stays below AA in Default: G16).

**Card rating accessibility.** The rating's `aria-label` ("Rated X out of 5 based on N reviews") sat on a role-less `div`, and ARIA gives a generic element no name, so screen readers skipped it. Both `ProductCardRender::renderStarRating()` (the card) and `renderStarRatingBlock()` (the Product Rating block) now render `role="img"`; the stars inside are `aria-hidden`.

**Default.** Nothing moves except the star gold (`#F7A539` → `#f59e0b`, G15). Under `fluent-cart-no-colors` the `:root` aliases are unresolved and each use-site literal applies.

## Customer Portal (`--fct-customer-dashboard-*`)

The portal uses the reviews shape: tokens alias a global on `:root`, the gate in `customer-profile-global.scss` re-declares each with the literal its rules had, and every rule repeats that literal at the use site (`text-[var(--fct-customer-dashboard-title-color,#2F3448)]`). The portal is FluentCart's own chrome, so rules sit outside the gate. The existing token names are kept; they now read the palette.

| Group | Tokens (`--fct-customer-dashboard-…`) | Globals |
|---|---|---|
| Names, headings, table cells, labels, links ("View all", "Withdraw from contract here", read more) | `primary-text-color`, `title-color`, `link-color`, `info-link-color`, `blue-link-color`, `nav-active-text-color` | `primary_text` |
| Email, meta, dates, hints, nav items, pager text | `secondary-text-color`, `sub-title-color`, `text-color`, `meta-`, `faint-`, `label-`, `caption-`, `hint-`, `note-text-color`, `nav-text-color`, `paginator-text-color`, `link-hover-color` | `secondary_text` |
| App container, table, pager items, dialogs, poppers, tooltips, compact toggle, loading skeleton | `card-bg` | `card_bg` |
| Table header, tax box, active nav item, license key, empty-state icon box, info panel | `surface-alt`, `surface-muted`, `surface-neutral`, `surface-light`, `code-bg`, `chip-bg`, `info-panel-bg`, `nav-active-bg-color` | `secondary_bg` |
| Hovers (nav, dropdown, rows, plain buttons) | `hover-bg`, `hover-strong-bg`, `soft-hover-bg` | `secondary_btn_hover_bg` |
| Borders; row dividers | `border-color`, `rule-color`, `scrollbar-thumb`; `divider-color`, `row-divider-color` | `border`; `divider` |
| Primary buttons, nav active bar, checked checkbox, pager current page | `btn-bg-color`, `btn-border-color`, `btn-text-color`, `btn-hover-bg-color`, `btn-hover-text-color`, `nav-active-bar-color`, `check-bg`, `check-icon`, `paginator-items-active-*` | button pair; hover `btn_hover_*` → button |
| Plain `el-button`, icon buttons, Write a Review at rest, file upload | `secondary-btn-bg`, `secondary-btn-text`, `secondary-btn-border` | `secondary_btn_*` |
| Fields | `input-bg`, `input-text`, `el-input-text`, `input-border`, `input-placeholder`; focus `focus-border-color` | `input_bg`, `input_text`, `border`, `input_placeholder`; focus `active_border` |

**Element Plus** paints tables, fields, dialogs and the pager from its own globals. `customer-profile.scss` re-declares `--el-color-primary` (the palette's `btn_bg_color`, so tabs and other primary accents match the shop's active states), `--el-bg-color`, `--el-fill-color-*`, `--el-text-color-*` and `--el-border-color-*` on `body:not(.fluent-cart-no-colors)`, each falling back to Element Plus' own default, so teleported dialogs follow too and Default is untouched. The primary's hover and focus shades (`--el-color-primary-light-3/5/7/8/9`, `-dark-2`) are mixed with `color-mix()` toward the portal surface only while a palette prints, so Default keeps Element Plus' own values. `--el-fill-color-darker` (the skeleton shimmer's far stop) reads `--fct-border-color`, fallback `#e6e8eb`.

**Loading skeleton (no white flash).** `#fct-customer-loader` in `app/Views/frontend/customer_app.php` covers the portal until `DOMContentLoaded`. It was an inline `background: #ffffff`, so every reload under a dark palette opened on a white panel. Now:

- Its background is `var(--fct-customer-dashboard-card-bg, #ffffff)`, so Default and `fluent-cart-no-colors` keep the white.
- It sits **inside** `.fct-customer-dashboard-app-container` (made `position: relative`), so the portal's own 1px `--fct-customer-dashboard-border-color` frame and radius (`border-radius: inherit`) surround it.
- `customer-profile-global.scss` mirrors the mounted layout: a 272px menu column with its right divider on `--fct-customer-dashboard-border-color`, a 65px customer-info header with its rule on `--fct-customer-dashboard-row-divider-color`, 20px content padding. Below 806px the menu column and frame drop, as the portal's do.

Only while colours print (`body.fluent-cart-custom:not(.fluent-cart-no-colors)`):

- The app container wears `var(--fct-card-bg-color, transparent)` (rule 8). Default stays transparent.
- Field text is set with `!important` (Element Plus fields `input_text` / `#606266`, the portal's own fields `#2F3448`), because theme dark modes force field text (Astra: white on the white field).

**Palette only:** the pager's current page (`--fct-customer-dashboard-paginator-items-active-*`) was never declared and computed to `unset`. It is declared on `:root` only, as the button pair, so it wears the pair while a palette prints and is unchanged otherwise.

**Fixed, never palette:** logout (red, destructive), status badges and `el-tag`s, alerts, validation errors, subscription status words, tax badges, the review status pill and stars, copy tooltips, coloured `el-button`/icon-button variants, the modal backdrop, shadows, the `.fluent_theme_dark` (`dark:`) variants.

**Logged-out Login button.** It was a bare `.button`, so the theme painted it; Astra's dynamic CSS states `.button { color: transparent }` when its button colour is unset, and the label was invisible (`rgba(0,0,0,0)` on `#e6e6e6`). It is now `a.button.fct-customer-login-btn` (`CustomerProfileHandler`), painted by `.fct_auth_wrap a.fct-customer-login-btn` with the portal's button tokens (`btn-bg-color`, `btn-border-color`, `btn-text-color`) **outside** the gate (fallback `#253241` / `#ffffff`, both halves together), and the logged-out branch enqueues `customer-profile-global.scss`. Test: `tests/codeception/Integration/Hooks/CustomerProfileLoginButtonTest.php`. This is a deliberate Default change: the theme no longer styles this link.

**Secondary actions.** The portal's secondary button is the plain Element Plus button (`element-plus/button.scss`, `.el-button`): the secondary pair, background `secondary-btn-bg` (fallback `#ffffff`, Element Plus' own), text `secondary-btn-text`, border `secondary-btn-border`, hover `soft-hover-bg`. Per-row actions and dialog dismissals use it: Download (`DownloadsTable.vue`, also on the order page) and Cancel in the address and billing-address dialogs. They used Element Plus' `info` / `is-plain` and `info` / `soft` variants before, painted in fixed greys, which showed as light chips on a dark palette. That's a deliberate Default change: Download goes from a `#FAFAFA` chip to the white outline button. Link-buttons (`a.el-button`, e.g. Download, Pay Now) state every link state (`:is(:link, :visited, :hover, :focus, :active)`: no underline, the pair's text colour) because Astra's `.ast-single-post .entry-content a` (0,2,1) out-specifies `.el-button`. Primary link-buttons (licence renew, subscription reactivate) keep the primary text pair in those states. `--x-small` reads `--fct-btn-radius`.

Tokens are unresolved under `fluent-cart-no-colors`; anything reading `--fct-customer-dashboard-*` must carry its own fallback.

## Rules When Binding a New Surface

1. **Fall back to today's literal.** Default must not move. Verify it by deleting `#fluent-cart-storefront-colors` in the browser and re-measuring.
2. **Pair background and text fallbacks consistently.** A background and its text fall back **independently**, so their final literals must read on each other. Use the button pattern: dark background fallback, white text fallback. #2899 was blocked twice because a hovered arrow fell back to `#111827` icon over a background that could resolve dark.
3. **Use raw globals when the scoped alias carries the wrong fallback.** For example, the price-slider handle reads `--fct-btn-bg-color, #ffffff` directly, because `--fct-shop-btn-bg-color` falls back to navy and would turn a Default store's white handle navy (#2897).
4. **Tint glows from the accent, don't hard-code them.** Use `color-mix(in srgb, <accent> 20%, transparent)`. With the default accent, `#111827` gives exactly the old `rgba(17, 24, 39, .2)`.
5. **Beware transitions when measuring.** Several surfaces animate `border-color` or `all`. Wait out the transition before reading `getComputedStyle`.
6. **Don't restate the colour in PHP.** The stylesheet fallback is the single source of truth.
7. **Active and selected states wear the button pair, not `primary_bg_color`.** A fill with a glyph on it (the shop's paginator current page, view switcher, checkbox tick, sort-radio dot) reads `--fct-btn-bg-color` / `--fct-btn-text-color`, which are always printed together and readable on each other. `primary_bg_color` is often a pale tint and washed these out (#2915).
8. **A surface that holds palette text wears a palette surface while colours print.** Product cards are painted with `var(--fct-card-bg-color, transparent)` under `body.fluent-cart-custom:not(.fluent-cart-no-colors)`; Default keeps them transparent. See [07-edge-cases.md](07-edge-cases.md) 20 and G9.
