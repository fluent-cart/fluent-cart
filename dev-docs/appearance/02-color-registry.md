# Storefront Appearance — The Colour Registry

> **Last updated:** 2026-09-27
> See [README.md](README.md) for the full file map.

---

## What the Registry Is

`ColorPalette::globals()` is the single list three consumers read:

1. **The printer.** `FrontendTheme::buildCss()` writes one `:root` declaration per key, plus aliases.
2. **The settings screen.** `StoreSettings::getAppearanceColorGroups()` renders one picker per key, grouped and in registry order.
3. **The sanitiser.** Only registry keys are accepted on save. Unknown keys and non-hex values are dropped.

Each entry has:

| Field | Meaning |
|---|---|
| key | Settings key (snake_case), stored under `appearance_colors[key]` |
| `var` | The custom property printed on `:root` |
| `aliases` | Extra spellings printed with the same value (see `input_disabled_bg_color`) |
| `label` / `note` | Picker label and help text |
| `group` | `text` · `surface` · `button` · `input`. Controls the picker section. |
| `role` | The semantic role theme inheritance resolves it from. See [03-theme-inheritance.md](03-theme-inheritance.md). |

The list is filterable (`fluent_cart/theme/color_globals`) and cached per request. Call `ColorPalette::clearCache()` after adding a filter late. No key is reserved: an extension may register any key, and it flows to the page like the built-in ones (spec case 75).

---

## The Globals (`develop`)

| Key | CSS variable | Group | Role |
|---|---|---|---|
| `primary_text_color` | `--fct-primary-text-color` | text | `text` |
| `secondary_text_color` | `--fct-secondary-text-color` | text | `text_muted` |
| `primary_active_text_color` | `--fct-primary-active-text-color` | text | `accent` |
| `primary_bg_color` | `--fct-primary-bg-color` | surface | `accent` |
| `secondary_bg_color` | `--fct-secondary-bg-color` | surface | `surface_alt` |
| `border_color` | `--fct-border-color` | surface | `border` |
| `active_border_color` | `--fct-active-border-color` | surface | `accent` |
| `secondary_active_border_color` | `--fct-secondary-active-border-color` | surface | `accent` |
| `divider_color` | `--fct-divider-color` | surface | `divider` |
| `card_bg_color` | `--fct-card-bg-color` | surface | `surface` |
| `btn_bg_color` | `--fct-btn-bg-color` | button | `button_bg` |
| `btn_text_color` | `--fct-btn-text-color` | button | `button_text` |
| `secondary_btn_bg_color` | `--fct-secondary-btn-bg-color` | button | `secondary_button_bg` |
| `secondary_btn_text_color` | `--fct-secondary-btn-text-color` | button | `secondary_button_text` |
| `secondary_btn_border_color` | `--fct-secondary-btn-border-color` | button | `border` |
| `secondary_btn_hover_bg_color` | `--fct-secondary-btn-hover-bg-color` | button | `surface_mute` |
| `input_bg_color` | `--fct-input-bg-color` | input | `surface` |
| `input_text_color` | `--fct-input-text-color` | input | `text` |
| `input_placeholder_text_color` | `--fct-input-placeholder-text-color` | input | `text_placeholder` |
| `input_disabled_bg_color` | `--fct-input-disabled-bg-color` (alias `--fct-input-disabled-bg`) | input | `surface_mute` |

### Button hover pair (#2898)

| Key | CSS variable | Group | Role |
|---|---|---|---|
| `btn_hover_bg_color` | `--fct-btn-hover-bg-color` | button | `button_hover_bg` |
| `btn_hover_text_color` | `--fct-btn-hover-text-color` | button | `button_hover_text` |

They sit right after `btn_text_color`, because the pickers render in registry order.

What a primary button hovers in, per source:

| Source | Hover background | Hover text |
|---|---|---|
| `default` | Nothing printed. Each stylesheet falls back to the button's resting colour, so there's no hover change, as before. | Resting text |
| `customize`, hover set | The owner's hover colour | The owner's hover text, else a readable partner |
| `customize`, only a button background set | **Derived:** the button moved 12% away from itself, the same rule inherit uses (spec 121). Before the browser-QA contrast fixes it equalled the resting colour and showed no change (spec 77 is superseded for this case). | The owner's hover text if set, else the resting button text if it reads (4.5:1) on the hover, else a readable partner (`ThemePalette::hoverTextFor()`) |
| `customize`, no button colour set | Nothing printed (stylesheet fallback) | Resting text |
| `inherit_from_theme` | The theme's stated hover (site editor `:hover`, or a settings reader), else derived | Stated, as given at any contrast; else the resting button text if it reads (4.5:1) on the hover, else a readable partner (`ThemePalette::hoverTextFor()`) |

