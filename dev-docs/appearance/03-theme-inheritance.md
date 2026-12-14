# Storefront Appearance — Theme Inheritance

> **Last updated:** 2026-10-01
> See [README.md](README.md) for the full file map.

---

## Pipeline

Under `inherit_from_theme`, `FrontendTheme::getThemeColors()` maps every registry key to `ThemePalette::resolve()[role]`:

```
ThemePalette::palette()          wp_get_global_settings(['color','palette'])
  │                              theme + custom origins only (WP's own default origin dropped)
  ├─ filter fluent_cart/theme/palette
  └─ usableEntries()             keep hex / var(--x) / var(--x, #hex);
                                 a bare var(--x) gains a hex fallback from vendorValues()

ThemePalette::settingsRoles()    the active theme's own settings, by role (see 10-theme-settings-readers.md)
  ├─ first reader in $settingsReaders whose applies() is true
  └─ filter fluent_cart/theme/settings_roles → re-sanitised through settingValue()

ThemePalette::anchors()          surface, text, accent, button_bg (+ button_text)
  ├─ surface/text: wp_get_global_styles(['color']) background+text (both halves)
  │                → reader surface (+ its text) → anchor map slugs
  ├─ accent:       reader accent → anchor map slug
  └─ button_bg:    buttonGlobals() (theme.json styles.elements.button.color)
                   → reader button_bg/button_text → anchor map slug → accent

ThemePalette::resolve()          anchors + derived tones (mixes of text into surface),
                                 reader border (else derived), button_text by contrast,
                                 secondary button, hover pair: buttonGlobals() :hover
                                 → reader hover pair → button shifted ±12% (#2898)
  └─ filter fluent_cart/theme/roles

ThemePalette::radii()            border radii by role: card, btn, input (RadiusPalette::roles())
  ├─ theme.json (theme + user origins, core's left out; the user origin — site editor
  │  edits or a picked style variation — over the theme's; per origin, first stated path wins):
  │    btn   ← styles.elements.button.border.radius → styles.blocks.core/button.border.radius
  │    input ← styles.elements.textInput.border.radius → styles.elements.select.border.radius
  │            → styles.blocks.core/search.border.radius
  │    card  ← nothing (no theme.json path names a product card; featured-image radius isn't one)
  │    {"ref": "styles.…"} → followed in the merged data (≤ 3 hops; a ref isn't four corners);
  │    var:preset|border-radius|x / var(--wp--preset--border-radius--x) → settings.border.radiusSizes;
  │    var:preset|spacing|x / var(--wp--preset--spacing--x) → settings.spacing.spacingSizes
  │      (a fluid min()/clamp() size fails the grammar and is dropped);
  │    var(--wp--custom--a--b) → settings.custom.a.b; four equal corners → one length
  ├─ first applying reader implementing ThemeRadiusReader, for roles still unstated
  │    (skipped when settings_roles was filtered to [] for a reader that stated colours:
  │     a reader the site switched off states no radius either; the site editor still counts)
  └─ filter fluent_cart/theme/radius_roles ($radii, ['theme' => get_template(), 'reader' => key|''])
       → every value re-normalised through RadiusPalette::sanitizeLength(); unknown roles dropped
```

