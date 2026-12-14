# Elementor addon anatomy

`fluent-cart-elementor-blocks`. Paths are relative to that plugin root unless noted. Checked against source on 2026-10-07 (Elementor 4.3.2 / Pro 4.0.4) — reopen the files before relying on a detail. The repo's own `CLAUDE.md` undercounts widgets (says 8+8; the code registers 31); trust the code.

## Naming

| Thing | Pattern | Example |
|---|---|---|
| Class / file | `<Name>Widget` in `app/Modules/Integrations/Elementor/Widgets/` (product-context widgets in `Widgets/ThemeBuilder/`), extends `\Elementor\Widget_Base` | `ThemeBuilder/ProductReviewSummaryWidget.php` |
| Widget name (`get_name()`) | general widgets `fluent_cart_<name>`; Theme Builder / product-context widgets `fluentcart_<name>` (no underscore in "fluentcart") — follow the folder you're adding to | `fluent_cart_product_card`, `fluentcart_product_title`, `fluentcart_product_review_summary` |
| Category | `fluent-cart` (general) or `fluent-cart-product` (only shown inside FluentCart Theme Builder documents) | |
| Icon | an `eicon-*` plus `fluent-cart-widget-icon` (the class adds the FluentCart badge via inline CSS in `ElementorIntegration.php`) | `'eicon-review fluent-cart-widget-icon'` |
| Keywords | always include `'fluent'` | |
| Text domain | `fluent-cart-elementor-blocks` | |

## Registration flow