---

## Scoped Layers (stylesheets, not the registry)

The registry prints only the `--fct-*` globals above. Each surface reads them through its own token layer, declared in its stylesheet and never printed by PHP. Full rules in [04-stylesheet-contract.md](04-stylesheet-contract.md).

| Layer | Declared in | Reads | Gate |
|---|---|---|---|
| `--fct-shop-*` | `shop-app.scss` | text, border, divider, button pair, active states | rules inside `body:not(.fluent-cart-no-colors)` |
| `--fct-card-*` | `product-card.scss` | `card_bg`, `border`, text pair, button + hover pair, `--fct-card-rating-count-color` (`secondary_text`, fallback `#ADB5C2`) | rules inside the gate |
| `--fct-review-*` | `reviews.scss` (#2929) | every text, surface, border, button and field global; stars fixed | rules outside the gate, literal at each use |
| `--fct-customer-dashboard-*` | `customer-profile-global.scss` (#2930) | the same, plus Element Plus' `--el-*` globals in `customer-profile.scss` | rules outside the gate, literal at each use |

Also scoped: `checkout`, `modal-checkout`, `cart-drawer`, `direct`, `single-product` and `carousel`.

**Not palette globals:**
- `--fct-review-star-color` / `--fct-review-star-empty-color` (`#f59e0b` / `#d1d5db`). Stars are fixed; a store changes them with the `fluent_cart/reviews/star_colors` filter ([06](06-hooks.md)), and a block's own `--fct-star-color` wins for that block.
- `--fct-accent-color`. `reviews.scss` reads it first (`--fct-review-accent-color`, `--fct-review-focus-ring`), but nothing declares it, so those fall through to `--fct-primary-active-text-color` and `#3b82f6`.

---

## Roles

`ColorPalette::roles()`. Four are **anchors** read from the theme. The rest are **derived** from the anchors, so a theme that offers only two colours still produces a coherent store.

| Role | Kind | How it is obtained in theme mode |
|---|---|---|
| `surface` | anchor | Page background from the theme (see the anchor map) |
| `text` | anchor | Body text from the theme |
| `accent` | anchor | The theme's accent / primary |
| `button_bg` | anchor | The site editor's button background, else a settings reader's `button_bg` (with its `button_text`), else the palette's button slug, else the accent |
| `surface_alt` | derived | 4% text into surface |
| `surface_mute` | derived | 8% text into surface |
| `divider` | derived | 10% text into surface |
| `border` | derived | A border stated by a settings reader (e.g. Astra's Borders), else 18% text into surface |
| `text_placeholder` | derived | 45% text into surface |
| `text_muted` | derived | 68% text into surface, moved toward the text until it reads (4.5:1) |
| `button_text` | derived | The stated button text (site editor or settings reader), as given at any contrast; else `readableText(button_bg)` |
| `secondary_button_bg` | derived | Always the page surface (the outline button keeps the page behind it) |
| `secondary_button_text` | derived | Page text. Only when the site editor states a button background does it borrow the primary pair's better-reading half, if that reaches 4.5:1 on the surface. A settings-reader button never triggers the borrow. |
| `button_hover_bg` (#2898) | derived | The site editor's `:hover` background; else, when the worn button comes from a settings reader, that reader's `button_hover_bg` (with its `button_hover_text`); else `button_bg` moved 12% away from itself (`shiftFromItself()`; customize derives it the same way when only a button background is set) |
| `button_hover_text` (#2898) | derived | The stated hover text, as given at any contrast; else the resting text if it reads (4.5:1), else `readableText(hover)` |

---

## Semantics Worth Knowing

- **`primary_bg_color` is an accent, not a surface.** Its role is `accent`, and its note calls it "the brand colour behind active states and selected controls". Several surfaces used it as a brand fill (formerly Stripe's accent, the price-slider fill, and the shop's view switcher, checkmarks, sort radio and paginator — all now on the button pair). A store owner who sets it to a pale tint (e.g. `#f4f7ee`) makes those states nearly invisible. Recent PRs moved widget accents to `btn_bg_color`, which is always a strong colour. See [07-edge-cases.md](07-edge-cases.md).
- **`card_bg_color` doubles as the "solid chrome" surface.** Carousel arrows, toast background and dot pills use it.
- **`secondary_btn_bg_color` is the outline button's fill.** It is the page surface, not a second brand colour.
