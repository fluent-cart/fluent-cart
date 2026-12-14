# Storefront Appearance — Developer Reference Index

> **Last updated:** 2026-10-01
> **Implementation status:** Everything described here is on `develop`. Three colour sources, widget binding and the button hover pair (#2865–#2902); theme **settings** readers for six themes — Astra (#2909), Blocksy (#2912), Kadence (#2913), Divi (#2914), Bricks (#2919), GeneratePress (#2922); browser-QA contrast fixes (#2915); settings preview of inherited colours (#2917); reviews (#2929) and the customer portal (#2930) on their own token layers; flat price-slider handles (#2931); Pro saved-card rows (Pro #421). Radius, padding and spacing tokens are a stylesheet contract ([11-spacing-tokens.md](11-spacing-tokens.md)); on `feat/appearance-border-radius` the card, button and form-input radius tokens are printed from Settings → Appearance (Customize: a Border radius section; Inherit: the theme's radii; Default: none). The other tokens are still not printed. See [10-theme-settings-readers.md](10-theme-settings-readers.md).

---

## File Map

| File | What it covers |
|---|---|
| [01-architecture.md](01-architecture.md) | The three sources, request flow, key files, design rules |
| [02-color-registry.md](02-color-registry.md) | Every palette global: CSS variable, group, role; the scoped layers (`--fct-shop-*`, `--fct-card-*`, `--fct-review-*`, `--fct-customer-dashboard-*`); the role list; semantics to watch |
| [03-theme-inheritance.md](03-theme-inheritance.md) | How colours are read from the active theme: palette, anchor map, vendor values, site-editor buttons; Astra in detail |
| [04-stylesheet-contract.md](04-stylesheet-contract.md) | `var(--fct-x, fallback)`, scoped aliases, the no-colors gate, which stylesheets are bound, **product reviews** (`--fct-review-*`, stars, card rating) and **customer portal** (`--fct-customer-dashboard-*`, loading skeleton, Login button) in detail, rules for binding a new surface |
| [05-embedded-widgets.md](05-embedded-widgets.md) | Stripe payment element, price slider, carousels, toasts, Pro saved-card rows: each colour map |
| [06-hooks.md](06-hooks.md) | Every appearance filter, and the body classes / markers themes can target |
| [07-edge-cases.md](07-edge-cases.md) | Handled edge cases and known gaps |
| [10-theme-settings-readers.md](10-theme-settings-readers.md) | The six theme settings readers (Astra / Kadence / Blocksy / Divi / Bricks / GeneratePress): reader order, keys read, the `settings_roles` filter, what themes without a reader get |
| [11-spacing-tokens.md](11-spacing-tokens.md) | Radius, padding and spacing tokens (`--fct-btn-radius`, `--fct-container-padding-y`, `--fct-grid-gap`, …): which surfaces read each, fallbacks from the shared Tailwind scales via `theme()`, what isn't covered yet |

---

## Quick Reference

### Key Classes

| Class | Path | Role |
|---|---|---|
| `ColorPalette` | `app/Services/Theme/ColorPalette.php` | Registry of globals, sources, roles |
| `FrontendTheme` | `app/Services/Theme/FrontendTheme.php` | Source selection, printing, body classes, Stripe appearance |
| `ThemePalette` | `app/Services/Theme/ThemePalette.php` | Reads the theme; resolves roles |
| `ColorMath` | `app/Services/Theme/ColorMath.php` | Parsing, mixing, WCAG contrast, `readableOn()` |
| `RadiusPalette` | `app/Services/Theme/RadiusPalette.php` | Radius roles (card / btn / input → token), the radius length grammar |

### Key Methods

| Method | What it does |
|---|---|
| `FrontendTheme::getEffectiveColors()` | What will be printed, keyed by setting (after `fluent_cart/theme/storefront_colors`) |
| `FrontendTheme::getMeasurableColors()` | The same, as plain hexes (references measured by their fallback) |
| `FrontendTheme::getEffectiveRadii()` | Radius tokens that will be printed, role => length (after `fluent_cart/theme/storefront_radii`, re-checked) |
| `FrontendTheme::buildCss()` | The `:root{…}` string (colours, then radii), or `''` |
| `ThemePalette::resolve()` | Every role the theme can supply (anchors + derived) |
| `ThemePalette::buttonGlobals()` | Site-editor button colours (+ `:hover`, #2898) |
| `ColorMath::readableOn($bg)` | `#ffffff` or `#1f2937`, whichever reads better on `$bg` |

### Common Pitfalls

- **Never hard-code a colour in PHP.** The stylesheet fallback is the default; PHP only chooses which globals to print.
- **Default must not move.** Every new binding falls back to that surface's previous colour. Verify it by removing `#fluent-cart-storefront-colors` in the browser.
- **Pair fallbacks like a button.** A background and its text fall back independently: dark background fallback, white text fallback.
- **`primary_bg_color` is an accent role**, but owners often set it pale. Use `btn_bg_color` for anything that must stand out.
- **Don't read Stripe selectors with `Arr::get()`.** `.Tab--selected` is not a dot path.
- **Declare a scoped alias in every block that declares its siblings.** Custom properties resolve where they're declared.
- **Spacing fallbacks come from the scale, not a copied literal.** `var(--fct-btn-radius, theme('borderRadius.DEFAULT'))`; fractional keys need brackets (`theme('spacing[2.5]')`). See [11-spacing-tokens.md](11-spacing-tokens.md).
- **Palette slot positions are a guess.** Prefer the theme's semantic settings. See [10-theme-settings-readers.md](10-theme-settings-readers.md).

### Spec

`tests/codeception/Cases/storefront-colours.md` (colours) and `tests/codeception/Cases/storefront-spacing.md` (spacing tokens). Every appearance test cites its case number.
