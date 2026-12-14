# Storefront Appearance — Hooks

> **Last updated:** 2026-10-01
> See [README.md](README.md) for the full file map.

---

## Filters

| Hook | Where | Payload → return | Use it to |
|---|---|---|---|
| `fluent_cart/theme/color_globals` | `ColorPalette::globals()` | registry array | Add a palette global (it gets a picker, theme role and printing), or change labels and notes. Call `ColorPalette::clearCache()` if you add the filter after the first read. |
| `fluent_cart/theme/palette` | `ThemePalette::normalizePalette()`, reached from `palette()` | list of `['slug','name','color']` | Supply or replace the theme palette (tests use it to fake themes). Runs only when `wp_get_global_settings()` exists and returns an array; otherwise the palette is `[]` and the filter never fires, so it cannot supply one. |
| `fluent_cart/theme/vendor_values` | `ThemePalette::vendorValues()` | `['--var-name' => '#hex']` | Make a vendor's bare `var()` palette measurable |
| `fluent_cart/theme/anchor_map` | `ThemePalette::anchorMap()` | `role => 'slug'`: the one palette slug matched for each anchor role (`surface`, `text`, `accent`, `button_bg`), `''` when none matched. The candidate lists are not passed. | Teach inheritance a theme's slug names by setting the slug a role reads |
| `fluent_cart/theme/settings_roles` | `ThemePalette::settingsRoles()` | `role => value`, second arg `['theme' => 'blocksy' \| 'kadence' \| 'divi' \| 'bricks' \| 'generatepress' \| 'astra' \| '']` | Supply or override the roles a theme's own settings state. Return `[]` to turn a reader off. Runs even when no built-in reader applies. Output is re-sanitised. |
| `fluent_cart/theme/roles` | `ThemePalette::resolve()` | `role => value` | Override any resolved role in theme mode |
| `fluent_cart/theme/storefront_colors` | `FrontendTheme::getEffectiveColors()` | `key => value`, second arg `['source' => …]` | Last word on what's printed, for any source. Non-array returns are discarded. |
| `fluent_cart/theme/radius_roles` | `ThemePalette::radii()` | `role => length` (`card` \| `btn` \| `input`), second arg `['theme' => <template slug>]` | Supply or override the radii the active theme states (inherit mode). Every value is re-normalised through `RadiusPalette::sanitizeLength()`; unknown roles are dropped. See [10-theme-settings-readers.md](10-theme-settings-readers.md). |
| `fluent_cart/theme/storefront_radii` | `FrontendTheme::getEffectiveRadii()` | `role => length` (`card` \| `btn` \| `input` → `0`, `8px`, `0.5rem`), second arg `['source' => …]` | Last word on the radius tokens printed, for any source (including `default`, which starts from `[]`). Output is re-checked: registry roles only, one plain length each (`0` or a non-negative px/rem/em); anything else is dropped. Non-array returns are discarded. |
| `fluent_cart/reviews/star_colors` | `ProductReviewRenderer::starColors()` | `['filled' => hex, 'empty' => hex]` | Set the store-wide review star colours (there is no Appearance picker for stars). Changed values are printed on the storefront as `--fct-review-star-color` / `--fct-review-star-empty-color` (`:root:root`, id `fluent-cart-review-star-colors`), and review emails use them directly. Non-hex values keep their default. A block's own star colour still overrides the filled colour for that block. |
| `fluent_cart/stripe_appearance` | `Stripe::getElementsAppearance()` | Stripe appearance array | Restyle the payment element. FluentCart's listener is at priority 5. |
| `fluent_cart/stripe_elements_fonts` | `Stripe::getElementsFonts()` | list of font arrays | Load fonts into the Stripe iframe |

## Removing FluentCart's Stripe colours

```php
remove_filter(
    'fluent_cart/stripe_appearance',
    [\FluentCart\App\Services\Theme\FrontendTheme::class, 'filterStripeAppearance'],
    5
);
```

## Front-end markers (for theme CSS)

| Marker | Meaning |
|---|---|
| `body.fluent-cart-theme` | FluentCart's own colours (Default) |
| `body.fluent-cart-custom` | Colours changed (theme or customize) |
| `body.<template>` e.g. `body.astra` | Inherit mode: the parent theme's template slug, so child themes match |
| `body.fluent-cart-no-colors` | Inherit mode with nothing readable. FluentCart's colour declarations are absent. |
| `<style id="fluent-cart-storefront-colors">` | The printed `:root` block: colour globals, then the radius tokens (`--fct-card-radius`, `--fct-btn-radius`, `--fct-input-radius`). Absent when nothing is written. `fluent-cart-no-colors` is about colours only; radii never set or clear it. |
| `<style id="fluent-cart-review-star-colors">` | Star colours changed through `fluent_cart/reviews/star_colors`, as `:root:root{…}` (`ReviewModule::printStarColors()`, `wp_head` priority 101; absent while the defaults stand) |
