# Bricks addon anatomy

`fluent-cart-bricks-blocks`, against the Bricks theme at `wp-content/themes/bricks/` (2.1.4 when checked). Paths are relative to the addon root; `BRICKS/` means the theme, `CORE/` means `fluent-cart`. Checked on 2026-10-07 — reopen the files before relying on a detail. The addon's `CLAUDE.md` has stale details (core's category is `fluent-cart`, not `fluent_cart_product`); trust the code.

## Naming

| Thing | Pattern | Example |
|---|---|---|
| Class / file | `<Name>Element extends \Bricks\Element` in `app/Modules/Integrations/Bricks/Elements/<Name>Element.php` (namespace `FluentCartBricksBlocks\App\Modules\Integrations\Bricks\Elements`) | `ProductCardElement.php` |
| `$name` | `fluentcart-<kebab>` | `fluentcart-product-card`, `fluentcart-checkout`, `fluentcart-product-sku` |
| `$category` | `'fluent-cart'` (shared with core's elements; label comes from the addon's `bricks/builder/i18n` filter) | |
| `$icon` | a Themify `ti-*` class + ` fluent-cart-element-icon` (adds the FluentCart badge in the panel) | `'ti-layout-media-overlay fluent-cart-element-icon'` |
| Control groups | snake_case; Style-tab groups end in `_style` | `card_style`, `title_style`, `sale_badge_style` |
| Control keys | mostly camelCase (`cardBorder`, `titleTypography`); a few older ones are snake_case (`product_id`, `card_elements`) — keep whatever the element you extend uses, and use camelCase for new ones | |
| Text domain | `fluent-cart-bricks-blocks` | |

**Core has its own Bricks elements.** `CORE/app/Hooks/actions.php` boots `CORE/app/Modules/Templating/Bricks/BricksLoader.php`, which registers 8 `fct-*` elements (`fct-product-title`, `fct-product-short-description`, `fct-product-content`, `fct-product-stock`, `fct-price-range`, `fct-product-buy-section`, `fct-product-gallery`, `fct-products`), plus dynamic data and a `fct_product` template type. Check this list before adding an addon element so you don't duplicate one.

## Registration flow

1. `fluent-cart-bricks-blocks.php` → `boot/app.php`, which waits for core's `fluentcart_loaded`, then boots `Application` → `app/Hooks/actions.php` → `(new BricksIntegration())->register()`.
2. `BricksIntegration::register()` (`app/Modules/Integrations/Bricks/BricksIntegration.php`):
   - on `init` priority 20, returns unless `BRICKS_VERSION` is defined (themes load after plugins), then `registerElements()`;
   - `bricks/builder/i18n` → adds the `fluent-cart` → "FluentCart" category label;
   - `bricks/frontend/render_element` → conditionally enqueues the single-product sync script;
   - `wp_enqueue_scripts` → builder-only badge CSS.
3. `registerElements()` loops a `$elements` map (`'ClassName' => 'element-name'`) and calls `\Bricks\Elements::register_element($file, $name, $class)` (`BRICKS/includes/elements.php`), which `require_once`s the file.

**Checklist for a new element:**

1. the element class file;
2. its entry in the `$elements` map in `BricksIntegration::registerElements()`;
3. if it shows product/variation data on single-product templates: its name in `SINGLE_PRODUCT_SYNC_ELEMENTS` and matching selectors in `resources/bricks/single-product-sync.js`;
4. if it has its own JS: an input in `vite.config.mjs`.

## Rendering flow (front end)

Bricks calls `enqueue_scripts()` → `set_root_attributes()` → the `bricks/element/settings` filter → `render()`. In `render()` (see `ProductCardElement::render()`):

1. read `$this->settings`;
2. resolve the product: `queryType` `default` → `fluent_cart_get_current_product()` (current post or query-loop item); otherwise the product select, then a manual ID fallback → `Product::query()->find()`; add-to-cart style elements use a variation select instead;
3. no product → `return $this->render_element_placeholder([...]);`
4. load core assets (`AssetLoader::loadProductArchiveAssets()`, `loadSingleProductAssets()`, `loadAddToCartCss()`, `loadCartAssets()`/`loadCheckoutAssets()`, `loadMiniCartAssets()`) — called in `enqueue_scripts()` and again in `render()`;
5. call the core renderer and echo inside **`<div <?php echo $this->render_attributes('_root'); ?>>…</div>`**. The `_root` wrapper is what Bricks' generated `#brxe-<id>` CSS and custom attributes attach to — an element without it gets no style controls applied. (`CustomerDashboardElement` currently lacks it.)

## Rendering flow (builder canvas)

