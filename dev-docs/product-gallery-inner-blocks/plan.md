# Product Gallery inner blocks — plan

Goal: split the Product Gallery block into two child blocks, **Gallery Content** (main image, video, zoom, lightbox) and **Gallery Controls** (the thumbnail strip). The model is the Buy Section split (`f2b5a877b0`, #3954). Saved pages must not change.

Checked on `fix/variant-load-state` @ `4c1f3da4dc` (2026-12-09). Find code by symbol; lines move.

---

## 1. What the Buy Section did (the pattern to copy)

| Piece | Buy Section | Where |
|---|---|---|
| Container, no lock state | Empty → the old fixed layout, the same markup. With inner blocks → the children are the layout. | `BuySectionBlockEditor::render()` |
| Wrapper that the JS binds to | `renderBuySectionWrapperStart()` / `End()` prints the container with `data-product-id`; the children render inside it | `ProductRenderer` |
| Children get the product | `renderChildren()` sets `postId`/`postType`, the `fluent-cart/buy_section` context, `$GLOBALS['post']` and `fct_product`, renders each child, then restores the globals | `BuySectionBlockEditor::renderChildren()` (private) |
| Children are section-only | `ancestor(): ['fluent-cart/buy-section']`; the child gets its product from `buySectionProduct()` (the context, or `product_id` in the editor's REST preview) | `BlockEditor::buySectionProduct()`, `BuySection/QuantityBlockEditor.php` |
| Child design controls | Core `supports` in PHP and JS; `get_block_wrapper_attributes()` on the child's **root** element | `dev-docs/buy-section-inner-blocks/conventions.md` §1 |
| Editor | `InnerBlocks templateLock={false}` + `SingleProductDataProvider`; when empty, the static preview + a hint | `BuySection/BuySectionBlockEditor.jsx` |
| Child editor preview | ServerSideRender with the section's `product_id` | `Quantity/QuantityBlockEditor.jsx` |
| Registration | `actions.php` `::register()`, `vite.config.mjs` entry, classmap entry (classmap-authoritative) | — |
| Tests | `Integration/Blocks/BuySectionInnerBlocksTest.php` | — |

## 2. Product Gallery today

- PHP `ProductGalleryBlockEditor::render()` → `ProductRenderer::renderGallery($args)`, which prints:
  - wrapper `.fct-product-gallery-wrapper.thumb-pos-{pos}` with `data-fluent-cart-product-gallery-wrapper`, `data-product-id`, `data-thumbnail-mode`, `data-scrollable-thumbs`
  - `renderGalleryThumb()`: the main image `.fct-product-gallery-thumb` + inline video players
  - `renderGalleryThumbControls($max)`: the strip `.fct-gallery-thumb-controls`
- **Coupling:** `renderGalleryThumb()` builds `$this->images`, the default image and the video default. `renderGalleryThumbControls()` reads them. The strip cannot render without the image method running first.
- **Settings (attributes):** `query_type`, `product_id`, `inside_product_info`, `enableImageZoom`, `thumbPosition` (bottom/top/left/right), `scrollableThumbs`, `maxThumbnails`.
- **Bug found (pre-existing):** `enableImageZoom` is dead. PHP reads it into `$enableImageZoom` and never uses it. `ImageGallery.js` gets zoom only from the global setting (`fluentcart_single_product_vars.enable_image_zoom`) and the modal flag. Turning the checkbox off does nothing.
- **JS** `ImageGallery.js`: one instance per `[data-fluent-cart-product-gallery-wrapper]`. It finds the image, the strip and the see-more button with `querySelector` **inside the container** (any depth). It listens to `fluentCartSingleProductVariationChanged` / `fluentCartAdvVariationImageChanged`, filtered by `data-product-id`. Scrollable thumbs read `data-scrollable-thumbs` and the `thumb-pos-*` class **from the container**.
- **CSS** `single-product.scss` "gallery": `thumb-pos-*` sets flex on the wrapper and styles `.fct-product-gallery-thumb` / `.fct-gallery-thumb-controls` as its **direct flex items**.
- **Other callers of `renderGallery()`:** the single-product template (`ProductRenderer::render()`) and Bricks `Elements/ProductGallery.php`. The Elementor/Divi add-ons call it too. None of them change.
- JS registration has `parent: ['fluent-cart/product-info']`.

## 3. Plan

### 3.1 Renderer (`ProductRenderer`)

1. Move the data part of `renderGalleryThumb()` (building `$this->images`, the default image url/alt, the video default) into `prepareGallery()`. Make it idempotent (a flag) and call it at the top of `renderGalleryThumb()` and `renderGalleryThumbControls()`. Output stays byte-identical.
2. Split `renderGallery()` into `renderGalleryWrapperStart($atts)` / `renderGalleryWrapperEnd()`. `renderGallery()` calls start → thumb → controls → end, so its callers stay unchanged. Keep the `image` render gate in the start method and `renderGallery()`.
3. `renderGalleryThumb($wrapperAttributes = '')` and `renderGalleryThumbControls($max, $wrapperAttributes = '')`: the block wrapper attributes go on the **root** element (`.fct-product-gallery-thumb` / `.fct-gallery-thumb-controls`), so the root stays a direct flex item and the `thumb-pos-*` CSS still works.

### 3.2 Parent: Product Gallery (`ProductGalleryBlockEditor`)

- Same product resolution as today.
- Empty → `renderGallery()` with its current attributes. **Saved pages unchanged.**
- With inner blocks → `renderGalleryWrapperStart()`, the children, `renderGalleryWrapperEnd()`. The wrapper gets **no** `thumb-pos-*` class and no flex layout: the children are the layout (decision §4).
- Reuse the Buy Section's child rendering: move `BuySectionBlockEditor::renderChildren()` up to `BlockEditor` as `protected renderChildren($product, $block, $contextKey)`. The Buy Section passes `BUY_SECTION_CONTEXT`; the gallery passes a new `PRODUCT_GALLERY_CONTEXT = 'fluent-cart/product_gallery'`. Generalize `buySectionProduct()` to take the context key (or add `galleryProduct()` that calls the same code).
- `skipInnerBlocks(): true`, `useContext()` adds the gallery key.
- Fix `enableImageZoom`: print `data-enable-zoom="yes|no"` on the wrapper; `ImageGallery.init()` reads it (`enableZoom && attr !== 'no'`).

### 3.3 Children

| Block | Name | Behaviour settings | Style settings | Renders |
|---|---|---|---|---|
| Gallery Content | `fluent-cart/gallery-content` | `enableImageZoom` (moved from the parent) | `border_radius`, `border_color`, `border_width`, `bg_color`; core supports: spacing, shadow | `renderGalleryThumb($wrapperAttributes)` |
| Gallery Controls | `fluent-cart/gallery-controls` | `orientation` (horizontal / vertical, new), `scrollableThumbs`, `maxThumbnails` (moved from the parent) | `thumb_size`, `gap`, `border_radius`, `border_color`, `active_border_color`; core supports: spacing | `renderGalleryThumbControls($max, $wrapperAttributes)` |

**Why custom style attributes, not core `border` supports:** core supports style only the block's root. The look lives on inner elements: the `<img>` inside the image box and **each** thumbnail button. The CSS already reads variables for these:

| Variable | Used by (`single-product.scss`, "gallery") |
|---|---|
| `--fct-container-radius` | image box, the `<img>` (`calc(... - 1px)`), each thumbnail button |
| `--fct-single-product-border-color` | thumbnail button border, hover |
| `--fct-single-product-active-border-color` | active thumbnail border, focus outline |

So each child prints these variables in a `style` on its root, and they cascade to the inner elements. No new selectors for radius or colours. Add new variables only where none exists yet: thumb size (the button is a fixed `w-[92px] h-[92px]`), strip gap (`gap-3.5`), image border width and background. The fallback is today's value, so an empty setting changes nothing.

- PHP sanitizes like `QuantityBlockEditor::render()` does: colours with `sanitize_hex_color()` or a `var(--wp--preset--color--*)` match (the same rule as `RenderHelper::partStyleVars()`), sizes with the `^\d*\.?\d+(px|em|rem|%)$` regex. Put the radius/size check in one small `RenderHelper` method that Quantity also uses, instead of a third copy.
- JS inspector: colours with `ColorPickerField` (the precedent in `PricingTable/InspectorSettings.jsx`), sizes with `UnitControl`. Keep the same `supports` object in PHP and JS.
- The ServerSideRender preview shows the styles, because it is the storefront markup.

- **Orientation replaces position.** The strip can sit anywhere in the gallery (above, below, in a side column, under a heading), so the strip only decides its own direction. `vertical` adds `is-vertical` to `.fct-gallery-thumb-controls`; move the column rules out of `.thumb-pos-left/right .fct-gallery-thumb-controls` into `.fct-gallery-thumb-controls.is-vertical` and keep the old selectors pointing at the same rules for the default layout. The strip's base margin (`mt-3.5` from `thumb-pos-bottom`) does not apply inside a custom layout; spacing comes from the block's margin support.
- Both: `ancestor: ['fluent-cart/product-gallery']`, `product_id` attribute for the editor's REST preview (like Quantity), ServerSideRender preview, `public/single-product/single-product.scss` as the editor style.
- `scrollableThumbs` moves from the container to the strip: print `data-scrollable-thumbs` on `.fct-gallery-thumb-controls`. JS reads it from the strip first, then the container. The CSS selector `.fct-product-gallery-wrapper[data-scrollable-thumbs="yes"]` gets a strip-level twin.
- Zoom per Image block: the child prints `data-enable-zoom` on its root, and JS reads it from the image root first, then the container.

### 3.4 Settings migration (the existing settings)

- **Saved blocks** have no inner blocks, so they render the old way with their saved attributes. Nothing to migrate on the server.
- **Editor, adding the first child:** insert a template built from the parent's saved settings, so the look does not change. `enableImageZoom`, `scrollableThumbs` and `maxThumbnails` are copied into the children. `thumbPosition` becomes block order and layout:
  - `bottom` → `[gallery-content, gallery-controls]`
  - `top` → `[gallery-controls, gallery-content]`
  - `left` / `right` → a `core/group` with flex row layout holding a vertical `gallery-controls` and `gallery-content`, strip first for `left`, last for `right`.
- **Once it has inner blocks, the parent's settings are hidden** (decision, 2026-12-09, user). `ProductGallery/Components/InspectorSettings.jsx` gets an `hasInnerBlocks` prop (from `getBlockCount(clientId) > 0`, like the Buy Section's `isEmpty`) and renders only the **Product** panel (query type + product picker). The children have no product source of their own, so this panel must stay. Zoom and the whole "Thumbnail Settings" panel are hidden; their controls live on the children. When the last child is removed, the parent shows all its settings again (as today).
- The hidden attributes keep their saved values. They are used again only if the gallery becomes empty.
- Builders (Bricks/Elementor/Divi) keep the flat settings. No change.

### 3.5 JS (`ImageGallery.js`)

- Binding stays per container, so it works unchanged when the children sit inside it.
- Guard each path for **Content only** or **Controls only**: `#imgContainer` null (zoom, lightbox, scrollable height sync, variation src swap), `#thumbnailControlsWrapper` null. Most paths already use `?.`; check every one.
- `#initScrollableThumbs()` reads "vertical" from the strip (`is-vertical`) or the old `thumb-pos-left/right` container class. The height sync to the main image runs only when the gallery has an image; otherwise the strip keeps its CSS max height.
- No change to the events or the product-id filter.

### 3.6 Editor JSX

- `ProductGallery/ProductGalleryBlockEditor.jsx`: copy the Buy Section shape. Wrap `InnerBlocks` (no `allowedBlocks`, `templateLock={false}`, `ButtonBlockAppender`) in `SingleProductDataProvider`. When empty: today's preview + a hint ("Add blocks to build your own layout. Leave it empty to show the default layout."). `save: () => <InnerBlocks.Content/>`.
- **Back-compat:** today `save` returns `null`. Saved content is `<!-- wp:fluent-cart/product-gallery {...} /-->`, which still parses with no inner blocks, so there is no block validation error (the same as the Buy Section change). Check this in the browser on a saved page.
- New `GalleryContent/` and `GalleryControls/` folders: `*BlockEditor.jsx` + `Components/InspectorSettings.jsx`, copied from `Quantity/`. Move the zoom, scrollable and max-thumbnails controls out of the parent's `InspectorSettings.jsx` into them.
- New strings → `block-editor-translation.php` / `TransStrings::blockStrings()`.

### 3.7 Registration

PHP classes, in a folder like `BuySection/`: `app/Hooks/Handlers/BlockEditors/ProductGallery/GalleryContentBlockEditor.php` (`$editorName = 'gallery-content'`) and `GalleryControlsBlockEditor.php` (`$editorName = 'gallery-controls'`). JS: `resources/admin/BlockEditor/GalleryContent/GalleryContentBlockEditor.jsx`, `GalleryControls/GalleryControlsBlockEditor.jsx`.

`app/Hooks/actions.php` (2× `::register()`), `vite.config.mjs` (2 entries), `vendor/composer/autoload_classmap.php` + `autoload_static.php` (2 classes), `dev/shipped-assets.txt` if the gate asks for it.

### 3.8 Tests

- `tests/codeception/Integration/Blocks/ProductGalleryInnerBlocksTest.php` (model: `BuySectionInnerBlocksTest`):
  1. Empty gallery output === `renderGallery()` output with the same args (saved pages unchanged).
  2. Content + Controls children → one wrapper with `data-product-id`, one image root, one strip, in the order saved.
  3. `maxThumbnails` on the Controls child limits the strip and shows see-more.
  4. Controls only (no Content child) renders the strip without a PHP notice (the `prepareGallery()` coupling).
  5. `enableImageZoom = no` prints `data-enable-zoom="no"`.
  6. A child outside a gallery renders nothing on the storefront.
  7. Style settings: a valid radius/colour prints its variable on the child root; an invalid one (`red;}body{`, `10`) prints nothing.
- `tests/js/`: `ImageGallery` init with only the image, and with only the strip — no throw.
- `npm test -- wp-cli` must exit 0. No routes change, so no manifest change.

### 3.9 Manual QA (wp.test)

Gallery Content and Gallery Controls in separate core Columns (and in a Grid): thumbnail click, variant switch and vertical scrollable height sync all work; saved page with the old gallery (all 4 thumb positions) looks the same; unlock → same look; variant switch swaps the image in a split gallery; video thumb; lightbox; zoom on/off; scrollable left/right height sync; gallery inside Product Info and inside a product carousel; quick-view modal.

## 4. Open questions (decide before building)

**Decided (2026-12-09, user):** the controls are detached so the user can put them where they want. With inner blocks the parent has **no position setting**; its settings, position included, are hidden (only Product stays). So:
- **Q1 → any block at any depth**, like the Buy Section (core Columns/Group included). The image and the strip need not be siblings.
  Main case: a core Columns (or Grid / Group) inside the Product Gallery, with **Gallery Content** in one column and **Gallery Controls** in another. Both stay inside the gallery wrapper, so `ImageGallery.js` binds them as one gallery.
- **Q2 → no position.** Placement is block order and layout; the strip has only its own Orientation.
- **Multiples allowed (2026-12-09, user — replaces "one of each"):** WordPress has no per-parent duplicate prevention, so there is none. A gallery may hold several Gallery Content and several Gallery Controls. Every Controls drives **every** Content in the same gallery: a thumbnail click, a variant change or an advanced-variation image change updates all Content blocks, and every Controls strip shows the same active thumbnail. No editor notice, no inserter filter, no storefront first-only rule.

Still open:
- **Q3 — Insert a template on unlock** (copied settings, §3.4) or start empty like the Buy Section? Recommended: template, because otherwise the moved settings are lost.
- **Q4 — Builders (Bricks/Elementor/Divi):** leave them flat (recommended), or plan a parity follow-up.
- **Q5 — Should the parent also accept the Gallery Content/Controls blocks outside Product Info?** Today JS registration has `parent: ['fluent-cart/product-info']`, but the inspector still shows a custom-product picker for the standalone case. Unclear which is intended.

## 5. Suggested PR slices (vertical)

1. Renderer refactor (`prepareGallery`, wrapper start/end, wrapper attributes on roots) + the `enableImageZoom` fix + test 1/5. No visible change except zoom now obeys the checkbox.
2. Parent accepts inner blocks + both children + JS guards + template on unlock + tests 2–4, 6.
