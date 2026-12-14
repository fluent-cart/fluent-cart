# Storefront Appearance — Architecture Overview

> **Last updated:** 2026-10-01
> See [README.md](README.md) for the full file map.

---

## What the Appearance System Does

FluentCart → Settings → **Appearance** decides which colours the storefront wears: the shop grid, product page, cart drawer, checkout (page and modal), and the third-party widgets FluentCart embeds (Stripe's payment element, the price slider, the carousels, toasts). Product reviews (#2929) and the customer portal (#2930) follow it through their own token layers.

The same source also decides three border-radius tokens (`--fct-card-radius`, `--fct-btn-radius`, `--fct-input-radius`); see [11-spacing-tokens.md](11-spacing-tokens.md).

It never edits a stylesheet at runtime. Every FluentCart stylesheet already writes its colours as `var(--fct-<global>, <fallback>)`. The system only decides which of those `--fct-*` **globals** get printed on `:root`. Anything not printed falls back to the stylesheet's own literal, which is FluentCart's default look.

---

## The Three Sources

Stored in the store settings option as `appearance_source`.

| Source | Constant | What gets printed | Body class |
|---|---|---|---|
| `default` | `ColorPalette::SOURCE_DEFAULT` | Nothing. The stylesheets' fallbacks apply. | `fluent-cart-theme` |
| `inherit_from_theme` | `ColorPalette::SOURCE_THEME` | The palette rebuilt from the active theme (see [03-theme-inheritance.md](03-theme-inheritance.md)) | `fluent-cart-custom` + the theme's template slug (e.g. `astra`) |
| `inherit_from_theme`, nothing readable | same | Nothing | `fluent-cart-custom` + `fluent-cart-no-colors` |
| `customize` | `ColorPalette::SOURCE_CUSTOM` | Only the colours the owner set (`appearance_colors`), plus a measured text partner for a button background without one (#2899) and a derived hover for a button background without one | `fluent-cart-custom` |

An unknown stored source is treated as `default`. Colours stored under `customize` are kept when the owner switches away, so switching back restores them.

Radii follow the same source: `default` prints none, `customize` prints the ones set in the **Border radius** section (`appearance_radius`, role => one typed length: a bare number is pixels, `px`/`rem`/`em` keep their unit), and `inherit_from_theme` prints the ones the active theme states (`ThemePalette::radii()`). An unset or unstated role is not printed. The body class is decided by colours only.

---

## Request Flow

```
wp_head (priority 100, after wp_print_styles)
  └─ FrontendTheme::printColors()
       └─ buildCss()
            └─ getEffectiveColors()
                 ├─ customize → getCustomColors() (+ withButtonPartners: text partners #2899, derived hover)
                 ├─ theme     → getThemeColors() → ThemePalette::resolve() → role per global
                 └─ default   → []
                 └─ filter: fluent_cart/theme/storefront_colors
            │    └─ one declaration per registered var (and its aliases), re-sanitised
            └─ getEffectiveRadii()
                 ├─ customize → getCustomRadii() (appearance_radius, re-checked, → `Npx`)
                 ├─ theme     → ThemePalette::radii() (guarded by method_exists)
                 └─ default   → []
                 └─ filter: fluent_cart/theme/storefront_radii, then re-checked with RadiusPalette::sanitizeLength()
            └─ one declaration per radius role, after the colours, in the same block
       └─ <style id="fluent-cart-storefront-colors">:root{--fct-…:#…;--fct-btn-radius:8px;}</style>
          (printed when there are colours, radii or both)

body_class
  └─ FrontendTheme::bodyClasses() → fluent-cart-theme | fluent-cart-custom [+ theme slug] [+ fluent-cart-no-colors]

fluent_cart/stripe_appearance (priority 5)
  └─ FrontendTheme::filterStripeAppearance() → Stripe Elements theme/variables/rules
```

The modal checkout runs in an iframe that calls `wp_head()`, so the same hook covers it.

---

## Key Files

| File | Role |
|---|---|
| `app/Services/Theme/ColorPalette.php` | The registry: every global, its CSS variable, group, semantic role, aliases. Also the source constants and role list. |
| `app/Services/Theme/RadiusPalette.php` | The radius registry (`card` / `btn` / `input` → token, label, note), `sanitizeLength()` (the one grammar for a printed radius: `0` or a non-negative px/rem/em), and `sanitizeOwnerLength()` / `sanitizeOwnerMap()` for what an owner types (a bare number becomes `Npx`, then the same grammar). The admin field validates with the same rules in `radiusLength.js`. |
| `app/Services/Theme/FrontendTheme.php` | Picks the source, builds and prints the `:root` block (colours and radii), body classes, Stripe appearance. |
| `app/Services/Theme/ThemePalette.php` | Reads the active theme: palette, vendor values, site-editor button colours, anchors, derived roles. |
| `app/Services/Theme/ColorMath.php` | Colour parsing, mixing, WCAG luminance/contrast, `readableOn()`, `lighten()` / `darken()`. |
| `app/Services/Theme/AdminTheme.php` | Admin dark-mode class only. Not part of the storefront palette. |
| `api/StoreSettings.php` | Settings schema for the Appearance screen: `getAppearanceColorGroups()`, `getAppearanceRadiusSection()`, `getAppearancePreviewData()` (incl. `theme_radii`), and the hidden `appearance_source` / `appearance_colors` / `appearance_radius` fields. |
| `app/Http/Requests/FluentMetaRequest.php` | Save-time sanitising: `appearance_source` must be one of `ColorPalette::sources()` (else `default`); `appearance_colors` keeps only registry keys whose value passes `sanitize_hex_color()`; `appearance_radius` keeps only `RadiusPalette` roles with a valid typed length (bare number → px; px/rem/em kept; empty = unset, 0 kept as `0px`). On the Appearance tab, `rules()` adds `RadiusPalette::validationRules()`, so an invalid radius is refused with a 422 naming the field rather than saved without it; the admin's Save checks the same grammar first and focuses the field. `FrontendTheme::getCustomColors()` / `getCustomRadii()` re-check stored values the same way on read. |
| `resources/admin/Bits/Components/Form/Components/StoreSettings/AppearanceComponent.vue` | The source picker, colour pickers (rendered from the registry) and, under Customize, the Border radius inputs (`el-input-number`, px, emptied = unset). |
| `resources/admin/Bits/Components/Form/Components/StoreSettings/AppearancePreview.vue` | The mock storefront preview on the settings screen. Its data comes from `getAppearancePreviewData()`: fixed slots (`getAppearancePreviewSlots()`, no hover slot), inherited roles measured with `ThemePalette::measurable()` so a `var(--x, #hex)` previews as its hex (#2917), and the inherit / customize notes. Radii are declared as `--fct-pv-{card,btn,input}-radius` (customize: the inputs; inherit: `theme_radii`) and fall back to the mock's own rounding. |
| `app/Hooks/actions.php` | Boots `AdminTheme::applyTheme()` and `FrontendTheme::applyTheme()`. |

---

## Design Rules

These rules explain most of the code's shape.

1. **Colours live in the stylesheets, not in PHP.** The registry names properties and roles, never hex values. A stylesheet's fallback is the default colour. PHP never restates it. (Spec cases 52–56.)
2. **Write nothing rather than guess.** A theme role that can't be measured is left unwritten, and the stylesheet's fallback applies. A theme with nothing readable writes nothing at all and marks the body `fluent-cart-no-colors`.
3. **Pairs are owned together.** A button background is never written without a readable text partner. This holds in theme mode, and in customize mode since #2899. The same goes for the hover pair (#2898).
4. **Default must not move.** Any change that binds a new surface to the palette must fall back to the exact colour that surface showed before. QA checks this by removing the printed `<style>` block in the browser.
5. **Absence is expressed with a class.** A declaration with an unresolvable `var()` still wins the cascade and computes to `unset`. It never falls back to the theme's rule. So "let the theme style this" is the `fluent-cart-no-colors` class, not a variable. See [04-stylesheet-contract.md](04-stylesheet-contract.md).
