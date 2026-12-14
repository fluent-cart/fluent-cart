# Storefront Appearance — Reading Theme Settings

> **Last updated:** 2026-10-01
> **Status:** Shipped on `develop` for six themes: Astra (`AstraSettingsReader`, #2909), Blocksy (`BlocksySettingsReader`, #2912), Kadence (`KadenceSettingsReader`, #2913), Divi (`DiviSettingsReader`, #2914), Bricks (`BricksSettingsReader`, #2919) and GeneratePress (`GeneratePressSettingsReader`, #2922).
> See [README.md](README.md) for the full file map.

---

## Coverage at a Glance

| | |
|---|---|
| **Readers** | Six, in `app/Services/Theme/Readers/`, each implementing `ThemeSettingsReader` (`applies()`, `roles()`). |
| **Reader order** | `ThemePalette::$settingsReaders`: `blocksy` → `kadence` → `divi` → `bricks` → `generatepress` → `astra`. `settingsRoles()` runs the first whose `applies()` is true and stops. Only one theme runs, so the order only matters when several vendors' functions are loaded (test stubs); Astra's check is a bare `function_exists('astra_get_option')`, so it goes last. |
| **Filter** | `fluent_cart/theme/settings_roles` (`$roles`, `['theme' => <reader key> \| '']`). Runs even when no reader applied, so a theme FluentCart doesn't read can be supplied; return `[]` to turn a reader off (its radii too; see [Border Radius](#border-radius)). The result is re-sanitised through `settingValue()`: only the eight role keys, only a hex or `var(--x[, #hex])`. |
| **Themes without a reader** | No FluentCart-defined palette. They fall back to what core WordPress publishes: the theme.json palette (theme + custom origins) matched through the anchor map, the site editor's page colours (`wp_get_global_styles`) and button (`buttonGlobals()`). Block themes such as Twenty Twenty-Five work this way. A theme that publishes none of these writes nothing and the body gets `fluent-cart-no-colors` (`ThemePalette::hasUsableSource()`). |
| **Radii** | Five readers also implement `ThemeRadiusReader` (all but GeneratePress). See [Border Radius](#border-radius). |
| **Palette values** | `vendorValues()` makes bare palette references measurable for Astra, Blocksy, Kadence, Bricks and GeneratePress (see [03](03-theme-inheritance.md#vendor-values-making-references-measurable)). Divi needs none: its reader emits `var(--gcid-…, #hex)` itself. |

---

## Why Settings, Not Slots

Palette slots say which colours a theme offers; they don't say which one the owner put where. The anchor map in [03-theme-inheritance.md](03-theme-inheritance.md) guesses by position (for Astra, swatch 0 is the accent and button, swatch 3 the text, swatch 4 the surface; for Kadence, `palette1` is the accent), which only matches while the owner keeps the theme's defaults.

Themes give owners **semantic settings** that point at any swatch or a custom colour: Accent, Body Text, Links, Content Background, and Button text/background with hover. A reader reads those settings and resolves them through the theme's palette. Slot positions are only the fallback for roles a reader doesn't state, or for themes without a reader.

---

## Resolution Order (per role)

`ThemePalette::anchors()` and `resolve()`:

| Role | Order |
|---|---|
| `surface`, `text` | global-styles page pair (`wp_get_global_styles(['color'])`, both halves) → reader `surface` (+ its `text`) → anchor map |
| `accent` | reader `accent` → anchor map (no site-editor source) |
| `border` | reader `border` → derived (18% text into surface) |
| `button_bg`, `button_text` | site editor button (`buttonGlobals()`) → reader button pair → anchor map → accent |
| `button_hover_bg`, `button_hover_text` | site editor `:hover` pair → reader hover pair (only when the reader's button is worn) → button shifted ±12% |

A role no source states is left unwritten, and the stylesheet fallback applies. A reader `text` without a reader `surface` is ignored and the anchor-map pair is used: surface and text resolve as a pair from one source.

The owner's most explicit statement wins, and a guess is only used when nothing more explicit exists.

---

## Shape of a Reader

One small class per vendor, behind a common contract. Each reader returns only what the theme actually states:

```php
interface ThemeSettingsReader
{
    /** True when this reader applies (e.g. function_exists('astra_get_option')). */
    public static function applies(): bool;

    /**
     * Role => value, for roles the theme states. Values are a hex, or a live
     * reference with its hex fallback: 'var(--ast-global-color-0, #046bd2)'.
     * Omit a role rather than guess.
     */
    public static function roles(): array;
}
```

Roles a reader may state: `surface`, `text`, `accent`, `border`, `button_bg`, `button_text`, `button_hover_bg`, `button_hover_text`. Anything it omits is derived exactly as it would be without a reader.

### Rules every reader follows

1. **Detect by capability, not by theme name.** Use `function_exists` / `class_exists` on the vendor API. Child themes and renamed folders then just work.
2. **Keep references live.** When the setting points at a palette variable, return `var(--x, #hex)`. The browser follows the theme's live variable, so a palette edit with no FluentCart change still updates, and PHP measures the fallback.
3. **Empty means "follow the theme's own fallback".** Implement the vendor's documented chain (e.g. Astra's empty `button-bg-color` means `theme-color`). Don't jump to a FluentCart default.
4. **Pairs stay pairs.** A button background without a stated text gets the vendor's own foreground rule if it has one, else `ColorMath::readableText()`. The same goes for hover.
5. **Everything passes `sanitizeDeclarationValue()`.** Only a hex or `var(--x[, #hex])` reaches the page.
6. **Filterable and testable.** Each reader's output runs through a filter (e.g. `fluent_cart/theme/settings_roles`). Tests stub the vendor function and don't rely on the installed theme.

---

## Astra (implemented; verified on 4.13.11)

> Implemented as `app/Services/Theme/Readers/AstraSettingsReader.php`, behind the `ThemeSettingsReader` interface. Wired in through `ThemePalette::settingsRoles()` and filtered by `fluent_cart/theme/settings_roles`. Notes on the table below: `rgb()`/`rgba()` values are rejected, because the page sanitiser only accepts hex or `var()`. Button text is measured against the button itself, not against Astra's accent. The outline presets fall back to the palette slot guess.

| Role | Setting, in order | Notes |
|---|---|---|
| `accent` | `theme-color` | Default `var(--ast-global-color-0)` |
| `text` | `text-color` | Default `var(--ast-global-color-3)` |
| `surface` | `content-bg-obj-responsive[desktop][background-color]` → `site-layout-outside-bg-obj-responsive[desktop][background-color]` | Responsive. Use desktop. |
| `border` | `border-color` | Default `var(--ast-global-color-7)` (swatch 6 before the 4.8.9 reorganise) |
| `button_bg` | `button-bg-color` → `theme-color` | Astra's own chain |
| `button_text` | `button-color` → foreground of `button_bg` | Astra: `astra_get_foreground_color()` |
| `button_hover_bg` | `button-bg-h-color` → `link-h-color` | Astra's own chain |
| `button_hover_text` | `button-h-color` → foreground of `button_hover_bg` | |

- **Read with:** `astra_get_option($key)`, which merges saved values over Astra's defaults.
- **Resolve `var(--ast-global-color-N)`** through `ThemePalette::settingValue()`, which adds the hex from `vendorValues()` (`astra_get_option('global-color-palette')['palette'][N]`).
- **Button presets:** the outline presets (`button_04/05/06`) turn the primary button into an outline. The reader checks `button-preset-style` and states no button pair for them, so the button falls back to the palette-slot guess.

## Kadence (implemented; verified on 1.5.0)

> Implemented as `app/Services/Theme/Readers/KadenceSettingsReader.php`, registered as `'kadence'` in `ThemePalette::$settingsReaders` (so the filter context is `['theme' => 'kadence']`). Verified read-only by loading Kadence for one WP-CLI process (`pre_option_template` / `pre_option_stylesheet` seeded before WordPress loads) without switching the site's theme. Details and deviations:
>
> - **Detection:** `Kadence\kadence()` exists and returns an object whose `sub_option` and `palette_option` are callable (Kadence routes template tags through `__call`, so `method_exists()` would be false).
> - **Reader order:** see [Coverage at a Glance](#coverage-at-a-glance). Blocksy and Kadence both need a live instance from their API, which an idle stub doesn't return; Astra's check is a bare `function_exists()` that stays true once its stub is loaded, so Astra goes last.
> - **Palette:** `vendorValues()` now takes Kadence's values from `KadenceSettingsReader::paletteValues()` (the same `palette_option('paletteN')` calls as before, moved into the reader). `palette_option()` reads the **active** palette of three, so the second and third palettes are honoured. `settingValue()` stays the one resolution path.
> - **Slugs:** a stored `paletteN` is written the way Kadence writes it (`render_color()`), `var(--global-paletteN)`, and gains its hex fallback through `settingValue()`.
> - **Unset:** `sub_option()` returning null (a cleared or missing sub-key) takes Kadence's default from the table below for accent, text and the button roles. Surface has no default: when both `content_background` and `site_background` are null, no surface is stated.
> - **Unwritable:** a gradient, `rgba()`, or `palette10`'s `oklch(from …)` complement isn't stated (any value that doesn't measure is dropped, including a palette reference whose swatch isn't a hex), and the role falls back to the palette-slot guess. A button background like that drops the whole button pair (resting and hover). A button **text** like that gets `readableText()` of its background.
> - **Surface:** `content_background` desktop colour → `site_background` desktop colour, per the table. A **gradient** content background states no surface and does *not* fall through to the site background (the site background isn't under the content). Note that when the content colour is cleared, Kadence's static CSS actually paints `.content-bg` `#fff`; the site-background fallback follows this design's table rather than that static rule.
> - **Border:** not stated; FluentCart keeps deriving it.
> - **Visible change on a stock install:** only the button's text and hover. Without the reader, the text is measured (`#ffffff`) and the hover is a lightened button (`#447eb9`); with it, both come from Kadence's Buttons settings: text `var(--global-palette9, #ffffff)`, hover `var(--global-palette2, #215387)`. Surface, text, accent and button background are the same slots the vocabulary already guessed, now also measurable.


| Role | Setting, in order | Default |
|---|---|---|
| `accent` | `link_color['highlight']` | `palette1` |
| `text` | `base_font['color']` | `palette4` |
| `surface` | `content_background['desktop']['color']` → `site_background['desktop']['color']` | `palette9` / `palette8` |
| `border` | none. Kadence uses static `--global-gray-400`, so keep deriving. | — |
| `button_bg` | `buttons_background['color']` | `palette1` |
| `button_text` | `buttons_color['color']` | `palette9` |
| `button_hover_bg` | `buttons_background['hover']` | `palette2` |
| `button_hover_text` | `buttons_color['hover']` | `palette9` |

- **Read with:** `\Kadence\kadence()->sub_option($key, $sub)`. It returns the theme_mod or Kadence's default, and `null` when a sub-key is empty.
- **Resolve `paletteN`:** use `\Kadence\kadence()->palette_option('paletteN')`, which reads the active palette of three and honours filters, and emit `var(--global-paletteN, #hex)`.
- **Palette storage:** the option `kadence_global_palette`, a **JSON string** with 15 swatches and `active`. It is not a theme_mod.
- **Gotchas:**
  - Backgrounds can be **gradients**, and `palette10` can come back as an **`oklch(from …)`** string. Accept a hex only; anything else falls back to the slot guess.
  - Kadence's `theme.json` / editor palette is `var(--global-paletteN)` with no hex, so the palette alone isn't measurable. That's why `vendorValues()` already calls `palette_option()`.
  - Secondary and outline buttons exist (`buttons_secondary_*`, `buttons_outline_*`). FluentCart's outline button keeps the page surface, so they aren't needed yet.


## Blocksy (implemented; verified on 2.1.57)

> Implemented as `app/Services/Theme/Readers/BlocksySettingsReader.php`, registered as `'blocksy'` in `ThemePalette::$settingsReaders` (so the filter context is `['theme' => 'blocksy']`). Verified read-only against a real Blocksy child theme's mods, loaded for one WP-CLI process without switching the theme. Details and deviations:
>
> - **Detection:** `blocksy_get_theme_mod()` exists and `blocksy_manager()` returns an instance. Blocksy is asked before Astra; only one theme runs, so the order only matters when both vendors' functions are loaded (test stubs).
> - **Palette:** read from `blocksy_manager()->colors->get_color_palette()` into `vendorValues()`, keyed by each slot's `variable` (a custom one included, and slots past eight). `settingValue()` stays the one resolution path.
> - **Unset:** a missing mod or sub-key, an empty value, or a `CT_CSS_SKIP_RULE…` sentinel takes Blocksy's default from the table below (the same fill `blocksy_get_colors()` applies).
> - **Unwritable:** `rgba()` and anything else that isn't a hex or `var()` isn't stated, and that role falls back to the palette-slot guess. A button background like that drops the whole button pair (resting and hover). A button **text** like that gets `readableText()` of its background.
> - **Surface:** `site_background` desktop value when responsive. A `gradient` background type states no surface, because Blocksy prints `background-color: initial`.
> - **Accent and button are independent:** `linkColor` drives the accent, `buttonColor` / `buttonTextColor` drive the button. Blocksy states its button text (`#ffffff`), so it's worn as given rather than measured.
> - **Visible change on a stock install:** the surface moves from the `palette-color-8` slot guess (`#ffffff`) to Site Background (`palette-color-7`), the border is Blocksy's Borders colour instead of a mix, and the hover is Blocksy's `palette-color-2` instead of a darkened button.


| Role | Theme mod, in order | Default |
|---|---|---|
| `accent` | `linkColor.default.color` | `var(--theme-palette-color-1)` |
| `text` | `fontColor.default.color` | `var(--theme-palette-color-3)` |
| `surface` | `site_background.backgroundColor.default.color` (responsive or flat) | `var(--theme-palette-color-7)` |
| `border` | `border_color.default.color` | `var(--theme-palette-color-5)` |
| `button_bg` | `buttonColor.default.color` | `var(--theme-palette-color-1)` |
| `button_text` | `buttonTextColor.default.color` | `#ffffff` |
| `button_hover_bg` | `buttonColor.hover.color` | `var(--theme-palette-color-2)` |
| `button_hover_text` | `buttonTextColor.hover.color` | `#ffffff` |

- **Read with:** `blocksy_get_theme_mod($key)`, or `get_theme_mod()`, since these are ordinary theme mods on the **active stylesheet**. A child theme has its own mods.
- **Unset mod:** use Blocksy's default from the table above. `blocksy_get_colors()` fills per sub-key.
- **Resolve `var(--theme-palette-color-N)`:** read `blocksy_manager()->colors->get_color_palette()` (or the `colorPalette` theme mod), then emit `var(--theme-palette-color-N, #hex)`.
- **Gotchas:**
  - **Dark mode** (Companion Pro) redefines the palette variables under `:root[data-color-mode*="dark"]`. A server-side hex only matches light mode, so always emit the live `var()` with a hex fallback, never a bare hex.
  - Values can be `rgba()`.
  - `CT_CSS_SKIP_RULE…` sentinels mean "inherit" (e.g. per-heading colours). Treat them as unset.
  - There's no single content or card background: `content_background` is per post type. Use the site background.
  - There's no secondary or outline button setting.
- **Without the reader:** Blocksy's editor palette already ships `var(--theme-palette-color-N, #hex)`, so slot-guessing is measurable. The reader still matters, because the owner's link, text and button choices aren't tied to fixed slots.


## Divi 5 (implemented; verified on 5.0.1)

> Implemented as `app/Services/Theme/Readers/DiviSettingsReader.php`, registered as `'divi'` in `ThemePalette::$settingsReaders` (so the filter context is `['theme' => 'divi']`). Divi publishes no theme.json palette, so before this reader inheriting read **nothing** and the body got `fluent-cart-no-colors`. Now its settings count as a usable source (`hasUsableSource()` counts reader roles). Verified in the browser with Divi 5.0.1 active on `/shop/`. Details and deviations:
>
> - **Detection:** `et_get_option()` and `et_divi_add_customizer_css()` exist, **and** the `$shortname` global is `'divi'`. `et_get_option()` is shared by every Elegant Themes product and reads the `et_{$shortname}` row, so the global is what guarantees the `et_divi` row. (Extra sets `'extra'`.) The theme's name isn't checked, so a child theme works.
> - **Reader order:** Divi sits after Kadence (full order in [Coverage at a Glance](#coverage-at-a-glance)). An idle Divi stub leaves `$shortname` unset and doesn't claim. Astra's bare `function_exists()` still goes last.
> - **Read with:** `et_get_option($name, $default)`. It returns a saved key as saved (including `''`), and a missing key as the default. The result passes through `et_get_option_et_divi_{$name}`. A saved `''` prints an invalid declaration in Divi's customizer CSS, so Divi's static stylesheet paints the default. The reader treats empty as that default too.
> - **Live vs hex:** accent and text are emitted as `var(--gcid-primary-color, #hex)` / `var(--gcid-body-color, #hex)`. Divi 5 prints those properties from these same options (`GlobalData::get_customizer_colors()`, always included in the dynamic-assets global colours), and the hex fallback covers any page that doesn't print them. The button and background settings have no Divi property, so they're plain hex.
> - **Outline button:** Divi's default button is an outline: `all_buttons_bg_color` defaults to `rgba(0,0,0,0)`, and the static `.et_pb_button` has a transparent background, a 2px border and accent-coloured text. Only a **solid hex** background counts as a filled button. Transparent, empty, `rgb()`/`rgba()` or Divi 5's `hsl(from var(--gcid…))` state no button and no hover. FluentCart then falls back as before, filling its own button with the accent. That's the same treatment as Astra's outline presets.
> - **Button text:** a stated hex is worn as given. When it's empty, Divi paints the accent on its button, so the reader keeps the accent while it reads on the background (4.5:1). Otherwise it uses `readableText()`.
> - **Hover:** `all_buttons_bg_color_hover` is stated only when it's a solid hex. Divi's default `rgba(255,255,255,0.2)` is a tint, so FluentCart derives the hover from the button as before. An empty hover text isn't stated: Divi prints no hover colour, so the resting text carries over, which `resolve()` already does. A hover without a filled resting button isn't stated.
> - **Surface:** outside the Divi Builder, Divi paints `#main-content` with the core `background_color` theme mod (`et_divi_add_main_content_background_css()`). The mod is saved without its `#`. A `background_image` makes `#main-content` transparent, so it states no surface. With neither set, the stylesheet paints `#main-content{background-color:#fff}`, so the surface is `#ffffff`. A stated text is worn with or without a stated surface.
> - **Unwritable:** `rgb()`, `rgba()`, relative `hsl()` and `$variable(…)$` references (which Divi 5 can save into these options through `et_update_customizer_colors()`) aren't stated.
> - **Visible change on a stock install:** previously nothing was written and the body was `fluent-cart-no-colors`. Now text is `var(--gcid-body-color, #666666)`, accent and button are `var(--gcid-primary-color, #2ea3f2)` with measured text `#1f2937`, the hover is a lightened `#47aef4`, and the surface is `#ffffff` with derived tones.

| Role | Setting (`et_divi` option unless noted) | Default |
|---|---|---|
| `accent` | `accent_color` → `var(--gcid-primary-color, #hex)` | `#2ea3f2` |
| `text` | `font_color` → `var(--gcid-body-color, #hex)` | `#666666` |
| `surface` | core `background_color` theme mod; image → none | `#ffffff` (`#main-content`) |
| `border` | none. `all_buttons_border_color` is the button's own border, not a hairline. | — |
| `button_bg` | `all_buttons_bg_color`, solid hex only | `rgba(0,0,0,0)` = outline, not stated |
| `button_text` | `all_buttons_text_color` → accent if it reads → `readableText()` | `''` |
| `button_hover_bg` | `all_buttons_bg_color_hover`, solid hex only | `rgba(255,255,255,0.2)` = tint, not stated |
| `button_hover_text` | `all_buttons_text_color_hover` | `''` = resting text carries over |

- **Limitations:**
  - Divi 5 per-module button **presets** (`builder_global_presets_d5`) and per-section backgrounds on Divi Builder pages aren't read.
  - On builder pages `#main-content` is transparent and each section paints its own background (white by default), so a Background Color there is the body's colour, not the section's.
  - `link_color` (defaults to the accent) isn't read. The accent is Theme Accent Color.
  - `ThemePalette::sourceLabel()` still says the theme publishes no palette. Since #2923 the Appearance screen no longer shows it (the method has no caller); the inherit note comes from `StoreSettings::getAppearanceThemeNote()`, which checks `hasUsableSource()` and so counts Divi's reader.

## Bricks (implemented; verified on 2.1.3)

> Implemented as `app/Services/Theme/Readers/BricksSettingsReader.php`, registered as `'bricks'` in `ThemePalette::$settingsReaders` (so the filter context is `['theme' => 'bricks']`). Bricks publishes neither its palette nor its theme styles to theme.json, so before this reader inheriting read **nothing** and the body got `fluent-cart-no-colors`. Verified in the browser with Bricks 2.1.3 active on `/new-shop/` and a product page, with a theme style simulated in-process (the site has none). Details and deviations:
>
> - **Detection:** `Bricks\Theme::$instance` is a running instance holding a `Bricks\Theme_Styles` (created unconditionally in its constructor). Not by theme name, so a child theme works. An idle stub (classes loaded, no instance) doesn't claim.
> - **Reader order:** Bricks sits after Divi (full order in [Coverage at a Glance](#coverage-at-a-glance)). Every check but Astra's needs live vendor state an idle stub doesn't provide; among those the order is arbitrary.
> - **Which style:** not re-derived. Bricks scores every style's conditions for the page on `wp` and keeps its choice in `Theme_Styles::$settings_by_id` — the array its own stylesheet is printed from. On a front-end page that array is read as is (post id = whatever Bricks used: `get_the_ID()`, or `page_for_posts` on the blog). A page no style applies to states nothing. With "collect all matching styles" on, the styles are read per value, most specific first, as the stylesheet cascade resolves them (a later style's body font size doesn't hide an earlier style's body colour). `get_setting_by_key()` was **not** used: it only looks at the most specific style.
> - **No page (admin preview, REST):** `wp` hasn't fired, so Bricks has chosen nothing. The reader calls `Theme_Styles::set_active_style(0)` (the site-wide conditions — the same fallback Bricks' own block-editor integration uses) and puts `$settings_by_id` back afterwards, because `set_active_style()` only ever appends.
> - **Caching:** `ThemePalette` caches per request. One request shows one page and Bricks chooses before FluentCart prints (`wp` < `wp_head`), so that is correct.
> - **Colour values:** printed in Bricks' own order (`Assets::generate_css_color()`): a palette colour as its palette property — `var(--bricks-color-{id})`, or the property a palette colour's raw `var(--x)` names — then `raw`, then `rgb`, then `hex`. Palette references stay live; `vendorValues()` takes the palette's colours from `BricksSettingsReader::paletteValues()` (`Database::$global_data['colorPalette']`, else the option), so `settingValue()` attaches the hex fallback. A colour whose palette entry is gone is the colour it saved. An opaque `rgb()/rgba(…, 1)` is its hex.
> - **Unwritable:** a translucent rgba (theme style or palette), dynamic data, gradients, and a `var()` nothing measures aren't stated. A set-but-unwritable value isn't replaced by the next setting in its chain.
> - **Accent:** Primary color, else the Link colour. **Button:** Bricks' default Button element is style `primary` (`.bricks-background-primary`), so the button is `button.primaryBackground`, else Primary color. Text: `primaryTypography.color` → `button.typography.color` → inherited body text while it reads (4.5:1) → `readableText()`. **Hover:** `:hover`-suffixed keys (verified: Bricks prints `primaryBackground:hover` as a `:hover` rule, `Assets::generate_css_rules_from_setting()`), `primaryBackground:hover` (or `colorPrimary:hover` when the button comes from Primary color); an unset hover text isn't stated, so the resting text carries over.
> - **Surface:** `siteBackground` paints `html`; on a **boxed** layout `contentBackground` paints the `.brx-boxed` body over it. On a wide layout `.brx-boxed` never exists, so a content background there is ignored (a deviation from the earlier table). A background image states no surface. With no background set, Bricks' stylesheet paints the body `#fff`, so the surface is `#ffffff` — but only when the style states some colour; a style that states none returns `[]`.
> - **Border:** not stated (`--bricks-border-color` is static).
> - **Browser check (owner simulation):** FluentCart printed `--fct-btn-bg-color:#ff5500`, `--fct-btn-text-color:#ffffff`, `--fct-btn-hover-bg-color:#222222`, text `#222222`, card/surface `#f5f0e6`, accent `var(--bricks-color-fctbrand, #7c3aed)`. Bricks' own CSS on the same request: `body{color:#222222}`, `html{background-color:#f5f0e6}`, primary button `#ff5500`/`#ffffff`, hover `#222222`, `--bricks-color-fctbrand:#7c3aed`. The product-card button and a Bricks primary button computed identically (rest 3.21:1 — the stated brand pair is worn above the 3:1 floor; hover 15.91:1).

| Role | Setting (theme style Bricks applies to the page) |
|---|---|
| `accent` | `colors.colorPrimary` → `links.typography.color` |
| `text` | `typography.typographyBody.color` |
| `surface` | boxed: `general.contentBackground.color` → `general.siteBackground.color`; wide: `siteBackground.color`; image → none; unset → `#ffffff` |
| `border` | none |
| `button_bg` | `button.primaryBackground` → `colors.colorPrimary` |
| `button_text` | `button.primaryTypography.color` → `button.typography.color` → body text if it reads → `readableText()` |
| `button_hover_bg` | `button.primaryBackground:hover` (→ `colors.colorPrimary:hover` when the button is the Primary color) |
| `button_hover_text` | `button.primaryTypography:hover.color` → `button.typography:hover.color` → not stated |

- **Limitations:**
  - Page-settings backgrounds and colours (per-page overrides in Bricks' page settings) aren't read; only the page's `siteLayout` is.
  - Breakpoint-suffixed keys (`:tablet_portrait` etc.) aren't read; the unsuffixed (base) value speaks for all. The pre-1.3.5 `_hover` key spelling isn't read.
  - Secondary / light / dark / outline button styles and a style-less Button (`button.background`) aren't read; FluentCart's button follows the default primary button.
  - Global variables (`bricks_global_variables`) aren't resolved: a raw `var(--my-var)` that isn't a palette colour isn't stated.
  - Multisite main-site palettes are followed through `Database::$global_data`, not re-read.

## GeneratePress (implemented; verified on 3.6.1)

> Implemented as `app/Services/Theme/Readers/GeneratePressSettingsReader.php`, registered as `'generatepress'` in `ThemePalette::$settingsReaders` (so the filter context is `['theme' => 'generatepress']`). GeneratePress publishes its Global Colors to the editor palette (`add_theme_support('editor-color-palette')`, `generate_get_editor_color_palette()`) as **bare** `var(--slug)` references, so before this reader inheriting could name them but not measure them: the slot guesses wrote `var(--base)` (#f0f0f0 — not what GeneratePress paints behind content) as the surface, derived nothing, and owned no button. Verified in the browser with GeneratePress 3.6.1 (GP Premium not installed) on `/new-shop/` and a product page. Details and deviations:
>
> - **Detection:** `GENERATE_VERSION`, `generate_get_defaults()`, `generate_get_color_defaults()`, `generate_get_global_colors()`, **and** `generate_enqueue_dynamic_css` hooked on `wp_enqueue_scripts` (inc/css-output.php) — the printer that paints every colour read, so a site that unhooked it isn't read. Not by theme name, so a child theme works. An idle stub (functions and constant loaded, printer not hooked) doesn't claim.
> - **Reader order:** `blocksy` → `kadence` → `divi` → `bricks` → `generatepress` → `astra`. GeneratePress's check needs live state an idle stub doesn't provide (the hooked printer); Astra's bare `function_exists()` still goes last.
> - **Read with:** `get_option('generate_settings')` over `generate_get_color_defaults()` + `generate_get_defaults()` via `wp_parse_args()` — exactly how `generate_base_css()` / `generate_advanced_css()` merge before printing. **Not** `generate_get_option()`: it only answers keys `generate_get_defaults()` knows, and every content/button colour lives in `generate_get_color_defaults()`, so it returns `null` for them. A saved `''` is kept as `''` (wp_parse_args), and `GeneratePress_CSS::add_property()` prints nothing for it.
> - **Vendor values:** `vendorValues()` now includes `--{slug}` => colour from `generate_get_global_colors()` (the list printed on `:root`), only while the reader applies. This alone makes the bare editor palette measurable, so even the slot-guess path (reader filtered off) derives tones and owns a readable button: on a stock install the reader-off path now writes `--fct-btn-bg-color:var(--accent, #1e73be)` instead of standing the button down.
> - **Accent:** `content_link_color` (paints `.inside-article a`, default `''`) → `link_color` (`a`, default `var(--accent)`). The Link colour is used rather than the `accent` Global Color itself: it's the setting GeneratePress paints its brand colour through, and it follows the owner when they repoint links at another Global Color; the default is the `accent` Global Color anyway.
> - **Text:** `content_text_color` → `text_color` (default `var(--contrast)`). **Surface:** `content_background_color` (default `var(--base-3)`, paints `.separate-containers .inside-article` and `.one-container .container`, i.e. behind the store on both layouts) → `background_color` (the body, default `var(--base-2)`) when the content area is saved empty (transparent). Both empty → not stated (the browser's white isn't a theme choice).
> - **Button:** `form_button_background_color` / `form_button_text_color` (defaults `#55555e` / `#ffffff` — GeneratePress's button is grey, not its accent), hover `form_button_background_color_hover` / `form_button_text_color_hover` (`#3f4047` / `#ffffff`). An empty resting background or text is what `main.css` paints (`button{background:#55555e;color:#fff}`), so it states that. `main.css` has no button hover, so an empty hover states none and FluentCart derives it (deviation: GeneratePress itself would not change colour on hover). An empty hover text isn't stated; `resolve()` carries the resting text over while it reads.
> - **Unwritable:** `rgba()`, `rgb()`, named colours, and a `var(--slug)` naming a Global Color that doesn't exist (nothing measures it) aren't stated. A set-but-unwritable value ends its chain: a translucent Content background doesn't fall through to the body background, an unwritable button isn't replaced by the stylesheet grey (no button, no hover). An unwritable button text gets `readableText()`.
> - **Border:** not stated. `form_border_color` (default `var(--base)`, #f0f0f0 — 1.1:1 on white) is only the inputs' border, not a hairline.
> - **Stated texts:** worn exactly as given in `resolve()`, at any contrast; only an empty hover text is filled, through `hoverTextFor()`, as for every reader.
> - **Browser check** (theme `generatepress`, saved row `{"background_color":"#4b9cee"}`):
>   - *Reader off:* `--fct-btn-bg-color:var(--accent, #1e73be)`, card `var(--base, #f0f0f0)`; card button `#1e73be`/white 4.94:1, hover `#3984c6`/black. GeneratePress's own button on the same page: `#55555e`/white.
>   - *Reader on:* `--fct-btn-bg-color:#55555e`, hover `#3f4047`, text `var(--contrast, #222222)`, accent `var(--accent, #1e73be)`, card `var(--base-3, #ffffff)`. Product-card and product-page buttons computed `#55555e`/white 7.38:1, hover `#3f4047`/white 10.32:1 — identical to a plain `<button>` GeneratePress paints in `.inside-article`.
>   - *Owner simulation* (in-process `option_generate_settings`, dynamic-CSS cache skipped; a new Global Color `fct-brand` #7c3aed with the Link colour on it, text `#222222`, content `#f5f0e6`, button `#ff5500`/`#ffffff`, hover `#222222`/`#ffffff`): FluentCart printed accent `var(--fct-brand, #7c3aed)`, text `#222222`, card `#f5f0e6`, button `#ff5500`/`#ffffff`, hover `#222222`/`#ffffff`. GeneratePress's own CSS on the same request: `a{color:var(--fct-brand)}`, `.inside-article{background-color:#f5f0e6}`, `button{color:#ffffff;background-color:#ff5500}`, `button:hover{…#222222}`, `--fct-brand:#7c3aed`. FluentCart and GeneratePress buttons computed identically (rest 3.21:1 — the stated brand pair is worn above the 3:1 floor; hover 15.91:1). No `generate_*` option changed.

| Role | Setting (`generate_settings`) | Default |
|---|---|---|
| `accent` | `content_link_color` → `link_color` | `''` → `var(--accent)` |
| `text` | `content_text_color` → `text_color` | `''` → `var(--contrast)` |
| `surface` | `content_background_color` → `background_color` | `var(--base-3)` |
| `border` | none (`form_border_color` is the inputs' border) | — |
| `button_bg` | `form_button_background_color`; empty → `#55555e` (main.css) | `#55555e` |
| `button_text` | `form_button_text_color`; empty → `#ffffff` (main.css); unwritable → `readableText()` | `#ffffff` |
| `button_hover_bg` | `form_button_background_color_hover`; empty → not stated (derived) | `#3f4047` |
| `button_hover_text` | `form_button_text_color_hover`; empty → not stated (resting carries over) | `#ffffff` |

- **Limitations:**
  - GP Premium isn't installed here and wasn't verified. Its Colors module adds per-element colours (header, navigation, sidebar, footer, WooCommerce buttons) and can filter the defaults; the reader honours the `generate_option_defaults` / `generate_color_option_defaults` filters but reads no Premium-only keys.
  - Per-page Layout meta (e.g. full-width / no content container) isn't read; the content area is assumed to be painted as on the default layouts.
  - Mobile/tablet colour variants don't exist in GeneratePress free; none are read.
  - `ThemePalette::sourceLabel()` counts the 7 published Global Colors, but has no caller since #2923.

(YOOtheme is out of scope.)


---

## Border Radius

Readers that can read a radius also implement `ThemeRadiusReader` (`app/Services/Theme/Readers/ThemeRadiusReader.php`): `radii()` returns role => the length the theme prints, for `card`, `btn` and `input`. It is a separate interface so adding it didn't change `ThemeSettingsReader` for third-party implementers. `ThemePalette::radii()` runs the site editor first, then the first applying reader that implements it, then the `fluent_cart/theme/radius_roles` filter, and normalises every value through `RadiusPalette::sanitizeLength()` (see [03](03-theme-inheritance.md#pipeline)).

Rules, on top of the colour readers' rules:
- **A role is read only where the theme has a setting for it.** A radius the theme only hard-codes in its stylesheet (Kadence's 3px inputs, Astra's 2px inputs, GeneratePress's square inputs) isn't stated.
- **An empty setting states what the theme then paints**, when that is one value (Blocksy's and Kadence's 3px). When it isn't (Astra), nothing is stated.
- **Desktop speaks for all**, as for the colours. **Only four equal corners are one length**; a value outside the grammar (`%`, `calc()`, two values) states nothing.
- **Switched off means switched off.** When `fluent_cart/theme/settings_roles` returns `[]` for a reader that stated colours, `radii()` skips the readers as well. The site editor's radius isn't a reader and still counts.
- **WooCommerce-only settings aren't read.** Blocksy's `cardProductRadius` and Kadence's `product_archive_*` style WooCommerce product cards and are only printed with WooCommerce, so no theme states a FluentCart card radius. `card` comes from the filter (or `customize`) only.

| Theme | `btn` | `input` | `card` |
|---|---|---|---|
| Astra 4.13.11 | `button-radius-fields` desktop corners + `desktop-unit` (px/em/%); empty → not stated | — (no setting; stylesheet 2px) | — (`post-card-border-radius` is blog cards) |
| Blocksy 2.1.57 | `buttonRadius` (ct-spacing, responsive → desktop; custom state worn as typed); unset/empty → `3px` | `formFieldBorderRadius` (number, px; default `3`); `forms_type` ≠ `classic-forms` → `0` | — (`cardProductRadius` is WooCommerce) |
| Kadence 1.5.0 | `buttons_border_radius.size.desktop` + `unit.desktop` (px/em/rem/%); non-numeric → `3px` | — (no setting; stylesheet 3px) | — |
| Divi 5.0.1 | `absint(all_buttons_border_radius)` px, default `3` | — | — |
| Bricks 2.1.3 | theme style `button.primaryBorder.radius` → `button.border.radius` | theme style `form.fieldBorder.radius` (the Form element's fields) | — |
| GeneratePress 3.6.1 | — (no setting; doesn't implement `ThemeRadiusReader`) | — (stylesheet `0`) | — |

Source evidence (theme files):
- **Astra:** default `button-radius-fields` is empty per corner (`inc/core/class-astra-theme-options.php:382`); printed per corner via `astra_responsive_spacing()` on the global button selector (`inc/class-astra-dynamic-css.php:2819`); units `px`/`em`/`%` (`inc/customizer/configurations/buttons/class-astra-customizer-button-configs.php:593`). Static CSS paints `button{border-radius:2px}` but `.button,input[type=submit]{border-radius:0}` (`assets/css/minified/main.min.css`), hence "not stated" when empty.
- **Blocksy:** `buttonRadius` → `--theme-button-border-radius`, `empty_value` 3 (`inc/dynamic-styles/global/all.php:271`); stylesheet `border-radius:var(--theme-button-border-radius, 3px)`. `formFieldBorderRadius` default 3, printed only when ≠ 3 (`inc/dynamic-styles/global/forms.php:92`); the control is shown only for classic forms (`inc/options/general/form-elements.php:80`), and modern forms resolve `var(--has-classic-forms, …)` to an invalid value (square). `blocksy_spacing_prepare_for_device()` (`inc/css/spacing.php:136`) is what `spacingLength()` mirrors.
- **Kadence:** default `buttons_border_radius` empty per device, unit px (`inc/components/options/component.php:519`); printed through `render_range($size, 'desktop')`, numeric sizes only (`inc/components/styles/component.php:2131`, `:4270`); stylesheet `button,.button,…{border-radius:3px}` (`assets/css/global.min.css`).
- **Divi:** `absint( et_get_option( 'all_buttons_border_radius', '3' ) )` (`functions.php:5759`), printed when ≠ 3 (`functions.php:6298`); Customizer `absint`, 0–100 (`functions.php:4917`); default `'3'` (`includes/builder/class-et-global-settings.php:113`).
- **Bricks:** button `border` / `primaryBorder` controls (`includes/theme-styles/controls/element-button.php:33`, `:142`), form `fieldBorder` (`element-form.php:83`); radius printed per corner, a non-zero bare number taking `px` (`includes/assets.php:2076`).
- **GeneratePress:** no radius option; `main.min.css` paints inputs `border-radius:0` and gives buttons none.

Checked on the local site (each theme loaded for one WP-CLI process, nothing switched): Astra (active) `{"btn":"30px"}` from its saved `button-radius-fields` (30 on every desktop corner); Blocksy child `{"btn":"100px","input":"30px"}`; Kadence and Divi (nothing saved) `{"btn":"3px"}`; Bricks (no theme style on the site) and GeneratePress `[]`; block themes: `fluent-theme` `{"btn":"9999px"}` (its `var(--wp--custom--radius--full)`), `fse-green` `{"btn":"0"}`.

### Block themes (theme.json)

Block themes need no reader: `ThemePalette::radiusGlobals()` reads theme.json (paths and resolution in [03](03-theme-inheritance.md#pipeline)). The button element outranks the Button block within one origin because FluentCart's buttons are plain `<button>`s, which the element style matches. A style variation the owner picked lives in the user origin, so it outranks the theme's own values. `card` comes only from **Customize** or the `fluent_cart/theme/radius_roles` filter.

Live check on WP 7.1.2 (each theme made active, `ThemePalette::radii()` printed, product page `/item/hello-2/` fetched with source `inherit_from_theme`; the site was restored after each theme and the options, store settings and every `wp_global_styles` post compared identical before/after):

| Theme | Where it states it | `radii()` | Printed on the page |
|---|---|---|---|
| fluent-theme | `elements.button` `var(--wp--custom--radius--full)` | `{"btn":"9999px"}` | `--fct-btn-radius:9999px` |
| fse-green | `elements.button` `0` | `{"btn":"0"}` | `--fct-btn-radius:0` |
| online-courses-fse | `blocks.core/button` `50px` | `{"btn":"50px"}` | `--fct-btn-radius:50px` |
| Twenty Twenty-Five | nothing for buttons or inputs (its search radius is in a `css` string) | `[]` | nothing |
| TT5 + Afternoon | `blocks.core/button` `0px` | `{"btn":"0px"}` | `--fct-btn-radius:0px` |
| TT5 + Midnight | `elements.button` `0px`, `blocks.core/search` `0px` | `{"btn":"0px","input":"0px"}` | both |
| Twenty Twenty-Four | `elements.button` `.33rem` (its quote/image radii are fluid `spacing--20`, not read) | `{"btn":"0.33rem"}` | `--fct-btn-radius:0.33rem` |
| Twenty Twenty-Three | `elements.button` `0` | `{"btn":"0"}` | `--fct-btn-radius:0` |

Not read on block themes: radii set only inside a block's `css` string (TT5's `& .wp-block-search__input{border-radius:3.125rem}`), `blocks.core/search.elements.button` (the search button, not a store button), and per-block variations.

**Not covered:** tablet/mobile radii; per-corner shapes (pill-left buttons etc.); secondary/outline button radii; Bricks breakpoint-suffixed keys and page settings; GP Premium; Divi 5 module presets; any product-card radius (WooCommerce settings); theme.json `styles.blocks.core/button` (only the `button` element is read).

**Tests:** radius cases [200]–[213] in `tests/codeception/Cases/storefront-colours.md`, in each `<Theme>SettingsReaderTest` and in `ThemePaletteTest` (site editor, presets/custom properties, text input → select, ordering, filter re-normalisation).


---

## Rollout Order

1. **Astra** (done, #2909). Most common, fully verified, and a clean public API.
2. **Blocksy** (done, #2912), **Kadence** (done, #2913). Settings map cleanly. Both need `var()` kept live (dark mode, palette switching).
3. **Divi** (done, #2914). Flat hex options. Presets aren't covered.
4. **Bricks** (done, #2919). Only when a theme style applies to the page.
5. **GeneratePress** (done, #2922). Its Global Colors also make its bare editor palette measurable.

---

## Tests

- **One integration test class per reader:** `tests/codeception/Integration/Services/Theme/<Theme>SettingsReaderTest.php`. Each one stubs the theme's own functions from `tests/codeception/Support/Stubs/<Theme>Stubs.php` (e.g. `astra_get_option`). The cases cover the theme's defaults, a different swatch, a custom hex, empty keys following the theme's own fallback, the hover pair and, for Astra, the outline presets.
- **Resolution order:** each class also checks that a site-editor button outranks the reader, and that the reader outranks the palette-slot guess.
- **Default doesn't move:** a store on `default` or `customize` is untouched by readers, because readers only run under `inherit_from_theme`.
