# Storefront Appearance — Embedded Widgets

> **Last updated:** 2026-09-27
> See [README.md](README.md) for the full file map.

Third-party UI that FluentCart embeds (and one Pro surface that sits among it), and how each one follows the palette. Every map falls back to the widget's previous colour, so Default doesn't move.

---

## Stripe Payment Element

Stripe renders in its own iframe, where FluentCart's custom properties don't exist. It gets **hex values**, through Stripe's Appearance API.

- **Entry point:** `Stripe::getElementsAppearance()` applies `fluent_cart/stripe_appearance` to `['theme' => 'stripe']`.
- **FluentCart's contribution:** `FrontendTheme::filterStripeAppearance()` runs at **priority 5**, so a site filter at the default 10 overrides it. It fills keys and never deletes a listener's keys, and it only replaces the theme when it's still the plain `stripe` default.
- **Colour source:** `FrontendTheme::stripeAppearance()` reads `getMeasurableColors()`, which gives hexes only. A reference counts as its hex fallback.

| Stripe setting | Palette | Status |
|---|---|---|
| `theme` | `night` when the input background is dark, else `stripe` | `develop` |
| `variables.colorBackground` / `colorText` | `input_bg_color` / `input_text_color`, sent only as a pair | `develop` |
| `variables.colorPrimary` | `btn_bg_color`. Was `primary_bg_color`, which washed out the selected tab on stores where it's pale. | `develop` (#2896) |
| `rules['.Tab--selected']` (+ `:hover`, `:focus`) | background and border `btn_bg_color`, text `btn_text_color` | `develop` (#2896) |
| `rules['.TabIcon--selected']` (+ `:hover`), `['.TabLabel--selected']` | fill and text `btn_text_color` | `develop` (#2896) |
| `rules['.Tab:hover']` | border `btn_bg_color` | `develop` (#2896) |

`colorPrimary` and the tab rules need only `btn_bg_color`. They are sent even when the input pair is not. When `btn_text_color` can't be measured, the tab text is `ColorMath::readableText(btn_bg_color)`.

Rules merge per selector by direct index. Stripe selectors start with `.`, so `Arr::get()` would treat them as dot paths.

Not sent: border, placeholder, error colour, radius and font. Fonts have their own filter, `fluent_cart/stripe_elements_fonts`.

---

## Price Range Slider (noUiSlider), #2897 + #2931

Stylesheet: `shop-app.scss`. The colour rules (track, range, handle, tooltip, field text) sit inside the no-colors gate. The two #2931 rows below are layout rules **outside** it, so they apply in every mode, `fluent-cart-no-colors` included.

| Part | Palette | Fallback |
|---|---|---|
| Track | `divider_color` (via `--fct-shop-divider-color`) | `#EAECF0` |
| Filled range | `btn_bg_color` (via `--fct-shop-btn-bg-color`) | `#253241` |
| Handle fill / ring | `--fct-btn-bg-color` / `--fct-card-bg-color` (raw) | `#ffffff` / `#d9d9d9` |
| Tooltip bg / text / border | `card_bg` / `primary_text` / `border` (raw) | `#ffffff` / `#000000` / `#d9d9d9` |
| Handle shadow | none. The hard-coded `rgba(221,221,221,.8)` glow read as a halo on dark palettes; the handle is flat (`shadow-none`) in every mode (#2931). | — |
| Min / max price fields (`.fc_price_range_input`) | none. Display-only (`pointer-events-none`), so they force `bg-transparent` + `shadow-none` with `!important`; a theme's input rules no longer paint them as editable boxes (#2931). | — |

The handle and tooltip read the raw globals, because the `--fct-shop-*` aliases carry FluentCart fallbacks that would turn a Default store's white handle navy.

---

## Carousels (Swiper), #2899

Stylesheets: `product-carousel.scss` (literals) and `media-carousel.scss` (a `--fct-carousel-*` token layer). Both sit **outside** the gate, because they're FluentCart chrome.

| Part | Palette |
|---|---|
| Arrow at rest | background `card_bg`, icon `secondary_text`, border `border` (like the shop view switcher) |
| Arrow on hover | `btn_hover_bg` → `btn_bg` → **`#111827`**, icon `btn_hover_text` → `btn_text` → **`#ffffff`** |
| Dots | `border`; `secondary_text` on hover; `btn_bg` when active (glow `color-mix` 20%) |
| Dot pill | background `card_bg`, border `border` |
| Progress / segments | track `divider`, fill `btn_bg` → `btn_hover_bg` gradient |
| Fraction / counter | `primary_text` / `secondary_text` |
| Card in slide / active slide | `card_bg` + `border` / `active_border` |
| `--swiper-theme-color` | `btn_bg` (fallback Swiper's `#007aff`), set on `.fct-product-carousel` in both stylesheets, not `:root` (swiper-bundle's `:root` default would win on load order) |

The hover fallbacks pair like a button (dark background, white icon). A background printed without a text colour must still land on a readable icon. See the contract, rule 2.

---

## Toasts (Toastify), #2902

Stylesheet: `resources/public/lib/toastify/toastify.min-1.12.0.css`. This is FluentCart's own fork (it has the `has-toastify-icon` rules), so it's edited in place. It's outside the gate.

| Part | Palette | Fallback |
|---|---|---|
| Background | `card_bg_color` | `white` |
| Border | `border_color` | `#ebeef5` |
| Text | `primary_text_color` | `#606266` |
| Status icons | none: success, error, warning and info stay fixed | — |
| Close button | not bound. `cart-drawer.scss` forces red (`!important`), and `checkout.scss` uses system grey. | — |

The build minifies this file despite the `.min` in its name (#2893). A test checks that the `var()` references survive minification.

---

## Pro: Saved-Card Rows (fluent-cart-pro #421)

Not a third-party widget, but it sits directly above core's payment-method boxes, so it has to match them. Styles are inline, in `SavedCardSelector::styles()` (`fluent-cart-pro/app/Modules/SavedPaymentMethods/Checkout/SavedCardSelector.php`). They read **core's checkout tokens** (from `checkout.scss`), never a global directly, each falling back to the colour the row had. They also take core's box shape (1px border, 8px radius) instead of the old navy 2px border with a box-shadow.

| Part | Token | Fallback |
|---|---|---|
| Row background | `--fct-checkout-payment-method-bg-color` | `#ffffff` |
| Row border / selected row | `--fct-checkout-border-color` / `--fct-checkout-active-border-color` | `#D6DAE1` / `#253241` |
| Radio ring / checked ring / dot | `--fct-checkout-radio-border-color` / `-radio-active-border-color` / `-radio-active-bg-color` | `#D6DAE1` / `#253241` / `#253241` |
| Card text; toggle on hover | `--fct-checkout-primary-text-color` | `#2F3448` |
| "Saved cards" title; "Use another method" toggle | `--fct-checkout-secondary-text-color` | `#9D9FAC`; `#565865` |
| Card-brand chip, "Default" badge | fixed (`#253241`/white, `#D1EAE4`/`#116A53`) | — |

Test: `fluent-cart-pro/dev/wp-browser/tests/Integration/Modules/SavedPaymentMethods/SavedCardSelectorStylesTest.php`.