- The canvas renders **PHP `render()` over REST** (`BRICKS/includes/api.php` → `Ajax::render_element`), with `$element['is_frontend'] = false`. No addon element defines a `render_builder()` Vue template.
- Branch on `! $this->is_frontend` for editor-only output — e.g. `CheckoutElement` and `CustomerDashboardElement` swap in `Renderers/DummyCheckoutRenderer.php` / `DummyCustomerDashboardRenderer.php`.
- `bricks_is_builder_main()` (the builder's main window, not the canvas) is used only for the panel badge CSS.

## Shared code to reuse first

- `Elements/Traits/SaleBadgeTrait.php`, `SoldOutBadgeTrait.php` — `set…ControlGroups()`, `set…Controls()`, `render…Badge($product)`.
- `BricksIntegration::getProductOptions()` and `getVariationOptions($excludeSubscription)` — product/variation select options (≤ 50). `getProductOptions()` is duplicated in core's `BricksLoader`; prefer the addon's.
- `BricksIntegration::getButtonClasses($settings, $class)` — Bricks button classes (size, background, circle, outline).
- `Renderers/BricksCheckoutRenderer.php` — checkout layout built from settings repeaters.
- Front-end assets come from core: `FluentCart\App\Modules\Templating\AssetLoader` and `FluentCart\App\Vite`. The addon's own `app/Utils/Enqueuer/*` is framework scaffolding that elements don't use.

## JS

- Sources: `resources/bricks/single-product-sync.js` (listens for `fluentCartSingleProductVariationChanged`, updates SKU/stock/price/button/gallery), `resources/bricks/product-carousel.js` (re-initialises Swiper).
- Build: `npm run build` (flips `app/Utils/Enqueuer/Vite.php` dev mode via `resources/vite/vite.js`, outputs `assets/bricks/*.js`). `assets/` is gitignored — **build before testing**. `npm run build:zip` → `builds/fluent-cart-bricks-blocks.zip`.
- Enqueue: per element in `enqueue_scripts()` (e.g. `ProductCarouselElement`), or via the `bricks/frontend/render_element` filter for sync elements. There is no builder-only JS, and no element uses Bricks' `$scripts` property (JS init functions Bricks re-runs on the canvas) — consider it for canvas re-initialisation of interactive output.

## CSS

- **Style controls** generate CSS from `'css' => [['property' => 'color', 'selector' => '.fct-…']]` (`BRICKS/includes/assets.php`):
  - the root selector is `#brxe-<id>`; a control selector is appended after a space;
  - a selector starting with `&` attaches to the root itself (no space);
  - **comma-separated selectors are each scoped only when separated by `", "` (comma + space)** — Bricks replaces `", "` with `", #brxe-<id> "`. A comma without the space leaks;
  - no selector → the rule targets the root;
  - a `'value'` key gives a fixed value (e.g. a checkbox that sets `width: 100%`).
- **Saved value shapes** (needed when writing test fixtures — copy from a real saved element, don't guess):
  - border: `['width' => ['top' => …, 'unit' => [...]], 'style' => 'solid', 'color' => […], 'radius' => […]]`;
  - spacing / dimensions: `['top' => …, 'right' => …, 'bottom' => …, 'left' => …, 'unit' => […]]`;
  - typography: a flat map of CSS properties (`font-size`, `font-weight`, `color` => […], `font-family`, …);
  - color: an array (`hex` / `raw` / `rgb`).
- Control types the addon already uses: `color`, `typography`, `border`, `box-shadow`, `spacing`, `dimensions`, `number` (with `units`), `select`, `checkbox`, `text`, `repeater`, `image`, `separator`.
- **Hand-written CSS:** none for the front end — it comes from core via `AssetLoader`. The only builder CSS is the inline panel-badge rule in `BricksIntegration`. (`resources/scss/` is scaffold, not built.)

## Nesting

`BRICKS/includes/elements/base.php` supports `public $nestable = true`, `get_nestable_item()` (child blueprint), `get_nestable_children()` (starting children); children render with `Frontend::render_children($this, 'div')` (see `accordion-nested.php`). No API restricts which elements may be dropped inside — `$panel_condition` only controls whether an element appears in the panel. No addon or core element is nestable today. See `../parent-child-support.md`.

## i18n

`esc_html__('…', 'fluent-cart-bricks-blocks')`, text domain loaded on `plugins_loaded`. Builder panel labels go through the `bricks/builder/i18n` filter. No automated `.pot` step in `package.json`.

## Tests

None — no `tests/`, PHPUnit, lint or CI. Guidance: `.claude/commands/test-element.md` and the manual Playwright steps in `CLAUDE.md`. Verify with `php -l`, a build, and the browser workflow in `../browser-verification.md`.