Radii follow the colours' rule: the site editor first, then the theme's own setting, and a role nothing states is not printed. A radius is one length (`0`, or a number in `px`/`rem`/`em`); per-corner values that differ, percentages, `calc()` and anything else outside that grammar are dropped rather than guessed. The per-theme radius keys are in [10-theme-settings-readers.md](10-theme-settings-readers.md#border-radius). `FrontendTheme` prints them as `--fct-card-radius` / `--fct-btn-radius` / `--fct-input-radius` under `inherit_from_theme` only.

**When nothing is written:**
- Nothing at all is written, and the body gets `fluent-cart-no-colors`, only when `ThemePalette::hasUsableSource()` is false: no usable palette, no global-styles background or text, no reader role, and no `buttonGlobals()` background.
- An anchor that can't be measured (a bare `var()` with no known hex) is still written as-is. What's left unwritten is what needs a hex to compute: the derived tones (`border`, `divider`, `text_muted`, …) when text and surface can't both be measured, so the stylesheet fallback applies.
- An unmeasurable button background nobody chose (a palette reference) writes neither half of the button pair, nor the hover pair. One the owner chose (site editor or theme settings) is written as given with its stated text and hover; nothing is derived beside it.

---

## The Anchor Map

`ThemePalette::anchorMap()` (filter `fluent_cart/theme/anchor_map`) lists, per anchor role, the palette slugs to try, in order. Shared names come first, vendor slugs after:

| Role | Slugs tried |
|---|---|
| `surface` | `base`, `background`, `white`, `base-2`, `light`, `ast-global-color-4`, `theme-palette9`, `palette-color-8` |
| `text` | `contrast`, `text`, `foreground`, `black`, `dark`, `contrast-2`, `ast-global-color-3`, `theme-palette4`, `palette-color-3` |
| `accent` | `primary`, `accent`, `brand`, `accent-1`, `theme-1`, `link`, `ast-global-color-0`, `theme-palette1`, `palette-color-1` |
| `button_bg` | `primary`, `accent`, `brand`, `contrast`, `accent-1`, `theme-1`, `ast-global-color-0`, `theme-palette1`, `palette-color-1` |

---

## Vendor Values: Making References Measurable

Several themes publish their palette as bare CSS variables. For example, Astra's `theme.json` palette is `var(--ast-global-color-N)`. PHP can't measure a bare reference, so derived tones and button text couldn't be computed.

`ThemePalette::vendorValues()` (filter `fluent_cart/theme/vendor_values`) builds a `--name => #hex` map from the vendor's own API:

| Vendor | Source |
|---|---|
| Astra | `astra_get_option('global-color-palette')['palette']`: index N → `--ast-global-color-N` |
| Kadence | `KadenceSettingsReader::paletteValues()`: `\Kadence\kadence()->palette_option('paletteN')`, N = 1..15 |
| Blocksy | `BlocksySettingsReader::paletteValues()`: `blocksy_manager()->colors->get_color_palette()`: each slot's `variable` → `--theme-palette-color-N` (or its custom name). Its editor palette already ships `var(--x, #hex)`; this is for the bare references its Customizer settings hold |
| Bricks | `BricksSettingsReader::paletteValues()`: `Database::$global_data['colorPalette']`, else the `BRICKS_DB_COLOR_PALETTE` option (`bricks_color_palette`); each colour → `--bricks-color-{id}` (or the property its raw `var(--x)` names) |
| GeneratePress | `GeneratePressSettingsReader::paletteValues()`: `generate_get_global_colors()`: each Global Color's `slug` → `--{slug}` (the list GeneratePress prints on `:root` and publishes to the editor palette as bare `var(--{slug})`). Only while its reader applies — `--accent` / `--base` are generic names |

A bare `var(--ast-global-color-0)` becomes `var(--ast-global-color-0, #046bd2)`. The browser still follows the live variable, and PHP measures the fallback.

---

## Site Editor Buttons

`ThemePalette::buttonGlobals()` reads `styles.elements.button.color`, and since #2898 also `styles.elements.button.:hover.color`, from the `theme` and `user` theme.json origins. WordPress core's origin is excluded, because it ships `#32373c` for every site. A stated background outranks every palette guess. A button text stated with no background is worn as given on whatever background the button otherwise gets.

---

## Astra in Detail

Verified on Astra **4.13.11** without Astra Pro.

### Where Astra keeps its colours

**Global Palette (9 swatches)**
- **Stored in:** `astra-settings['global-color-palette']['palette']`, 9 strings.
- **Output as:** `:root{--ast-global-color-0..8}` via `astra_generate_global_palette_style()`.
- **Presets:** a separate option, `astra-color-palettes` (`currentPalette`, `palettes`). A missing option is normal.
- **Slot meanings** (`Astra_Global_Palette::get_palette_labels()`): 0 Brand, 1 Alternate Brand, 2 Headings, 3 Text, 4 Primary Background, 5 Secondary Background, 6 Alternate Background, 7 Subtle Background, 8 Other. Slots 4–7 are only ordered this way when `astra_4_8_9_compatibility()` is true. Older installs swap 4↔5 and 6↔7.

**Theme Color** (stored as `var(--ast-global-color-N)`, or a raw hex/rgba when the owner picks a custom colour)
- **Accent:** `theme-color`
- **Links:** `link-color`, which falls back to `theme-color`
- **Link hover:** `link-h-color`
- **Heading:** `heading-base-color`
- **Body text:** `text-color`
- **Borders:** `border-color`, also output as `--ast-border-color`

**Surface Color** (responsive `[desktop|tablet|mobile]['background-color']`; an empty tablet or mobile value inherits desktop)
- **Site background:** `site-layout-outside-bg-obj-responsive`
- **Content background:** `content-bg-obj-responsive`

**Buttons, Primary** (empty by default)
- **Keys:** `button-color`, `button-h-color`, `button-bg-color`, `button-bg-h-color`
- **Border keys:** `theme-button-border-group-border-color` / `-h-color`

**Buttons, Secondary** (empty by default)
- **Keys:** `secondary-button-color`, `secondary-button-h-color`, `secondary-button-bg-color`, `secondary-button-bg-h-color`
- **Border keys:** `secondary-theme-button-border-group-border-color` / `-h-color`

**How empty button keys fall back** (Astra's dynamic CSS):
- **Background:** `button-bg-color` → `theme-color`
- **Hover background:** `button-bg-h-color` → `link-h-color`
- **Text:** `button-color` → `astra_get_foreground_color(theme-color)` (black or white by contrast)
- **Hover text:** `button-h-color` → `astra_get_foreground_color(link-h-color)`
- **Outline presets:** presets `button_04/05/06` give a transparent background, a border in the background colour, and text in the accent.

### Runtime API

Astra's own API, for reference. FluentCart calls only `astra_get_option()`, both in the settings reader and in `vendorValues()` for the palette.

| Call | Returns |
|---|---|
| `astra_get_option($key, $default = '')` | Saved value merged over Astra's defaults. An empty string returns `$default`. |
| `astra_get_palette_colors()` | The presets structure (filter `astra_global_color_palette`) |
| `Astra_Global_Palette::generate_global_palette_style()` | `['--ast-global-color-N' => hex]` |
| `apply_filters('astra_before_foreground_color_generation', 'var(--ast-global-color-0)')` | The hex for an exact `var(--ast-global-color-N)`. The resolving method is an instance method with no stored instance, so this filter is the reachable path. FluentCart doesn't use it. |
| `astra_get_foreground_color($hex)` | Black or white for text on `$hex` |

### What FluentCart reads from Astra

Since the Astra settings reader shipped, FluentCart reads Astra's **settings** first and uses palette slots only as a fallback. The table below shows the behaviour **before** the reader. The reader's mapping is in [10-theme-settings-readers.md](10-theme-settings-readers.md).

#### Before the settings reader (history)

| Astra setting | FluentCart role | Read? |
|---|---|---|
| Palette swatch 0 | `accent`, `button_bg` | Yes (via the anchor map) |
| Palette swatch 3 | `text` | Yes |
| Palette swatch 4 | `surface` | Yes |
| Palette swatches 1, 2, 5–8 | none | No |
| `theme-color` (Accent) | `accent` should follow it | **No.** Assumed to be swatch 0. |
| `link-color` / `link-h-color` | none | No |
| `heading-base-color` | none (headings use `primary_text_color`) | No |
| `text-color` | `text` should follow it | **No.** Assumed to be swatch 3. |
| `border-color` | `border` | **No.** Derived 18% text into surface. |
| `content-bg-obj-responsive` | `surface` | **No.** Assumed to be swatch 4. |
| `button-bg-color` / `button-color` | `button_bg` / `button_text` | **No.** Swatch 0 plus a measured text. |
| `button-bg-h-color` / `button-h-color` | `button_hover_bg` / `button_hover_text` (#2898) | **No.** Derived ±12%. |
| Secondary button keys | none (FluentCart's outline button keeps the page surface) | No |

**What that meant for Astra stores.** It worked while the owner kept Astra's defaults, because every Theme Color key pointed at the expected swatch. It broke silently as soon as the owner changed:
- the **Accent** to a different swatch or a custom hex
- the **Body Text** or **Content Background**
- any **Button** colour

In each case FluentCart kept following the default swatch. The settings reader fixed all three.

### The Astra settings reader

`AstraSettingsReader` reads Astra's **settings**, not the swatch positions, and resolves them through the palette. The value stays live in the browser, and PHP gets a hex to measure.

| FluentCart role | Astra source, in order |
|---|---|
| `accent` | `theme-color` |
| `text` | `text-color` |
| `surface` | `content-bg-obj-responsive.desktop.background-color` → `site-layout-outside-bg-obj-responsive.desktop.background-color` |
| `border` | `border-color` (instead of deriving) |
| `button_bg` | `button-bg-color` → `theme-color` |
| `button_text` | `button-color` → `ColorMath::readableText(button_bg)` |
| `button_hover_bg` | `button-bg-h-color` → `link-h-color` |
| `button_hover_text` | `button-h-color` → `ColorMath::readableText(button_hover_bg)` |

How each value is resolved (`ThemePalette::settingValue()`):
- **Empty:** falls through to the next source.
- **`var(--ast-global-color-N)`:** the reference is kept, and the hex from `vendorValues()` is added as its fallback. `var(--ast-global-color-N, #hex)` stays live and is measurable.
- **Hex:** used as-is (lowercased). Only a hex or `var(--x[, #hex])` is accepted; `rgb()`/`rgba()` and anything else isn't stated. A button background that's set but unwritable drops the pair rather than falling back to `theme-color`.
- **Outline presets** (`button-preset-style` `button_04/05/06`): no button roles are stated, so the button falls back to the palette-slot guess.

Where it plugs in: `AstraSettingsReader::applies()` gates it on `function_exists('astra_get_option')`, and `ThemePalette::settingsRoles()` runs it (last in the reader order) behind the `fluent_cart/theme/settings_roles` filter. Its roles outrank the palette-slot guesses. Two site-editor sources outrank it: the global-styles page pair (both halves) for surface/text, and `buttonGlobals()` for the button. `AstraSettingsReaderTest` covers it with a stubbed `astra_get_option` (`tests/codeception/Support/Stubs/AstraStubs.php`).

The readers for Kadence, Blocksy, Divi 5, Bricks and GeneratePress, mapped the same way, are in [10-theme-settings-readers.md](10-theme-settings-readers.md).
