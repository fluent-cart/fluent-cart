# Product Card Layouts — Developer Reference

> **Last updated:** 2026-11-05
> **Status:** The layouts (#3339) and the shortcode support are on `develop`. Masonry, the Masonry Grid and the one-row footer are in PR #3503. Not released.

A Product Card can be built from child blocks and take one of five layouts. Block themes get them through the blocks. Classic themes get them through the `[fluent_cart_products card_layout="…"]` shortcode ([products-shortcode.md](products-shortcode.md)).

---

## Layouts

| Key (`card_layout`) | Label | What it looks like | Best for |
|---|---|---|---|
| `classic` | Classic | Image (with the Sale and Sold-out badges), title, rating, price, options and a full-width button; Quick View on the image on hover. | Any theme; the safe default |
| `compact` | Compact | Segmented options; price and button side by side in one footer row; Quick View on the image on hover. | Large catalogues, 4+ column grids |
| `masonry` | Masonry | The Compact card in a staggered grid: each picture keeps its own height. See [Masonry grid](#masonry-grid). | Image-led catalogues with photos of mixed shapes |
| `floating` | Floating | A raised details panel that overlaps a tall product image. | Image-led stores, featured products |
| `framed` | Framed | Details and a full-width button in an inset tile below the image; Quick View beside the button. | Variable products with several options |

The key, the label and the CSS class read the same: `card_layout="compact"` gives `.fct-card-layout--compact`. `classic` is flat (no groups) and gives `.fct-product-card-template` instead.

---

## Two kinds of Product Card

The `fluent-cart/product-card` block has two render paths, chosen by `template_version`.

| `template_version` | Name | Rendering | Who has it |
|---|---|---|---|
| `0` (or missing) | Leaf card | One block, rendered by `ProductCardRender::render()`. No child blocks. | Every card saved before the layouts |
| `1` | Template card | The card renders its child blocks for the product (`ProductCardBlockEditor::renderTemplate()`), inside a layout wrapper. | Cards added from the inserter after this change |

- The inserter's default variation sets `template_version: 1` (`NEW_CARD_ATTRIBUTES` in `resources/admin/BlockEditor/ProductCard/productCardDefaults.js`). Saved leaf cards keep `template_version` missing, so they still render as before.
- A leaf card in the editor shows a notice with a **Switch** button. It converts the card to a Classic template card (`convertToTemplateCard()`), keeping its product, price format and width. Undo switches back.
- New Products blocks use Product Loop > Product Card (v1). Saved Products blocks with the old loop children (title, image, price, buttons directly in the loop) are not changed.

### Where a template card renders

| Parent | Context it reads |
|---|---|
| Product Loop (`fluent-cart/shopapp-product-loop`, Products block) | `fluent-cart/product-card-loop`, `postId`, `postType` |
| Product Carousel loop | Same |
| Related Products (`fluent-cart/product-template`) | Same, plus `fluent-cart/related_product_ids` |
| Standalone (no loop) | Its own `query_type` / `product_id`; width from `card_width` (216–1000px or `100%`) |
| `[fluent_cart_products card_layout="…"]` | Same context as a Product Loop, set by `ProductCardRender::renderLayoutCard()` |
| `[fluent_cart_related_products card_layout="…" price_format="…" masonry="yes"]` | Same, plus `fluent-cart/related_product_ids`, so the rating follows `show_rating_in_relevant` as the standard related card does. `ProductCardRender::renderLayoutCard()` adds it for cards with `rating_context: 'relevant'`. Page builders use the shortcode for Related Products. An unknown layout keeps the standard card |
| Classic theme product archive (`TemplateActions::renderProductArchive()`) and the single product's Related Products list (`filterSingleProductContent()`) | Standard card unless a site returns a layout key from the filter `fluent_cart/product_archive/card_layout` (context array: `term`, the archive's `WP_Term`), or `fluent_cart/single_product_page/related_card_layout` (context array: `product_id`). Unknown keys keep the standard card. The related filter is also the default of `[fluent_cart_related_products]` when it names no `card_layout`, so the plugin's default block theme product template (which uses that shortcode) follows it. The Related Products block and the Elementor, Bricks and Divi related elements keep their own settings and do not read it. A non-string return keeps the standard card |

In a loop the card ignores its own product settings and renders the loop's product. `renderTemplate()` saves and restores the post globals (`post`, `fct_product`, …), so a card on a single product page shows the loop's product, not the page's.

---

## Where the layouts are defined

**One source:** `app/Services/Renderer/ProductCardLayoutPresets.php`.

`ProductCardLayoutPresets::all()` returns, per key:

| Field | Meaning |
|---|---|
| `label`, `description`, `best_for` | Shown in the editor's Layout panel |
| `template` | The block tree, as `[blockName, attributes, children]` nodes (the Gutenberg template format) |
| `attributes` | Block settings the layout's look depends on. When switching layouts they override what the merchant kept. Example: Framed puts Quick View beside the button. |
| `products` | Optional settings for the parent Products block (the grid the layout is designed for: `view_mode: grid`, `product_box_grid_size: 3`) |

The grouped layouts (`compact`, `floating`, `framed`) are one outer `core/group` with the class `fct-card-layout fct-card-layout--{key}`, around these groups:

```
fct-card-layout-media     image (sale badge, sold-out badge, wishlist) [+ Quick View on image]
fct-card-layout-details
  fct-card-layout-meta    categories (core/post-terms), rating
  title
  swatches
  fct-card-layout-footer  price, buttons [+ Quick View beside button]
```

A template card stores only the outer group's **children**; the card's own wrapper carries the layout class.

The presets reach the editor as `card_presets` in two localized objects: `fluent_cart_product_card_data` (Product Card block) and `fluent_cart_products_inner_blocks` (Products block).

### `ProductCardLayoutPresets::cardBlock($key)`

Returns the layout's Product Card block as a parsed block (`parse_blocks()` shape), or `null` for an unknown key. Server-side renderers use it to render a layout without saved content (the shortcode does).

- It writes the template as block markup with `get_comment_delimited_block_content()` (WordPress core, 5.3.1+), then parses it with `parse_blocks()`. Core then builds `innerContent`, including a `core/group`'s wrapper `<div>` and the `null` child placeholders.
- Blocks that are not registered are left out (the wishlist button when Fluent Cart Wishlist is inactive), as the editor does.
- The result is cached per key for the request.

---

## Editor

| File | Role |
|---|---|
| `resources/admin/BlockEditor/ShopApp/InnerBlocks/ProductCardLayoutPresets.js` | `cardPresets()`, `detectCardPreset()`, `applyCardPreset()` |
| `resources/admin/BlockEditor/ShopApp/InnerBlocks/Components/CardLayoutSettings.jsx` | The **Layout** panel in the Product Card inspector |
| `resources/admin/BlockEditor/ProductCard/ProductCardTemplate.jsx` | Template card editor: inner blocks, layout wrapper class |
| `resources/admin/BlockEditor/ProductCard/LegacyProductCard.jsx` | Leaf card editor and the Switch notice |

- **Layout panel:** one tile per layout (thumbnail + label), the selected layout's description and "Best for", and help text. Only the Product Card inspector has it; the Product Loop does not.
- **Detecting the layout:** `detectCardPreset()` compares the card's child blocks with each template by block name and group class. The wishlist, Quick View, rating and badge blocks are optional, so a card without them still counts as its layout (Classic cards saved before their badges were added hold none). No match gives `custom` ("Current / custom layout").
- **Switching:** `applyCardPreset()` rebuilds the children from the new template. It carries over only what the merchant changed: values that differ from the layout being left, or from the block default. Quick Views the merchant added stay. A template card is replaced with `replaceBlocks`; a legacy loop gets `replaceInnerBlocks`.
- **Undo:** after a switch, a "Layout changed to %s." notice has an Undo button. It restores the snapshot taken before the switch (the card or inner blocks, plus the Products grid settings the layout changed). It does not undo later, unrelated edits.

---

## Child blocks the layouts use

| Block | Notes |
|---|---|
| `fluent-cart/shopapp-product-image` | Holds the badges and wishlist as inner blocks |
| `fluent-cart/sale-badge`, `fluent-cart/sold-out-badge` | Image overlays, in every layout; allowed under a standalone Product Card too |
| `fluent-cart-wishlist/wishlist-button` | Only with Fluent Cart Wishlist; `buttonPosition: image-overlay-top-right` |
| `fluent-cart/shopapp-product-title`, `fluent-cart/shopapp-product-price`, `fluent-cart/shopapp-product-buttons` | Same blocks as the old loop |
| `fluent-cart/product-rating` | Back in Classic (commit `e0f94a2850`) |
| `fluent-cart/product-swatches` | `max_visible`, `show_label`, `show_group_name`, `simple_*` per layout (the `*_SWATCHES` constants) |
| `fluent-cart/product-quick-view` | `position` (`image` / `button`), `show_on` (`always` / `hover`), `display` (`icon` / `icon_text`). Hidden next to View Options, which already opens quick view; the editor shows a note there instead (`showsViewOptions()` in `cardButtonState.js`). |
| `core/post-terms` | Categories in `fct-card-layout-meta` |

On the storefront, `resources/public/product-card/product-quick-view.js` moves each Quick View to its `position` (`placeQuickViews()`), and `product-attribute-swatches.js` drives the swatches.

---

## Styles

- `resources/public/product-card/style/card-layouts.scss`, Vite entry, handle `fluentcart-card-layouts`. It is enqueued by `renderTemplate()` and by the Product Loop render, and loaded in the editor by the Products block.
- Selectors are doubled (`.fct-card-layout.fct-card-layout`) to beat theme and block-library specificity without `!important`.
- List view: `.mode-list` turns each layout into a horizontal card with a compact thumbnail.
- Colours sit under `body:not(.fluent-cart-no-colors)` and use the `--fct-card-*` tokens (see [appearance/04-stylesheet-contract.md](appearance/04-stylesheet-contract.md)).
- Footer: price and buttons share one row while they fit. A button that cannot fit wraps below the price and fills that line (the price's `flex-grow: 999`). Framed's button keeps its own width, with Quick View beside it.
- Classic themes wrap a group's blocks in `.wp-block-group__inner-container`. In the footer it is `display: contents`, so the price and buttons stay in the footer's row.
- Narrow cards: `@container fct-layout-card (max-width: 300px)` makes the price, buttons and Quick View smaller, so they still fit in one row at 3 columns. It also tightens the option buttons so their words stay whole.
- Related Products: grids holding template cards use 2 columns from 425 to 900px (`similar-product.scss`), as the Products block does; older cards keep 3.
- Classic in list view sits in the older card's list grid (`shop-app.scss`); that grid's purchase-button rule skips the option and Quick View buttons.

---

## Masonry grid

Masonry does not change the grid's columns. The products grid keeps the column count its block, Elementor widget or Bricks element set, and its left-to-right order. `resources/public/product-card/product-card-masonry.js` (imported by `product-card.js`, the card script every card page loads) gives each card a row span from its height:

| Step | What happens |
|---|---|
| Find the grid | A known product grid (`.fct-products-container`, `.fct-product-list`, `.fct-related-products-grid`, the editor's `.shop-app-preview-products`), else the nearest ancestor with `display: grid` whose children are all product cards. A grid with other content is left as it is |
| Turn it on | Adds `.fct-masonry-grid`. It saves the grid's own row gap, then sets `row-gap: 0` and `grid-auto-rows: 1px` inline |
| Lay out | Each card gets `grid-row-end: span N`, where N is its height plus the saved gap. The card keeps its own height (`.fct-masonry-grid > *` is `height: auto`) |
| Keep it current | A `ResizeObserver` on each card and the card script's `MutationObserver` re-flow the grid when images load, options change, AJAX pages arrive or a builder re-renders |
| Turn it off | List view (`.mode-list`), or cards of another layout replacing the masonry ones, put back the saved inline styles and clear the spans |

- Browsers with native CSS masonry get `grid-template-rows: masonry` and no spans. The cards are still watched, so the view switcher turns it on and off.
- **Editor:** the Products and Related Products previews use the `useMasonryGrid()` hook (`resources/admin/BlockEditor/Components/useMasonryGrid.js`), which runs the same script.
- **Masonry Grid for a builder's own cards:** a `data-fct-masonry` wrapper makes the product grid inside it stagger every card, not only Masonry layout cards. Pictures there keep their own height, below a widget's own image height setting. The Bricks Products element (`masonryGrid`), the Elementor Products and Related Products widgets (`masonry_grid`) and Bricks Related Products set it from a Masonry Grid switch. The switch is shown only when no card layout is picked. The builder also queues `ProductCardLayoutPresets::enqueueAssets()`, which brings the card script and `card-layouts.scss`.

---

## Backward compatibility

| Saved content | Result |
|---|---|
| Leaf Product Card (`template_version` missing) | Renders through `ProductCardRender::render()`, unchanged |
| Products / Carousel / Related Products with the old loop children | Unchanged (byte-identical vs `develop`) |
| `[fluent_cart_products]` without `card_layout` | Unchanged (byte-identical) |
| Template card with an unknown `card_layout` | Falls back to `classic` |

### Hooks

- Template cards render their child blocks, so each block's own filters apply (the `RenderGate` show/hide gates, `fluent_cart/product/show_{section}`).
- In the shortcode, a layout card is still wrapped in the classic `<article>`. So `RenderGate::cardClasses()` and `fluent_cart/product/group/before_card` / `after_card` still fire.
- In the Products block loop they do not, which is the same as before the layouts.

---

## Tests

| Suite | File | Covers |
|---|---|---|
| Integration | `tests/codeception/Integration/Blocks/ProductCardLayoutPresetsTest.php` | Each preset's template, attributes, grid; rating in Classic |
| Integration | `tests/codeception/Integration/Blocks/ProductCardTemplateTest.php` | Loop / carousel / related / standalone rendering, globals restored, leaf cards unchanged |
| Integration | `tests/codeception/Integration/Hooks/ShopShortcodeCardLayoutTest.php` | Shortcode `card_layout`, fallback, AJAX pages |
| Integration | `tests/codeception/Integration/Hooks/RelatedProductsShortcodeCardLayoutTest.php` | Related products shortcode `card_layout`, fallback |
| JS (vitest) | `tests/js/card-layout-presets.test.js`, `tests/js/product-card-convert.test.js` | Detect / apply / carry-over, conversion |
| JS (vitest) | `tests/js/card-button-state.test.js` | When the editor previews View Options |
| Integration | `tests/codeception/Integration/Templating/BricksProductsCardLayoutTest.php` | Bricks Products: Card Layout, Price Format, Masonry Grid |

```bash
FCT_TEST_DB_ALLOW="localhost:fct_test_DB" npm test -- codeception integration tests/codeception/Integration/Blocks
npx vitest run tests/js/card-layout-presets.test.js
```

---

## Adding a layout

1. Add the key to `ProductCardLayoutPresets::all()` (label, description, best_for, template, attributes, products). Build the template with `template()` or your own `group()` tree; the outer group class must be `fct-card-layout fct-card-layout--{key}`.
2. Nothing else lists the keys: `ProductCardBlockEditor::renderTemplate()`, the shortcodes and the page builders read them through `cardBlock()` and `all()`.
3. Style `.fct-card-layout--{key}` and the picker thumbnail `.fct-card-preset-thumb--{key}` in `card-layouts.scss`.
4. Write the label, description and best_for with `__()` in PHP. They are localized with the presets, so no JS translation map change is needed.
5. Extend `ProductCardLayoutPresetsTest` and the Playwright `layouts.test.mjs` loop.

The shortcode picks up the new key automatically through `cardBlock()`.
