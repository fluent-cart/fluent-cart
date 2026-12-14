# Divi 5 addon anatomy

`fluent-cart-divi-modules` (Divi 5 only — don't mix Divi 4 APIs). Paths are relative to that plugin root unless noted. Checked against `develop` on 2026-10-07 — reopen the files before relying on a detail. `dev-docs/developer-guide.md` is partly outdated (flat editor files, `__fc*UpdateSetting` globals); current modules use folder entries and `common/settings-store.js`.

## Naming

The rule is written in `app/Modules/BaseModule.php` (class docblock).

| Thing | Pattern | Example (Product Rating) |
|---|---|---|
| `SLUG` = module.json `name` | `fluent-cart-divi/<slug>` — never `fluent-cart/…`, which collides with core's Gutenberg blocks | `fluent-cart-divi/product-rating` |
| PHP folder / class | `app/Modules/<Pascal>/<Pascal>Module.php`, extends `BaseModule` | `ProductRating/ProductRatingModule.php` |
| JS folder | `resources/js/<slug>/` | `product-rating/` |
| `CSS_CLASS` (wrapper, canvas + front end) | `fluent-cart-divi-<slug>` | `fluent-cart-divi-product-rating` |
| `SETTINGS_ATTR` | `<camel>Settings` | `productRatingSettings` |
| Content group slug | `<camel>SettingsContent` | `productRatingSettingsContent` |
| Design attribute / group | `<part>` / `design<Part>` | `ratingStars` / `designRatingStars` |
| module.json class names | `moduleClassName` `fluent_cart_divi_<snake>_module`, `moduleOrderClassName` `fluent_cart_divi_<snake>` | |
| Picker | `folder: "fluentcart-modules"`, `category: "module"`, title `FluentCart <Name>`, `moduleIcon` `fluent-cart/<slug>` | |
| Text domain | `fluent-cart-divi-modules` (Domain Path `/language`) | |

## Registration flow

**PHP**

1. `fluent-cart-divi-modules.php` → `boot/app.php`; on core's `fluentcart_loaded` it continues only if the active theme is Divi and core meets the minimum version, then boots `app/Core/Application.php` (loads `app/Hooks/actions.php`, registers REST routes on `rest_api_init`).
2. `app/Hooks/actions.php` → `(new DiviIntegration())->register()`.
3. `app/DiviIntegration.php::register()` hooks:
   - `divi_module_library_modules_dependency_tree` → `registerModules()` — adds every module from `getModules()`, a list passed through `apply_filters('fluent_cart_divi/modules', […])`;
   - `divi_visual_builder_assets_before_enqueue_app_window_scripts` → `enqueueEditorScripts()` (canvas iframe);
   - `divi_visual_builder_assets_before_enqueue_styles` → `enqueueEditorStyles()` (top window, sidebar CSS);
   - `divi_visual_builder_assets_before_enqueue_scripts` → module icons and search alias;
   - `render_block_data` → `ensureParsedBlockDefaults()` (allowlist built from each module's `SLUG`);
   - `fluent_cart_divi/head_preload_styles` → `addModuleHeadPreloadStyles()` (from each module's `headPreloadStyle()`).
4. `BaseModule::load()` reads `module.json`, translates it (`translateMetadata()`), sets `render_callback = [static::class, 'render_callback']`, and calls Divi's `ModuleRegistration::register_module()`.

**JS** — `resources/js/<slug>/index.jsx`: `registerModule(metadata, { renderers: { edit: EditRenderer, styles: stylesComponent }, defaultAttrs: buildDefaultAttrs() })`, retried (up to 50 × 100 ms) while Divi's `addModule` isn't ready, then `initSidebar()`.

**Checklist for a new module:**

1. `app/Modules/<Name>/<Name>Module.php` — constants `SLUG`, `CSS_CLASS`, `SETTINGS_ATTR`; `translateMetadata()`; static `render_callback()`; `$styleAttrs`; optional `editorPayload()`, `headPreloadStyle()`.
2. `app/Modules/<Name>/module.json` and `module-default-render-attributes.json` (keyed by the settings attribute).
3. `app/DiviIntegration.php`: `use` import; entry in `getModules()`; a `Vite::enqueueScript('fluent-cart-divi-<slug>-editor', 'js/<slug>/index.jsx', ['divi-module-library', 'divi-module'], …)` in `enqueueEditorScripts()`; if needed, its `editorPayload()` merged into `window.fluentCartDivi` and a `*PreviewUrl` key.
4. `vite.config.mjs` `inputs`: `'<slug>-editor': 'resources/js/<slug>/index.jsx'` (entries are listed by hand).
5. JS: `index.jsx`, `config.js` (`MODULE_SLUG`, `SETTINGS_ATTR`, `GROUP_SLUG`, `DESIGN_PARTS`), `metadata.js`, `EditRenderer.jsx`, `sidebar/panel.js`, `sidebar/fields.js`.
6. Icon: `resources/js/icon-paths.js` and `ICON_MAP` in `resources/js/module-icons.jsx`. (Search alias needs nothing — it matches the `fluent-cart-divi/` prefix.)
7. Preview endpoint if needed: controller in `app/Http/Controllers/`, route in `app/Http/Routes/api.php`.
8. Every editor `t('…')` string in `app/Support/EditorStrings.php`.
9. Tests: `tests/<slug>-module.php` added to `test:php:options` in `package.json` (`render-smoke.php` discovers modules by globbing `app/Modules/*/module.json`).
10. Review family: fields in `app/Support/ProductReviewFields.php`.

## Rendering flow (front end)

`<Name>Module::render_callback()` (see `ProductRatingModule`):

1. gate check (e.g. `ProductReviewSupport::ratingUnavailableReason()`);
2. read settings with `getSettingValue($attrs, $key)` → `<SETTINGS_ATTR>.decoration.<key>.desktop.value`;
3. resolve the product with `BuilderContext::resolveProduct(QUERY_DEFAULT|QUERY_CUSTOM, $id)` (filterable via `fluent_cart_divi/resolved_product`; default mode uses `fluent_cart_get_current_product()`, which `ThemeBuilderContext` feeds inside Theme Builder templates);
4. call the core renderer inside an output buffer (e.g. `ProductCardRender::renderStarRatingBlock()`);
5. wrap with `wrapModuleRender()` → Divi `Module::render()`; errors use `renderPlaceholder()` (shown to editors only).

**Front-end CSS** comes from module.json `styleProps` via `BaseModule::module_styles()`, which styles every attribute named in `static::$styleAttrs`. **A Design group missing from `$styleAttrs` styles the canvas but not the live page.**

## Rendering flow (canvas)

- `EditRenderer.jsx` returns a `ModuleContainer` with `stylesComponent`, a `classnamesFunction` adding `CSS_CLASS`, `props.elements.styleComponents({ attrName: 'module' })`, and the preview body.
- `stylesComponent` loops `DESIGN_PARTS` and renders `window.divi.module.{FontStyle, SpacingStyle, LayoutStyle, …}` inside a `StyleContainer`.
- `metadata.js` must build Design attributes/groups from the **same** `DESIGN_PARTS`, and module.json must mirror it (`tests/js/review-design-styles.mjs` checks the review modules).
- Data reaches the canvas through `window.fluentCartDivi` (REST URL, nonce, `*PreviewUrl` keys, `currentPostId`, flags, `i18n`, each module's `editorPayload()`), attached with `Vite::with()` in `DiviIntegration`, and through REST preview endpoints under core's namespace with a `divi/` prefix guarded by `EditorPolicy` — e.g. `divi/product-rating/preview` (figures) and the shared `divi/product-reviews/preview` (HTML, keyed by module slug). Fetchers: `rating-preview.js`, `common/review-preview.js` (debounced, abortable, cached).
- **Sidebar:** Divi doesn't build settings panels for third-party modules, so `sidebar/panel.js` injects DOM into the top window with `createSidebarObserver({ moduleSlug, containerId, containerClass: 'fc-divi-sidebar fc-sidebar-panel', render })` and writes through `updateSetting` / `getSetting`.

## Shared code to reuse first

`resources/js/common/`:

- `runtime.js` — `React` (from `window.vendor.React`), `createElement`, `ModuleContainer`, `t()`.
- `settings-store.js` — `activePanel`, `updateSetting`, `getSetting`.
- `sidebar-observer.js`, `sidebar-fields.js` (`makeSection`, `buildCatalogField`), `button-sidebar-fields.js`, `carousel-sidebar-fields.js`.
- `product-modal.js` (product picker), `review-stars.js` (`starSpans()`), `review-preview.js`, `review-visibility.js`, `review-slider-behavior.js`, `product-review-layout-picker.js` + `product-review-thumbs.js`.
- `resources/js/badge-controls.js`.

`app/Support/`: `BuilderContext.php`, `ThemeBuilderContext.php`, `EditorStrings.php`, `FrontendSupport.php`, `ProductReviewFields.php`, `ProductReviewOptions.php`, `ProductReviewLayouts.php`, `ProductReviewSupport.php`. Trait `app/Modules/PreloadsButtonStyle.php`.

## JS

- Build: Vite (`npm run dev` / `npm run build`; dev server port 4231). Both first run `resources/vite/vite.js`, which flips `app/Utils/Enqueuer/Vite.php` `$env` between `DEVELOPMENT_MODE` and `PRODUCTION_MODE` — **don't commit it in development mode**.
- Entries are listed by hand in `vite.config.mjs`; output `assets/<name>.js`, shared chunks `assets/chunks/`. `moveManifestPlugin` moves the manifest to `assets/manifest.json` and writes `config/vite_config.php`. In production an asset missing from the manifest is skipped silently.
- JSX compiles to the local `createElement` (`esbuild.jsxFactory: 'createElement'`, `jsxFragment: 'Fragment'`) — no React is bundled; Divi's vendored React is used. Every `.jsx` file must import `createElement` from `common/runtime` (checked by `tests/template-lint.php`).
- Scripts load as `type="module"`. Canvas (app window): editor bundles. Top window: sidebar CSS, icons, search alias. The addon ships no front-end JS; front-end behaviour comes from core's assets.

## CSS

- **Design controls:** module.json `styleProps` selectors `{{selector}} .class` (spacing usually `important: true`). A top-level comma scopes only the first clause — use `{{selector}} :where(.a, .b)` (see `../fluentcart-contracts.md` on `:where()` specificity).
- **Canvas-only CSS:** `resources/css/canvas-preview.css` (app window) — re-declarations for things core's editor CSS doesn't cover, scoped per wrapper class; shared preview states (`fc-divi-preview-card/-loading/-error/-note`) are global.
- **Sidebar CSS:** `resources/css/shop-app-sidebar.css` — compiled Tailwind for every injected sidebar despite its name; `tailwind.config.js` sets `important: '.fc-divi-sidebar'` with preflight off. Its `content` glob is `./resources/js/**/*.js` only, so Tailwind classes used **only** in `.jsx` files are not generated.
- **Front-end CSS:** `resources/public/*` (`button.css`, `reviews.css`, `shop-app.css`, `store-logo.css`, `frontend.css`), enqueued during render via `BaseModule::enqueueStyle()`; declare `headPreloadStyle()` to get a stylesheet into `<head>` instead of the footer.

## i18n

PHP: `__('…', 'fluent-cart-divi-modules')`; module.json labels are translated in `translateMetadata()`. Editor JS: `t('English')` looks up `EditorStrings::all()` (localized as `fluentCartDivi.i18n`) — the key must be the exact English string or it silently stays English. `DESIGN_PARTS` labels are plain strings by convention. POT: `language/fluent-cart-divi-modules.pot`.

## Tests and CI

- `npm test` = `test:php` (`template-lint.php`, then `wp eval-file` suites incl. `render-smoke.php`) + `test:js` (esbuild-bundled real modules with stubbed `window.vendor.React` / `window.divi`, `node:assert`). PHP test style: an `ABSPATH` guard, SKIP when core is missing, a `$check($cond, $label)` closure with counters.
- Live PHP suites load the plugin from `wp-content/plugins/`, not a worktree — see `../browser-verification.md`.
- CI (`.github/workflows/ci.yml`) runs `php -l` (PHP 7.4/8.0/8.3), the static template lint and a build check — but only on `development`/`master`, not `develop`, and never the live or JS suites. Run `npm test` locally.
- In-repo guides: `dev-docs/developer-guide.md`, `dev-docs/setup-and-module-walkthrough.md`, `.claude/skills/divi5-module-development.md`, `.claude/commands/scaffold-module.md`.
