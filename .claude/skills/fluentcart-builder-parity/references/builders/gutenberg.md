# Gutenberg (FluentCart core) anatomy

The source every port reads from. Paths are relative to the `fluent-cart` plugin root. Checked against `develop` on 2026-10-07 — reopen the files before relying on a detail.

## Naming

| Thing | Pattern | Example |
|---|---|---|
| Block name | `fluent-cart/<editorName>` — the prefix is `config/app.php` → `'slug' => 'fluent-cart'` | `fluent-cart/product-rating` |
| PHP class | `<Name>BlockEditor` in `app/Hooks/Handlers/BlockEditors/` (a subfolder for families with inner blocks, e.g. `ProductReviewList/`, `ShopApp/`) | `ProductRatingBlockEditor` |
| Editor name | `protected static string $editorName = '<kebab-name>';` | `'product-rating'` |
| Editor JS | `resources/admin/BlockEditor/<Name>/<Name>BlockEditor.jsx` | `ProductRating/ProductRatingBlockEditor.jsx` |
| Editor styles | `resources/admin/BlockEditor/<Name>/style/*.scss` | `product-rating-block-editor.scss` |
| Localized data | `window.fluent_cart_<editor_name>_data` (`CanEnqueue::getLocalizationKey()` → `generateEnqueueSlug() . '_data'`) | `fluent_cart_product_rating_data` |
| Category | `fluent-cart` | |
| Text domain | `fluent-cart` | |

## Registration flow

1. `app/Hooks/actions.php` calls `<Class>::register()` for each block (e.g. `ShopAppBlockEditor::register();`). **A new block must be added here.**
2. `BlockEditor::register()` (`app/Hooks/Handlers/BlockEditors/BlockEditor.php`) hooks `init()` on WordPress `init`.
3. `init()` hooks the editor assets (`enqueue_block_editor_assets`, plus `enqueue_block_assets` so styles also load inside the WP 6.3+ editor iframe), then calls `register_block_type('fluent-cart/<editorName>', …)` with:
   - `api_version` 3, `category` `fluent-cart`;
   - `render_callback` → `render_block()` → your `render(array $attributes, $block)`;
   - `attributes` from `blockAttributes()`, `supports` from `supports()`;
   - `provides_context` / `uses_context` from `provideContext()` / `useContext()`;
   - `ancestor` from `ancestor()` (restricts where a child block may be inserted);
   - `skip_inner_blocks` when `skipInnerBlocks()` is true.
4. The JSX registers the client side with `registerBlockType(blockEditorData.slug + '/' + blockEditorData.name, {…})`, reading title, description and flags from the localized data, so PHP stays the single source for the name.

Per-block hooks to override: `getScripts()` (Vite source path + `wp-*` dependencies), `getStyles()`, `localizeData()`, `blockAttributes()`, `supports()`, `provideContext()`, `useContext()`, `ancestor()`, `skipInnerBlocks()`, `render()`.

## Rendering flow (front end)

`render()` typically:

1. returns `''` when the feature's module is off (`ModuleSettings::isActive('reviews')`) or a store setting turns it off (e.g. `StoreSettings` → `show_rating_in_shop` / `show_rating_in_relevant`, chosen by context);
2. resolves the product (explicit attribute, else the current product / block context);
3. builds wrapper attributes with `get_block_wrapper_attributes(['class' => …])` so block supports (colour, spacing, typography) apply;
4. calls the **core renderer** and buffers its output — e.g. `(new ProductCardRender($product))->renderStarRatingBlock($wrapper, $attributes, $block)`; review blocks use `ProductReviewRenderer` / `ReviewListRenderer`.

Builders must call the same renderer with the same option shape — see `../fluentcart-contracts.md`.

## Context and nesting

Parent blocks pass data down with `provideContext()` (keys like `fluent-cart/related_product_ids`); children read it with `useContext()` and limit placement with `ancestor()`. Inner-block families (Product Review List → Review Item → field blocks) restrict children with `allowedBlocks` in the JSX. See `../parent-child-support.md` for how each builder maps this.

## JS

- Source: `resources/admin/BlockEditor/` (React/JSX via `wp.blocks`, `wp.blockEditor`, `wp.components`). Shared editor pieces: `resources/admin/BlockEditor/Components/` and `resources/admin/BlockEditor/Icons.jsx` (e.g. `ReviewStar`).
- Build: Vite. `Vite::enqueueScript()` / `Vite::enqueueStyle()` resolve the source path to the built asset (or the dev server when `Vite::underDevelopment()`); `ReactSupport.js` is added in dev only.
- Front-end JS for blocks is loaded by `app/Modules/Templating/AssetLoader.php` (e.g. `loadSingleProductAssets()`, `loadProductCardAssets()`, `loadReviewSubmissionFormAssets()`), not by the block editor class. Builder adapters should call these loaders rather than enqueue core files themselves.

## CSS

- Editor-only styles: each block's `getStyles()` plus the shared `admin/BlockEditor/Components/style/fct-global-block-editor.scss`.
- Front-end styles live under `resources/public/` (e.g. `single-product/reviews.scss`, `product-card/style/product-card.scss`) and are loaded through `AssetLoader`. Core uses CSS custom properties (e.g. `--fct-review-star-color`) and, in places, ancestor-qualified rules or `!important` — builder style controls must match that specificity (see `../fluentcart-contracts.md`).
- Block supports (colour, spacing, typography) reach the markup through `get_block_wrapper_attributes()`.

## i18n

PHP strings use the `fluent-cart` text domain. Editor JS strings come from `TransStrings::blockStrings()`, localized as `fluent_cart_block_translation` alongside each block's data.