1. `fluent-cart-elementor-blocks.php` → `boot/app.php`, which waits for core's `fluentcart_loaded` action (FluentCart core is required).
2. `app/Hooks/actions.php` → `(new ElementorIntegration())->register()`.
3. `app/Modules/Integrations/Elementor/ElementorIntegration.php::register()` returns early unless `ELEMENTOR_VERSION` is defined, then hooks:
   - `elementor/elements/categories_registered` → `registerCategories()` (the `fluent-cart` category);
   - `elementor/widgets/register` → `registerWidgets()` — a hard-coded list of `$widgets_manager->register(new XWidget())`; review widgets are inside `if (ReviewSupport::coreHasReviews())`;
   - `elementor/controls/register` → `registerControls()` (custom controls);
   - `after_setup_theme` → `registerThemeBuilderIntegration()` (needs Elementor Pro's Theme Builder; registers the FluentCart documents that supply the `fluent-cart-product` category);
   - editor/preview/front-end asset hooks (below).
4. FluentCart Pro gating is per control/render via `\FluentCart\App\App::isProActive()` (see `Traits/ReviewWidgetTrait.php`), not at registration.

**Checklist for a new widget:**

1. the widget class;
2. a `use` import and a `register()` call in `ElementorIntegration::registerWidgets()` (inside the reviews guard for review widgets);
3. if it needs the single-product sync or advanced-variation scripts, its slug in `$syncWidgets` / `$targetWidgets` in `ElementorIntegration.php`;
4. new JS → an entry in `vite.config.mjs` `inputs`, then rebuild (a missing manifest entry is fatal);
5. review widgets → the `WIDGETS` list in `resources/elementor/product-reviews-elementor.js`;
6. a new custom control → `registerControls()`.

## Rendering flow (front end)

From `ProductReviewSummaryWidget::render()`:

1. `$settings = $this->get_settings_for_display();`
2. bail out early (`renderReviewsUnavailable()`) when the module/store says so;
3. `$product = $this->getProduct($settings);` — `Traits/ProductWidgetTrait.php`: `source` = `custom` → `ProductDataSetup::getProductModel($id)`; default → core's `fluent_cart_get_current_product()` (the same resolver Gutenberg uses);
4. load core assets: `AssetLoader::loadSingleProductAssets()` (or the matching loader);
5. render through core into a buffer, e.g. `(new ProductReviewRenderer($product->ID, [...]))->renderSummarySection()`, inside the widget's own wrapper class.

## Rendering flow (editor)

- The editor preview **re-runs PHP `render()`**. No widget defines `content_template()` (only custom controls do: `Controls/ProductSelectControl.php`, `Controls/ReviewLayoutPresetControl.php`).
- Editor-only branches check `\Elementor\Plugin::$instance->editor->is_edit_mode()`: `getPreviewProduct()` falls back to the latest published product; `renderPlaceholder()` prints only in the editor; Checkout uses `Renderers/DummyCheckoutRenderer.php`.
- The preview document doesn't call `get_style_depends()`, so `enqueuePreviewStyles()` on `elementor/preview/enqueue_styles` enqueues the needed CSS directly.

## Shared code to reuse first

- `Widgets/ThemeBuilder/Traits/ProductWidgetTrait.php` — product source/picker controls, `getProduct()`, `getPreviewProduct()`, `renderPlaceholder()`, `show_in_panel()`.
- `Widgets/ThemeBuilder/Traits/ReviewWidgetTrait.php` — on top of the above: reviews editor script, layout preset control, Pro notices/labels, media options, `renderReviewsUnavailable()`.
- `Widgets/ReviewStyleControls.php` — `registerReviewStyleControls($widget, $hasViewModes, $starColorDefault)`.
- `Widgets/BadgeControls.php` — sale/sold-out badge content and style controls.
- Static `register*StyleControls($widget, $selector)` methods on existing widgets (e.g. `ProductReviewSummaryWidget::registerSummaryStyleControls`, card styles on `ProductCardWidget`) — reused by ShopApp, Carousel, RelatedProducts, ProductInfo.
- `Support/ReviewSupport.php` (`coreHasReviews`, `isModuleActive`, `isVisibleFor`, `unavailableReason`, `enqueuePresetStyles`), `Support/ReviewLayoutPresets.php`, `Support/ReviewLayoutThumbnails.php`.
- `app/Services/Badges/BadgeRenderer.php`, `BadgeState.php`.
- Custom controls in `Controls/`: `fluent_product_select`, `fluent_product_variation_select`, `fluent_review_layout_preset`.

## JS

- Source: `resources/elementor/*.js`; `resources/js/receipt-shortcode-picker.js` is copied as-is.
- Build: Vite. `npm run build` flips `app/Utils/Enqueuer/Vite.php` to production mode (`resources/vite/vite.js`), outputs to `assets/`, and writes the manifest to `assets/manifest.json` and `config/vite_config.php`. Enqueue with `Enqueue::script($handle, 'elementor/x.js', …)` (`app/Utils/Enqueuer/Enqueue.php`).
- Editor scripts: `elementor/editor/after_enqueue_scripts` → `enqueueEditorScripts()` (product/variation select, Pro-feature guard, review layout picker). Editor strings are passed with `wp_localize_script('fluent-cart-elementor-editor', 'fluentCartElementor', ['i18n' => …])`.
- Front-end scripts: `elementor/frontend/after_enqueue_scripts`, `elementor/widget/before_render_content` (conditional sync/variation scripts), and each widget's `get_script_depends()`.
- Front-end behaviour hooks into `elementorFrontend.hooks.addAction('frontend/element_ready/<widget_name>.default', …)` — see `product-reviews-elementor.js`, `product-carousel-elementor.js`.

## CSS

- Style controls generate CSS from `'selectors' => ['{{WRAPPER}} .fct-… ' => 'color: {{VALUE}};']` and group controls' `'selector'`. Shared style helpers take the selector prefix as a parameter (default e.g. `{{WRAPPER}} .fct-reviews-summary`).
- Hand-written CSS source: `resources/css/` — `elementor.css` (front end and preview), `elementor-editor.css` (panel only, e.g. the layout picker's Pro tag), `carousel-skeleton.css` (preview). Vite copies them to `assets/css/` (the only committed part of `assets/`).
- Enqueueing: editor CSS via `wp_enqueue_style` (filemtime version); preset CSS via `Enqueue::staticStyle(..., 'css/elementor.css')` in `ReviewSupport::enqueuePresetStyles()`; core CSS via each widget's `get_style_depends()` calling `AssetLoader::load*Assets()`.

## i18n

`__`/`esc_html__` with `fluent-cart-elementor-blocks`, loaded on `init` (`app/Core/Application.php`). POT: `language/fluent-cart-elementor-blocks.pot` via `npm run i18n`. JS strings via the localized `fluentCartElementor.i18n` object (no `wp_set_script_translations`).

## Tests and packaging

`npm test` runs one manual script (`tests/template-library-self-heal.php`). No PHPUnit, JS tests, lint config or CI. `npm run build:zip` = build → i18n → pack (`builds/fluent-cart-elementor-blocks.zip`). In-repo guides: `CLAUDE.md`, `refs/claude/WIDGET-REFERENCE-GUIDE.md`, `.claude/commands/scaffold-widget.md`.
