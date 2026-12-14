# `[fluent_cart_products]` — Developer Reference

> **Last updated:** 2026-11-04
> **Status:** Everything here is on `develop`, except `card_layout` (branch `feat/shortcode-card-layout`, stacked on #3339) and the attribute filters (#3339). Neither is released yet.

Renders a product grid with optional filters, sorting and pagination. It is the storefront for classic themes: their product archive pages (categories, brands, tags) print this shortcode through `TemplateLoader::renderProductsArchive()`.

**Code path:** `ShopAppHandler` (`app/Hooks/Handlers/ShortCodes/ShopAppHandler.php`) reads the attributes, then `ShopResource::get()` queries, then `ShopAppRenderer::render()` outputs the grid. AJAX pages and filter changes go through `Paginator.js`, `GET /public/product-views` and `ShopController::getProductViews()`, then `ProductListRenderer`.

---

## Quick examples

```
[fluent_cart_products]
[fluent_cart_products limit="8" columns="4" orderby="price" order="ASC"]
[fluent_cart_products category="shoes,bags" on_sale="yes"]
[fluent_cart_products taxonomies="product-brands:67|product-tags:5,8"]
[fluent_cart_products card_layout="compact" per_page="12" paginator="numbers"]
[fluent_cart_products card_layout="framed" custom_filters='{"taxonomies":"product-categories","price_range":true,"attributes":"color,size","show_attribute_counts":true}']
```

---

## Attributes

### Which products

| Attribute | Example | Notes |
|---|---|---|
| `ids` | `ids="344,346"` | Only these product IDs |
| `exclude_ids` | `exclude_ids="344"` | Leave these out |
| `category` | `category="shoes,bags"` | `product-categories` slugs |
| `category_id` | `category_id="9,12"` | `product-categories` IDs; merged with `category` |
| `taxonomies` | `taxonomies="product-tags:1,2\|product-brands:67"` | Any taxonomy registered on products. OR inside a taxonomy, AND across taxonomies. A segment that resolves to no term matches **nothing**, never everything. |
| `product_type` | `product_type="digital"` | Alias of `fulfillment_type` (`physical`, `digital`, …) |
| `on_sale` | `on_sale="yes"` | `yes`, `1` or `true` |

`tag` / `tag_id` were removed in 1.6.1. Use `taxonomies="product-tags:…"`.

### Order and amount

| Attribute | Example | Notes |
|---|---|---|
| `sort_by` | `sort_by="price-low"` | `name-asc`, `name-desc`, `price-low`, `price-high`, `date-newest`, `date-oldest` |
| `orderby` + `order` | `orderby="price" order="ASC"` | WooCommerce style: `date`, `title`, `price`, `id`. Mapped to `sort_by`; ignored when `sort_by` is set. |
| `per_page` | `per_page="12"` | Default 10; clamped to 1–100 (`ShopResource::clampPerPage()`) |
| `limit` | `limit="6"` | Alias of `per_page` |
| `paginator` | `paginator="numbers"` | `scroll` (default, infinite scroll) or `numbers` (page links) |

### Look

| Attribute | Example | Notes |
|---|---|---|
| `card_layout` | `card_layout="compact"` | `classic`, `compact`, `masonry`, `floating`, `framed`. Each card renders the layout's blocks, the same markup as the Product Card block; AJAX pages keep it. Missing or unknown keeps the current card, byte-identical. See [product-card-layouts.md](product-card-layouts.md). |
| `masonry` | `masonry="yes"` | Staggers the `card_layout` cards, like the Product Card block's Masonry switch; AJAX pages keep it. **Needs `card_layout`** (`classic` counts); the current card has no masonry look. `card_layout="masonry"` always staggers. In list view the grid is not staggered. |
| `layout_hide` | `layout_hide="swatches,rating"` | Parts of a `card_layout` card to leave out: `swatches`, `sale_badge`, `sold_out_badge`, `rating`, `quick_view`. |
| `swatch_count` | `swatch_count="3"` | Options shown before "+N", 1–12 (out of range is clamped); `0` or `all` shows every option, as the swatches block's All box does. `card_layout` cards only; empty keeps the layout's own: 2 in Compact, Floating and Framed, the swatch block's 3 (attributes) and 4 (options) in Classic. |
| `swatch_selected_name` | `swatch_selected_name="no"` | `yes` or `no`: the chosen option's name. `card_layout` cards only. |
| `swatch_group_name` | `swatch_group_name="yes"` | `yes` or `no`: the attribute name above the options. `card_layout` cards only. |
| `swatch_sold_out` | `swatch_sold_out="cross"` | `normal`, `cross` or `hide`: how sold-out options show. `card_layout` cards only. |
| `quick_view` | `quick_view="button"` | `image` or `button`: where Quick View sits. `card_layout` cards only; the card script places it. Floating has no Quick View. |
| `columns` | `columns="3"` | Alias of `product_box_grid_size`, 1–6 (out of range becomes 3) |
| `view_mode` | `view_mode="list"` | `grid` (default) or `list`; visitors can switch. `card_layout="floating"` is grid only: no switch, and list becomes grid, as in the Products block. |
| `price_format` | `price_format="range"` | `starts_from` (default) or `range`. **Applies to `card_layout` cards only**; the current card always shows "starts from". |

### Filters: `custom_filters`

The filter panel shows when `custom_filters` is set. Its value is JSON in single quotes:

| Key | Example | Notes |
|---|---|---|
| `taxonomies` | `"taxonomies":"product-categories,product-brands"` | One options filter per taxonomy. Use a **comma string**: the array form `["…"]` breaks the shortcode, because WordPress reads `]` as its end. |
| `price_range` | `"price_range":true` or `{"label":"Budget"}` | Price slider |
| `attributes` | `"attributes":"color,size"` or `"20,21"` | Attribute groups by slug or ID, at most 10 (`ShopAttributeFilter::maxGroups()`; filter `fluent_cart/shop_app/product_attribute/max_groups`, 1–50). Each shows up to 200 values (`maxTerms()`; filter `fluent_cart/shop_app/product_attribute/max_terms`, 1–1000). Color groups show colour swatches, image groups show images, the rest show checkboxes. |
| `show_attribute_counts` | `true` | Product count beside each attribute option |
| `show_attribute_empty` | `true` | Also list options no product uses |
| `live_filter` | `false` | Default `true` (filters apply on change). `false` adds Apply and Reset buttons. |
| `enabled` | `false` | Hide the panel while keeping the config |

The selection is in the URL: `filters[product-categories][]=9`, `filters[attr_20][]=…`, `filters[price_range_from]=…`. Reloading restores it.

```
[fluent_cart_products custom_filters='{"attributes":"color,size,material","show_attribute_counts":true}']
[fluent_cart_products custom_filters='{"taxonomies":"product-categories","price_range":true,"live_filter":false}']
```

### Accepted but with no effect today

These are in `shortcode_atts()`, but `ShopAppHandler::renderView()` builds the renderer from `getDefaultConfig()`, which does not pass them through. Known gaps:

- `enable_filter`: the panel follows `custom_filters`.
- `enable_wildcard_filter`, `enable_wildcard_for_post_content`: no search box renders.
- `filters`: decoded when `enable_filter` is set, but the panel is built from `custom_filters` only.
- `default_filters`: stays a JSON string, so the query never reads it.
- `block_class`, `colors`, `use_default_style`, `search_grid_size`, `product_grid_size`, `live_filter` (top level; use `custom_filters.live_filter`), `with_cart`, `cats`, `exclude_carts`, `show_cat_filter`.

---

## How `card_layout` renders

1. `ShopAppHandler` keeps the value only if `ProductCardLayoutPresets::cardBlock()` knows it; otherwise it becomes `''`.
2. `ShopAppRenderer` passes `card_layout` (and `layout_price_format`) to each `ProductCardRender`. It also prints `data-card-layout` on the wrapper.
3. `ProductCardRender::render()` keeps its `<article class="fct-product-card" data-fct-product-card>` wrapper. Inside, it renders the layout block with `renderLayoutCard()`: Product Loop context (`fluent-cart/product-card-loop`, `postId`), product cache primed, and post globals saved and restored.
4. `Paginator.js` sends `card_layout` with every AJAX request. `ShopController` passes it to `ProductListRenderer`, so later pages match the first.
5. Both list renderers put the whole page in `ProductDataSetup`'s cache before the first card, so the swatches load in one batch per page, not per card.
6. `ShopAppRenderer::render()` calls `ProductCardLayoutPresets::enqueueAssets()` (layout, swatch and Quick View styles, card script) whenever a layout is set. An empty first page still styles the cards a filter change brings in by AJAX.

Since the article wrapper stays, `RenderGate::cardClasses()` and the `fluent_cart/product/group/before_card` / `after_card` actions still fire for layout cards.

---

## Hooks

| Hook | Type | Where |
|---|---|---|
| `shortcode_atts_fluent_cart_products` | filter (WordPress core) | Change attributes before use |
| `fluent_cart/products_views/preload_collection_{provider}` | filter | AJAX views for a custom template provider |
| `fluent_cart/shop_app_product_query_taxonomy_filters` | filter | Taxonomy filters on archive pages |
| `fluent_cart/product/group/before_card`, `after_card` | action | Around each card |
| `fluent_cart/product/show_{section}`, `fluent_cart/product/show_section` | filter | Hide card regions (`RenderGate`) |

---

## Tests

| File | Covers |
|---|---|
| `tests/codeception/Integration/Hooks/ShopShortcodeTaxonomyFilterTest.php` | `taxonomies`, unknown terms match nothing |
| `tests/codeception/Integration/Hooks/ShopShortcodeCardLayoutTest.php` | `card_layout`, `masonry`, card options, grid-only layout, Classic, fallback, AJAX pages |
| `tests/codeception/Integration/Resources/ShopResourcePageSizeTest.php` | `per_page` clamp |
| `tests/codeception/Integration/Blocks/ShopAttributeFiltersTest.php` | Attribute filter options and query |

```bash
FCT_TEST_DB_ALLOW="localhost:fct_test_DB" npm test -- codeception integration tests/codeception/Integration/Hooks
```
