# Product Reviews — Storefront Display

> **Last updated:** 2026-10-15
> See [README.md](README.md) for the full file map.

Covers everything a shopper sees: the product-page reviews section, the review blocks, layout presets, view modes, the `[fluent_cart_product_reviews]` shortcode, ratings on product cards, asset loading, colour tokens, and the public REST reads behind sort / filter / pagination. Form submission and the order-review page are covered elsewhere; JSON-LD is in [11-schema-seo.md](11-schema-seo.md).

---

## Entry Points

| Surface | Where it starts | Renderer call |
|---|---|---|
| Classic theme product page | `TemplateActions::register()` hooks `renderProductReviews()` on `fluent_cart/product/after_product_content` — **only when `!wp_is_block_theme()`** (`app/Modules/Templating/TemplateActions.php:31-33`) | `render()` then `renderForm()` |
| Block theme product page | `ProductPageTemplate` ships `<!-- wp:fluent-cart/product-reviews /-->` (`app/Modules/Templating/BlockTemplates/ProductPageTemplate.php:94`) | Product Reviews block |
| Any page | Gutenberg blocks (below) | per block |
| Any page | `[fluent_cart_product_reviews]` | `render()` |
| Shop grid / carousels / related | `ProductCardRender::renderStarRating()` | card stars only |

`TemplateActions::renderProductReviews()` (`:388`) bails when the module is off (`isReviewModuleAvailable()` = `ModuleSettings::isActive('reviews')` + class exists).

### Visibility policy — one predicate

`ProductReviewRenderer::isVisibleFor($postId)` (`app/Services/Renderer/ProductReviewRenderer.php:336`) is the single gate for the list, summary, CTA, form and the JSON-LD:

```
1. ProductReviewService::isReviewEnabledForProduct($postId)   — store switch, then product toggle
2. if is_singular('fluent-products'):
       TemplateActions::shouldShowReviewsOnProductPage($postId)
         = StoreSettings 'show_reviews_in_single_page' (default 'yes')
           → filter fluent_cart/single_product_page/show_reviews ($show, $postId)
3. else → true   (a block/shortcode on another page is a deliberate placement)
```

`shouldRenderReviews()` (`:323`) just calls it. The module switch itself (`ModuleSettings::isActive('reviews')`) is checked one layer up — by `TemplateActions`, by block registration (`app/Hooks/actions.php:119-127`) and by `ProductSchema::reviewsVisible()`.

---

## Renderer Classes

| Class | Path | Role |
|---|---|---|
| `ProductReviewRenderer` | `app/Services/Renderer/ProductReviewRenderer.php` | Section shell, summary, controls, first page (SSR), CTA, form, modal shell |
| `ReviewListRenderer` | `app/Services/Renderer/ReviewListRenderer.php` | One page of rows + the pager. Used by SSR **and** the REST endpoint |
| `ReviewThreadMarkup` | `app/Services/Renderer/ReviewThreadMarkup.php` | Static shared pieces: avatar, relative date, stars, media tiles/gallery, icons |
| `ReviewModalRenderer` | `app/Services/Renderer/ReviewModalRenderer.php` | Thread modal body (review + approved replies + `modal_footer`) |
| `InnerBlocks` | `app/Hooks/Handlers/BlockEditors/ProductReviewList/InnerBlocks/InnerBlocks.php` | Composed rows (Review Item + field blocks), composition storage |

### `ProductReviewRenderer`

Constructed per placement: `new ProductReviewRenderer($postId, $options)` (`:138`). Options are `wp_parse_args`'d against defaults, then passed through `fluent_cart/review/renderer_options` (`:144`). Each instance gets `instanceId = 'fct-review-form-{postId}-{n}'` so a CTA opens *its own* form when two Write a Review blocks target one product.

| Method | Line | Output |
|---|---|---|
| `starColors()` / `starColorCss()` | 58 / 95 | Store-wide star colours (filter `fluent_cart/reviews/star_colors`) → `:root:root{…}` or `''` |
| `isVisibleFor()` | 336 | See above |
| `render()` | 351 | Full section: `.fct-product-reviews-section[data-fluent-cart-reviews]` |
| `normalizeSliderSettings()` | 745 | Whitelists slider settings before they hit Swiper |
| `enqueueSliderAssets()` | 776 | Swiper JS/CSS (`public/lib/swiper/…`), once, only when `viewMode === 'slider'` |
| `renderThreadModalShell()` | 808 | Hidden `[data-review-modal-shell]` + error `<template>` |
| `renderForm()` | 848 | Form in `drawer` / `modal` / `none`; one per instance (`$formRendered`) |
| `renderSummarySection()` | 1436 | Standalone summary card `[data-fluent-cart-review-summary]`, no CTA |
| `renderRatingSummary()` | 1461 | Average, stars (`role="img"`), "Based on N reviews", 5→1 bars, optional CTA |
| `renderWriteReviewCta()` | 1512 | `Log in to Review` link, or a button with both `data-cta-add` / `data-cta-edit` labels (one hidden) |
| `renderControls()` | 1559 | Star chips (≥ `minRating`) + sort `<select>` |
| `starsHtml()` | 1603 | Average-star row as a string (summary endpoint) |
| `mediaTileSize()` / `mediaVisibleCount()` / `maxPhotosPerReview()` | 1634 / 1655 / 1669 | Bounds: tile ≤ `MAX_MEDIA_TILE_PX` (400); visible ≤ store max photos (default 5) |

#### Render options (defaults)

| Key | Default | Notes |
|---|---|---|
| `showSummary` / `summaryMode` | `true` / `side` | `side` \| `top` \| `cta`. `cta` = a summary-group card holding only the CTA |
| `showCount`, `showSortControls` | `true` | `showReviewCount` accepted as legacy alias of `showCount` |
| `showFilterChips` | = `showSortControls` | Split from sort by the shortcode |
| `hasMedia` | `false` | **Query** filter (photos only), stamped as `data-only-with-photos` |
| `showVerifiedBadge` | store `show_verified_badge` | |
| `showReviewDate`, `showReviewerName`, `showAvatar`, `showTitle`, `showContent`, `showPhotos`, `showFooter`, `showVariation`, `showViewReply`, `showMeta` | `true` | Fixed-row display flags |
| `starColor` | `#f59e0b` | Printed as `--fct-star-color` only when not the default (`isDefaultStarColor()`, case-insensitive, `:1360`) |
| `defaultSortBy` / `defaultSortOrder` | `created_at` / `DESC` | |
| `perPage` | `0` | 0 = store `reviews_per_page` |
| `layout` / `container` | `inline` / `drawer` | Form axes. `formLayout()` maps anything but `inline` to `steps`; `formContainer()` whitelists `drawer`\|`modal`\|`none` |
| `orderHash`, `itemId`, `existingReview` | — | Order-review page only |
| `rows_renderer` | `null` | Callable from Review List block when composed |
| `minRating` | `0` | 1–5 floor |
| `paginationType` | `numbers` | `ReviewListRenderer::paginationTypes()` = `numbers`, `fraction`, `bullets` |
| `maxWords` | `0` | Read-more trim |
| `mediaVisible`, `mediaWidth`, `mediaHeight`, `mediaFullWidth`, `mediaMore` | `0,0,0,false,'overlay'` | |
| `mediaFlush`, `mediaBackdrop` | `false` | Pro-only; refused in `ReviewThreadMarkup` without Pro |
| `photosFirst`, `ratingFirst`, `badgeLast`, `itemClass` | `false,false,false,''` | Row arrangement; `itemClass` whitelisted by `ReviewListRenderer::itemClasses()` |
| `viewMode` / `gridColumns` / `sliderSettings` | `list` / `2` / `{pagination:no,…}` | |
| `showPagination` | (read, not defaulted) | `true` unless passed; only consulted for non-composed lists |
| `ctaAddText`, `ctaEditText`, `ctaLoginText` | `''` | Write a Review block labels |

#### `render()` sequence

```
shouldRenderReviews()? → no: return
summary  = ProductReviewService::getProductRatingSummary($postId)
viewMode = ProductReviewService::resolveViewMode()       — non-list → 'list' without Pro
gridColumns clamped 2..6
grid:   perPage rounded down to a multiple of gridColumns (min one row)
slider: if no perPage was chosen → max(perPage, gridColumns*3)
slider: enqueueSliderAssets()
initialPayload = ProductReviewService::getPublicReviewsPayload([... 'page' => 1 ...])   — same pipeline as REST
displayTotal   = (minRating || hasMedia) ? payload total : summary total
if rows_renderer callable  → composed: call it, then InnerBlocks::wasDrawn('header'|'list'|'pagination')
emit container + data-* contract (below)
  aside: summary card, or (cta) .fct-review-summary-group + CTA
  header (non-composed only): "N Reviews", renderControls()
  loading overlay, error <p hidden>
  composed body | .fct-reviews-list[data-reviews-list] (+ --grid/--slider/--masonry, --cols-N, --fct-review-columns)
  pager (non-composed, showPagination, and not a single-page slider)
if showSummary → renderForm()     (CTA in the summary needs its drawer)
renderThreadModalShell()
do_action('fluent_cart/review/after_section', $postId)
```

#### Container `data-*` contract (read by `Reviews.js`)

`data-fluent-cart-reviews`, `data-post-id`, `data-product-name`, `data-rest-url`, `data-rest-nonce`, `data-per-page`, `data-min-rating`, `data-default-sort` (`{by}-{ORDER}`), `data-show-{verified,date,reviewer,view-reply,avatar,title,content,photos,footer,variation}`, `data-star-required`, `data-last-page`, `data-pagination-type`, `data-max-words`, `data-media-{visible,width,height,full-width,flush,backdrop,more}`, `data-photos-first`, `data-rating-first`, `data-badge-last`, `data-show-meta`, `data-item-class`, `data-only-with-photos`, plus anything from filter `fluent_cart/review/container_data_attrs` (`:566`; Pro adds vote/media attrs). Slider lists also carry `data-reviews-slider="{cols}"` and `data-slider-settings` (JSON) on the list element; composed lists carry `data-client-id` on the rows element.

### `ReviewListRenderer`

| Method | Line | Notes |
|---|---|---|
| `__construct(array $options)` | 23 | snake_case flags: `show_*`, `can_thread`, `rows_renderer`, `pagination_type`, `max_words`, `media_*`, `photos_first`, `rating_first`, `badge_last`, `show_meta`, `item_class` |
| `paginationTypes()` | 103 | `['numbers','fraction','bullets']` — shared by block, container attr, endpoint |
| `renderReviewItems(array)` | 114 | Empty → `emptyStateHtml()`; callable `rows_renderer` → delegates; else `renderReviewItem()` per row |
| `itemClasses()` / `itemClass()` | 153 / 162 | `fct-review-photo-only`, `fct-review-photo-grid`, `fct-review-testimonial` |
| `emptyStateHtml()` | 169 | `<p class="fct-reviews-empty" data-reviews-empty>` |
| `paginationHtml(array $paginator)` | 184 | `''` when `last_page <= 1`; windowed numbers (1 … c-1 c c+1 … last) / fraction / bullets |
| `renderViewReplyButton()` | 494 | "View Reply" when `reply_count > 0`; "Reply" when `can_thread` and `is_owner` |

`can_thread` = `ProductReviewService::isMultipleRepliesAllowed() && is_user_logged_in()`; `isMultipleRepliesAllowed()` is filter `fluent_cart/review/allow_multiple_replies` (Pro hooks it).

`show_reviewer` and `show_avatar` are ANDed with the store-wide filters `fluent_cart/review/show_reviewer_name` / `show_reviewer_avatar` in the constructor (`:93-94`), so a block or shortcode can hide either but never show one the filters turned off. That holds on AJAX pages too: the container still sends `data-show-avatar="1"`, and the endpoint's renderer drops it. See "Reviewer name & avatar privacy" below.

### `ReviewThreadMarkup` (static)

`avatarHtml()` (`:25`, photo with `onerror="this.remove()"` over a placeholder SVG), `relativeDate()` (`:51`), `starsHtml()` (`:84`), `mediaItemHtml()` (`:121`, filter `fluent_cart/review/media_item_html`), `mediaGalleryHtml()` (`:183`), `mediaTilesHtml()` (`:222`), `moreTilePlacement()` (`:312`, `overlay`\|`tile`\|`none`), `mediaSizeStyle()` (`:390`), `replyIconSvg()`, `starSvg()`.

### `ReviewModalRenderer`

`new ReviewModalRenderer(ProductReview $review, $productName)`; `render()` (`:30`) prints heading `"{Product}'s Review"`, the review, approved replies (`created_at ASC, id ASC`), then `do_action('fluent_cart/review/modal_footer', ['review' => $review])` (`:91`; Pro's `ReviewModalFooterRenderer` adds the reply form). `replyHtml()` (`:119`) is static for reuse.

The constructor (`:35-37`) reads the reviewer name/avatar filters and the name format once per thread. `renderAuthorRow()` (`:157`) formats customer names but keeps a store reply's name (`is_admin_reply`), and leaves out the name span or the avatar when the filters hide them. Pro's `ReviewThreadController::submitReply()` renders through `replyHtml()`, so a just-posted reply follows the same rules.

### Reviewer name & avatar privacy (#3170)

Four frontend filters, display time only (stored `reviewer_name` never changes; existing reviews follow):

| Filter | Default | Effect |
|---|---|---|
| `fluent_cart/review/show_reviewer_name` | `true` | `false`: no name on any public surface |
| `fluent_cart/review/show_reviewer_avatar` | `true` | `false`: no avatar circle (not even the placeholder) and `photo` is `''` |
| `fluent_cart/review/reviewer_name_format` | `full` | `first` → "Taylor", `first_initial` → "Taylor S." (first word + last word's initial, multibyte-safe), `anonymous` → "Anonymous", `masked` → "Tay***ith" (up to three letters of the first name and the last three of the last name, so "J Hughes" → "J***hes"; punctuation ignored; when that would spell the whole name, or a single word has six letters or fewer, only the first letter shows); unknown → `full` |
| `fluent_cart/review/reviewer_display_name` | — | `($display, ['name', 'format'])`, runs after the format |

Covered: fixed rows (first render + every AJAX page, shortcode, `scope="all"`, Elementor/Bricks/Divi widgets, which all render through `ReviewListRenderer`), composed Avatar / Author Name blocks, the thread modal, and the `reviews.data` / `replies.data` JSON (keys kept, values `''` or formatted). Not covered: JSON-LD author, My Reviews, emails, and the Gutenberg editor preview, which draws `sampleReview.js` names client-side. Usage:

```php
add_filter('fluent_cart/review/reviewer_name_format', fn() => 'first_initial');
add_filter('fluent_cart/review/show_reviewer_avatar', '__return_false');
```

---

## Gutenberg Blocks

All registered as `fluent-cart/{editorName}` via `BlockEditor::register()`. Every review block except Product Rating is registered **only when the reviews module is active** (`app/Hooks/actions.php:119-127`). Product Rating is always registered (`:117`) since `dca5a372b7` — with the module off it leaves the inserter (`supports.inserter`), draws nothing in the editor (`reviews_active` localized flag) and renders `''`.

| Block | PHP handler | Editor JSX | Server attributes |
|---|---|---|---|
| `fluent-cart/product-reviews` | `ProductReviewsBlockEditor` | `ProductReviews/ProductReviewsBlockEditor.jsx` | `query_type` (`default` \| `custom` \| `multiple` \| `all`), `product_id`, `product_ids` (array), `preset` (`classic`; editor memory only) |
| `fluent-cart/product-review-summary-group` | `ProductReviewSummaryGroupBlockEditor` | `ProductReviewSummaryGroup/…BlockEditor.jsx` | `query_type` (`default` \| `custom` \| `multiple` \| `all`), `product_id`, `product_ids` |
| `fluent-cart/product-review-summary` | `ProductReviewSummaryBlockEditor` | `ProductReviewSummary/…BlockEditor.jsx` | `query_type`, `product_id`, `starColor` (`#f59e0b`). `ancestor`: summary-group, so its product (or products) always comes from the group or container |
| `fluent-cart/write-a-review-button` | `WriteAReviewButtonBlockEditor` | `WriteAReviewButton/…BlockEditor.jsx` | `query_type`, `product_id`, `container` (`drawer`), `layout` (`inline`), `addReviewButtonText`, `editReviewButtonText`, `loginReviewButtonText` |
| `fluent-cart/product-review-form` | `ProductReviewFormBlockEditor` | `ProductReviewForm/…BlockEditor.jsx` | `query_type`, `product_id`, `layout` (`inline`), `starColor` |
| `fluent-cart/product-review-list` | `ProductReviewList\ProductReviewListBlockEditor` | `ProductReviewList/ProductReviewListBlockEditor.jsx` | `query_type` (`default` \| `custom` \| `multiple` \| `all`), `product_id`, `product_ids`, `viewMode` (`list`), `gridColumns` (2), `hasMedia`, `sliderSettings` (obj), `showSortControls`, `defaultSortBy`, `defaultSortOrder`, `perPage` (0) |
| `fluent-cart/product-rating` | `ProductRatingBlockEditor` | `ProductRating/ProductRatingBlockEditor.jsx` | `query_type`, `product_id`, `minReviewCount` (0), `minAverageRating` (0) |

PHP handlers live in `app/Hooks/Handlers/BlockEditors/`; JSX in `resources/admin/BlockEditor/`. Server attribute schemas must mirror the JS `attributes` or the value never reaches `render()`.

### Product resolution & context

- Product Reviews **provides** `fluent-cart/review_container_query` and `fluent-cart/review_container_product_ids`. Children (summary, summary-group, write-a-review, form, list) **use** them: when present they take the container's product (or products) and ignore their own saved `product_id` / `product_ids`. The Summary Group provides the same two keys when it stands alone.
- Containers with `query_type=custom` swap context with `setup_postdata($id)` and restore the *previous* current product (stack-safe), else `wp_reset_postdata()`.
- Product Reviews and Summary Group override `skipInnerBlocks()` → `true` and render children themselves.

### Showing several products

The Product Reviews, Review List and Summary Group blocks can show reviews from more than one product. The editor's **Show reviews from** setting (`ReviewProductPanel.jsx`, `allowMultiProduct`) offers Current product, Selected products and All products, and saves them as:

| Editor choice | Saved as |
|---|---|
| Current product | `query_type: default` |
| Selected products, one product | `query_type: custom`, `product_id` (the single-product path, so older plugin versions keep working) |
| Selected products, two or more (or none) | `query_type: multiple`, `product_ids` |
| All products | `query_type: all` |

The selection rules live in `reviewProductSelection.js`. The picker (`ReviewProductsPicker.jsx`) caps a selection at `MAX_SELECTED_PRODUCTS` (100, mirroring `ProductReviewService::MAX_PRODUCT_FILTER_IDS`).

Render path for `multiple` / `all`:

- `ProductReviewService::isMultiProductQuery()` routes the block before `resolveProduct()`. `blockProductFilters()` returns the filters, or `null` for a `multiple` with no valid ID, and `null` renders nothing: an empty selection never widens to every review.
- Product Reviews renders its children without `setup_postdata()`. Review List renders `ProductReviewRenderer(0, ['productFilters' => …])`, which is the shortcode's `scope="all"` path, so later pages come from `/public/reviews/all`.
- The Summary Group rebuilds its children with the container's context, since its own provided context would hide the container's mode. The Rating Summary inside it shows one combined card: `renderSummarySection()` with `getProductsRatingSummary()`.
- Write a Review and Review Form render `''` inside a multi-product container, because a review belongs to one product. In the editor they show `SingleProductOnlyNotice`.
- The editor reshapes the section on a switch between one product and several (`reviewSectionShape.js`, `reviewPresets.js` `fitPresetToSource()` / `fitCustomSectionToSource()`): Write a Review and the form come out, and come back for one product. Other blocks keep their settings.

`getProductsRatingSummary($productFilters)` sums each product's cached `other_info` (`review_count`, `rating_breakdown`) in one query, over the same products the list shows: published, reviews not switched off (`ProductDetail::reviewsDisabled()` scope), limited to `product_ids` / `category_ids`. The average is weighted by review, from the summed breakdown. A reviewed product whose cache has no breakdown is recalculated first, at most `MAX_SUMMARY_CACHE_REPAIRS` (50) per request; never-reviewed products are left alone.

`ProductReviewRenderer::render()` (the shortcode, and the Elementor, Divi and Bricks Product Reviews widgets) shows the same combined summary for several products. It drops the Write a Review button and drawer, and `summaryMode: cta` shows no summary there.

### Per-block render

| Block | Render behaviour | Assets |
|---|---|---|
| Product Reviews | Has inner blocks → `renderContainer()` (`.fct-product-reviews-container`). Empty → `ProductReviewRenderer($id, [])->render()` (same as shortcode with no attrs) | `loadSingleProductAssets()` |
| Summary Group | Renders children; wrapper `.fct-review-summary-group` | `loadSingleProductAssets()` |
| Rating Summary | `renderSummarySection()` with `starColor` | `loadSingleProductAssets()` |
| Write a Review | `renderWriteReviewCta()` + `renderForm()`. `container` ∉ {drawer, modal} → `drawer` (legacy `link` saves fall back — `145dd26adb` removed Link mode + `linkUrl`/`linkTarget`) | `loadReviewSubmissionFormAssets()` |
| Review Form | `renderForm()` with `container='none'` (fields printed in place; logged-out + permission required → `renderLoginRequired()`) | `loadReviewSubmissionFormAssets()` |
| Review List | `showSummary=false`; options from attributes; when composed, lifts sort / pager / `minRating` from children (below) | `loadSingleProductAssets()` |
| Product Rating | Module off → `''`; store toggle `show_rating_in_relevant` (when context `fluent-cart/related_product_ids`) else `show_rating_in_shop`; hide below `minReviewCount` / `minAverageRating` (clamped 0–5); then `ProductCardRender::renderStarRatingBlock()` | — |

Editor scaffold (`ProductReviewsBlockEditor.jsx` `buildTemplate()` → `summarySectionTemplate()` in `reviewSectionShape.js`): `core/columns` → 320px column with summary-group(summary + write-a-review) | column with review-list. `ALLOWED_BLOCKS`: summary-group, write-a-review-button, product-review-form, product-review-list, core columns/group/heading/paragraph/spacer.

### Review List — inner blocks

Registered by `InnerBlocks::register()` from `ProductReviewListBlockEditor::init()`. Editor components in `resources/admin/BlockEditor/ProductReviewList/InnerBlocks/`.

| Block | Render method | Attributes | Placed |
|---|---|---|---|
| `fluent-cart/review-list-count` | `renderListCount` | — | header (ancestor: list) |
| `fluent-cart/review-list-filter` | `renderListFilter` | — | header; fires `fluent_cart/review/filter_chips` |
| `fluent-cart/review-list-sorting` | `renderListSorting` | `defaultSort` (`created_at-DESC`) | header; options from `InnerBlocks::sortOptions()` (filter `fluent_cart/review/sort_options`) |
| `fluent-cart/review-list-pagination` | `renderListPagination` | `justify`, `paginationType` (`numbers`), `perPage` (0) | below rows (**no `ancestor`**) |
| `fluent-cart/review-item` | `renderReviewItem` | `wp_client_id`, `minRating` (0) | the repeating row; `skip_inner_blocks` |
| `fluent-cart/review-item-avatar` | `renderAvatar` | — | inside item |
| `fluent-cart/review-item-author-name` | `renderAuthorName` | — | |
| `fluent-cart/review-item-verified-badge` | `renderVerifiedBadge` | — | |
| `fluent-cart/review-item-variation-title` | `renderVariationTitle` | — | |
| `fluent-cart/review-item-rating` | `renderRating` | `starColor` (`''` = inherit) | |
| `fluent-cart/review-item-date` | `renderDate` | — | |
| `fluent-cart/review-item-title` | `renderTitle` | — | |
| `fluent-cart/review-item-content` | `renderContent` | `maxWords` (0) | |
| `fluent-cart/review-item-photos` | `renderPhotos` | `visibleCount` 0, `mediaWidth` 72, `mediaHeight` 72, `mediaFullWidth`, `mediaFlush`, `mediaBackdrop`, `mediaMore` (`overlay`) | |
| `fluent-cart/review-item-votes` | `renderVotes` | — | Empty `[data-review-votes-slot]` when `enable_helpful_votes === 'yes'`; Pro fills it |
| `fluent-cart/review-item-reply` | `renderReply` | — | |

List context published (`contextMap()`): `fluent-cart/review_view_mode` ← `viewMode`, `fluent-cart/review_grid_columns` ← `gridColumns`, `fluent-cart/review_slider_settings` ← `sliderSettings`. Field blocks read `fluent-cart/review` (the current row array).

**Lifted from children** in `ProductReviewListBlockEditor::render()`: `defaultSortOf()` (sorting block's `defaultSort`), `paginationSettingsOf()` (pager `paginationType` + `perPage > 0`), `minRatingOf()` (Review Item `minRating`).

**Guards in `renderReviewItem()`** (`InnerBlocks.php:1099`): nested item → `''`; second item in one list (`drewThisPass('list')`) → `''`. Editor mirrors this — `REVIEW_ALLOWED_BLOCKS_WITH_ROW` drops `review-item` once one exists.

#### Composition tokens (composed rows survive sort / filter / page)

The Review Item stores its serialized markup so the REST endpoint can redraw the same row:

| Piece | Detail |
|---|---|
| Token | `{wp_client_id}-{sha256(markup)[0..12]}` (`rememberComposition()`, `:1235`) |
| Storage | non-autoloaded option `fct_review_item_composition_{token}` = `{set_at, markup, owner, client_id}` (`COMPOSITION_PREFIX`, `compositionKey()`) |
| Writes | Skipped on preview / unpublished owner; rewritten only when stale (> 1 day, `isStale()`) |
| Read | `InnerBlocks::composition($token)` — token must match `^[A-Za-z0-9_-]{1,80}$` |
| Endpoint | `ProductReviewListBlockEditor::savedRowRenderer($client_id)` (row must be `fluent-cart/review-item`; renews entry) and `minRatingOfComposition($client_id)` |
| Sweep | `pruneCompositions()` — older than `COMPOSITION_RETENTION_DAYS` (30) **and** owner post no longer contains it; batch 200, cursor `fct_review_composition_sweep_cursor` |

`minRating` is deliberately taken from the composition, never from the query string — otherwise a visitor could request reviews the shop filtered out.

---

## Layout Presets

| File | Role |
|---|---|
| `app/Services/Reviews/LayoutPresets.php` | Source of truth. `all()` (`:450`) → `{category, pro, label, help, template}`; `builderSettings($id)` (`:307`) → builder-neutral `{section, header, list, item}`; helpers `row()` (`:43`), `listHeader()` (`:186`), `section()` (`:229`) |
| `resources/admin/BlockEditor/ProductReviews/Components/reviewPresets.js` | Reads `window.fluent_cart_product_reviews_data.presets` (localized by `ProductReviewsBlockEditor::localizeData()`). Exports `defaultPreset`, `presetOptions`, `presetIsPro`, `presetCategory`, `presetHelp`, `presetForBlocks` (detect current), `applyPreset(name, rootClientId)` |
| `tests/lint/review-layout-preset-contract.php` | `wp eval-file`; compares each preset's Gutenberg template features against `builderSettings()` (view mode, columns, per page, media, pagination, summary, header parts, row fields, slider arrows/size/position/autoplay/delay) and, when present, the Elementor adapter `FluentCartElementorBlocks\…\ReviewLayoutPresets`. Exit 1 on drift. Run by `tests/bin/run-static.php` as gate key `review-layout-preset-contract` |

| ID | Category | Pro | View | Cols | Per page | Pager | Notes |
|---|---|---|---|---|---|---|---|
| `classic` | list | no | list | 1 | 10 | numbers | Full header |
| `minimal` | list | yes | list | 1 | 5 | numbers | No header, no date |
| `compact` | list | yes | list | 1 | 3 | none | No avatar/date/title/footer/photos |
| `grid` | grid | yes | grid | 2 | 10 | fraction | |
| `masonry` | grid | yes | masonry | 3 | 12 | numbers | |
| `summary-top` | list | yes | list | 1 | 10 | numbers | `summary: top` |
| `photo-grid` | photo | yes | grid | 3 | 6 | fraction | `has_media`, flush photo first, `fct-review-photo-grid` |
| `photo-wall` | photo | yes | grid | 4 | 8 | numbers | `has_media`, backdrop, rating first |
| `photo-strip` | photo | yes | slider | 6 | 0 | none | `has_media`, `summary: cta`, `show_meta: false`, `fct-review-photo-only` |
| `carousel` | carousel | yes | slider | 2 | 0 | none | Arrows overlap + bullets |
| `testimonials` | carousel | yes | slider | 3 | 0 | none | Sort rating DESC, autoplay 5000, infinite, `fct-review-testimonial`, `badge_last` |

"Pro" here gates the **picker** only. The layouts assemble free blocks; what actually needs Pro on render is `resolveViewMode()` (grid/slider/masonry) and `isPhotoStylingAllowed()` (flush/backdrop).

---

## View Modes, Slider, Clamp (JS)

| Mode | Server | Client |
|---|---|---|
| `list` | default; anything unknown resolves here | — |
| `grid` | `.fct-reviews-list--grid --cols-N`, `--fct-review-columns`; perPage rounded to full rows | `review-clamp.js` |
| `masonry` | `.fct-reviews-list--masonry` (CSS columns) | `review-clamp.js` |
| `slider` | `.fct-reviews-list--slider`, `data-reviews-slider`, `data-slider-settings`; Swiper enqueued | `review-slider/index.js` `buildReviewSlider(listEl, previous)` |

`ProductReviewService::resolveViewMode()` (`app/Services/ProductReviewService.php:119`): lowercases; non-`grid|slider|masonry` → `list`; any of those without `App::isProActive()` → `list`.

Slider settings (`normalizeSliderSettings()`): `autoplay` `no|yes|hover`; `autoplayDelay` 300–10000 (default 3000); `arrows` yes/no; `arrowsSize` `sm|md|lg`; `arrowsPosition` `overlap|outside|bottom`; `pagination` yes/no; `paginationType` `bullets|fraction|progressbar|segmented`; `infinite` yes/no.

| JS file | Exports / role |
|---|---|
| `resources/public/single-product/Reviews.js` | `FluentCartProductReviews` (one per `[data-fluent-cart-reviews], [data-fluent-cart-review-summary]`), `initReviewContainers(root)`, `destroyReviewContainers(root)`. Globals `window.FluentCartProductReviews`, `window.fluentCartInitReviews`. Auto-init on `DOMContentLoaded`. Summary-only containers refresh on `fct-review-submitted` |
| `resources/public/single-product/ReviewForm.js` | Form controller (drawer/modal/inline/steps) |
| `resources/public/single-product/review-clamp.js` | `isTruncated`, `trimToWords`, `expandToggleState`, `clampDecision`, `applyReviewClamps(listEl, trans, onToggle)` — JS-applied clamp + Read more (no-JS readers get full text) |
| `resources/public/single-product/review-slider/index.js` | `buildReviewSlider()`; column breakpoints from `COLUMN_MIN_WIDTH` 260 / `PHOTO_COLUMN_MIN_WIDTH` 120 |
| `resources/public/single-product/review-slider/hoverAutoplay.js` | `wireHoverAutoplay()` for `autoplay=hover` |
| `resources/public/single-product/review-slider/reviewTrans.js` | `reviewTrans()` → `window.fluentcart_review_vars.trans` |

`Reviews.js #loadReviews(page)` aborts the previous request, then `GET {rest}/public/reviews/{postId}?…` with: `page, per_page, sort_by, sort_order`, every display flag (`show_*`, `pagination_type`, `max_words`, `media_*`, `photos_first`, `rating_first`, `badge_last`, `show_meta`, `item_class`, `media_more`), plus `client_id` (composed), `rating` (chip), `has_media`, `verified_only`. It swaps `reviews_html` into `[data-reviews-list]` (element kept, so slider/grid classes survive) and `pagination_html` into `[data-reviews-pagination]`. For an all-products list (`data-scope="all"`) it calls `/public/reviews/all` instead and adds `product_ids` / `category_ids` from `data-product-filters`; the review popup uses the row's `data-review-post-id`.

---

## Shortcode `[fluent_cart_product_reviews]`

`app/Hooks/Handlers/ShortCodes/ProductReviewsShortCode.php`. Registered only with the module active (`actions.php:126`). Calls `AssetLoader::loadSingleProductAssets()` then `ProductReviewRenderer::render()`. Attributes after `406334e61f`:

| Attribute | Values | Default | Maps to |
|---|---|---|---|
| `id` | product ID | current product | Published only (`post_status = publish`). Ignored with `scope="all"` |
| `scope` | `all` | — | All-products list: `productFilters` option, post id 0, combined summary (`getProductsRatingSummary()`), no write button or form |
| `product_ids` | comma-separated IDs (≤100) | — | `scope="all"` only; `productFilters.product_ids` |
| `categories` | slugs or term IDs (≤100) | — | `scope="all"` only; resolved by `resolveCategoryTermIds()` to `productFilters.category_ids` |
| `view_mode` | `list` `grid` `masonry` `slider` | `list` | `viewMode` via `resolveViewMode()` |
| `columns` | 2–4 (clamped) | 2 | `gridColumns` (`MIN_COLUMNS`/`MAX_COLUMNS`) |
| `per_page` | 1–100 (≤50 with `scope="all"`) | store | `perPage` (cap `MAX_REVIEWS_PER_PAGE`, or `MAX_ALL_PRODUCTS_REVIEWS_PER_PAGE`) |
| `max_words` | 1–500 | 0 | `maxWords` (cap `MAX_REVIEW_WORDS`) |
| `pagination` | `numbers` `fraction` `bullets` | `numbers` | `paginationType` |
| `sort_by` | `created_at` `rating` | `created_at` | `defaultSortBy` |
| `sort_order` | `ASC` `DESC` | `DESC` | `defaultSortOrder` |
| `filter` | yes/no | yes | `showFilterChips` |
| `sorting` | yes/no | yes | `showSortControls` |
| `summary` | yes/no | yes | `showSummary` |
| `summary_position` | `side` `top` `cta` | `side` | `summaryMode` |
| `count` | yes/no | yes | `showCount` |
| `photos` | `only` | — | `hasMedia` (query filter) |
| `show_photos` | yes/no | yes | `showPhotos` (display) |
| `date`, `reviewer_name`, `replies`, `avatar`, `title`, `text`, `footer`, `variation`, `meta` | yes/no | yes | `showReviewDate`, `showReviewerName`, `showViewReply`, `showAvatar`, `showTitle`, `showContent`, `showFooter`, `showVariation`, `showMeta` |
| `verified_badge` | yes/no | store setting | `showVerifiedBadge` — only sent when given |
| `photos_first`, `rating_first`, `badge_last` | yes/no | no | row order |
| `media_visible` | int | 0 | `mediaVisibleCount()` |
| `media_width`, `media_height` | px | 0 | `mediaTileSize()` (≤400) |
| `media_full_width` | yes/no | no | `mediaFullWidth` |
| `media_more` | `overlay` `tile` `none` | `overlay` | `moreTilePlacement()` |
| `media_flush`, `media_backdrop` | yes/no | no | Pro; refused without Pro in `ReviewThreadMarkup` |
| `star_color` | hex | — | `starColor` (non-hex dropped) |
| `autoplay` | `no` `yes` `hover` | `no` | slider only |
| `autoplay_delay` | ms | 3000 | clamped 300–10000 by renderer |
| `arrows` | yes/no | yes | slider |
| `arrow_size` | `sm` `md` `lg` | `md` | slider |
| `arrow_position` | `overlap` `outside` `bottom` | `overlap` | slider |
| `infinite` | yes/no | no | slider |
| `slider_pagination` (alias `show_pagination`) | yes/no | no | slider dots |
| `slider_pagination_type` (alias `pagination_type`) | `bullets` `fraction` `progressbar` `segmented` | `bullets` | slider dots style |

yes/no go through `Helper::toBool($v, $default)` (`true/1/yes/on`, `false/0/no/off`; anything else = default). Slider settings are built only when `viewMode === 'slider'` and normalised by the renderer. **No `min_rating`** — a shortcode has no composition token, so the floor could not survive the first REST refresh.

`dev-docs/product-reviews/shortcode.md` predates `406334e61f`: it is missing `media_visible`, `media_width`, `media_height`, `media_full_width`, `media_more`, `slider_pagination`, `slider_pagination_type` and still names branch `feat/product-reviews-shortcode`.

---

## Ratings on Product Cards / Lists / Shop App

| Path | Behaviour |
|---|---|
| `ProductCardRender::renderStarRating()` (`app/Services/Renderer/ProductCardRender.php:138`) | Called inside every card `<article>` after the title. Module off → nothing. Store toggle `show_rating_in_relevant` when `config.rating_context === 'relevant'`, else `show_rating_in_shop`. **Hidden when `review_count < 1`.** `.fct-product-card-rating[role=img]` + full/half stars + `(N)` |
| `ProductCardRender::renderStarRatingBlock($wrapperAttributes)` (`:194`) | Used by the Product Rating block; prints even with 0 reviews (empty stars) unless the block's `minReviewCount` hides it |
| `ProductListRenderer` (`app/Services/Renderer/ProductListRenderer.php:31`, `:74`) | Carries `rating_context` from its config into each card |
| `rating_context => 'relevant'` callers | `TemplateActions.php:134`, `:314`; `ProductModalRenderer.php:94` |
| Editor templates | `ShopApp/ShopAppBlockEditor.jsx`, `RelatedProduct/Components/ProductTemplateBlock.jsx` and `ProductInfo/ProductInfoBlockEditor.jsx` (under `resources/admin/BlockEditor/`) carry `fluent-cart/product-rating`; `resources/public/product-page/style/shop-app.scss` gives list view a `rating` grid area |

Card numbers come from `fct_product_details.other_info` (`average_rating`, `review_count`) maintained by `ProductReviewResource::recalculateProductRatings()` — no per-card query.

---

## Asset Loading

| Loader | Path | Enqueues |
|---|---|---|
| `AssetLoader::loadSingleProductAssets()` | `app/Modules/Templating/AssetLoader.php:255` | Product card assets; scripts `xzoom.js`, `SingleProduct.js`, `Reviews.js`, `ReviewForm.js` (handle `fluent-cart-review-form`) under group `fluent-cart-single-product-page`; localizes `fluentcart_review_vars` + `fluentcart_single_product_vars`; styles incl. `public/single-product/reviews.scss`. Static once-guard |
| `AssetLoader::loadReviewSubmissionFormAssets()` | `:155` | Only `ReviewForm.js` (`REVIEW_FORM_SCRIPT_HANDLE` = `fluent-cart-review-form`) + `reviews.scss` (`REVIEW_FORM_STYLE_HANDLE` = `fluent-cart-reviews`). No-op if the handle is already enqueued. Fires `fluent_cart/review/submission_form_assets_loaded` (Pro enqueues upload UI) |
| `AssetLoader::reviewJsVars()` | `:202` | `fluentcart_review_vars` (`trans`, …) → filter `fluent_cart/review/js_vars` |
| `ProductReviewRenderer::enqueueSliderAssets()` | `ProductReviewRenderer.php:776` | Swiper static bundle, slider only |
| Order-review page | `AssetLoader::enqueueAssets()` case `order_review` (`:122`) | form assets + `public/order-review/order-review.scss` |
| Customer dashboard | `loadCustomerDashboardAssets()` (`:496`) | form assets when module active (My Reviews modal) |
| Pro | `ReviewAssetHandler` (pro `app/Modules/Reviews/Hooks/Handlers/`) | `fct-review-storefront` on `wp_enqueue_scripts`, `review/after_section`, `review/after_form_section`, `submission_form_assets_loaded` |

Vite entries (`vite.config.mjs`): `resources/public/single-product/{Reviews.js,ReviewForm.js,reviews.scss}` (`:203-205`), order-review (`:207-208`), block editors `ProductReviews`, `ProductRating`, `WriteAReviewButton`, `ProductReviewForm`, `ProductReviewSummary`, `ProductReviewList`, `ProductReviewSummaryGroup` (`:210-223`), `ProductReviewList/InnerBlocks/InnerBlocks.jsx` + its CSS (`:58-59`), `resources/reviews-pro/reviews-pro.js` (`:245`).

---

## Colour Tokens (`365cad1d0e`)

`resources/public/single-product/reviews.scss` follows the shop's three-layer shape:

| Layer | Selector | Content |
|---|---|---|
| Aliases | `:root` (`:36`) | `--fct-review-*` → palette globals, e.g. `--fct-review-card-bg: var(--fct-card-bg-color)`, `--fct-review-input-bg: var(--fct-input-bg-color)`, `--fct-review-btn-bg: var(--fct-btn-bg-color)` |
| Colours on | `body:not(.fluent-cart-no-colors)` (`:130`) | Same tokens with the exact literal each rule used as fallback |
| Rules | — | Only `var(--fct-review-*, <literal>)` |

Groups: text (`heading`, `text`, `strong-text`, `body-text`, `label`, `secondary/muted/meta/subtle/note/faint-text`, `caption`, `accent`), surfaces/borders (`card-bg`, `card-border`, `panel-border`, `divider`, `separator`, `surface-alt`, `cta-bar-bg`, `tile-bg`, `bar-track`, `pill-*`), controls (`control-*`, `chip-*`, `select-*`, `input-*`), buttons (`btn-*`, `cta-*`, `secondary-btn-*`, `vote-*`), slider (`dot-*`, `indicator-*`), avatar/badge.

Fixed (not palette): `--fct-review-star-color: #f59e0b`, `--fct-review-star-empty-color: #d1d5db`, `--fct-review-star-picker-color`, `--fct-review-focus-ring`; status colours, backdrops, photo overlays.

Star colour precedence (highest first):

1. Per block/section `--fct-star-color` inline style (only when ≠ `DEFAULT_STAR_COLOR`); rules read `var(--fct-star-color, var(--fct-review-star-color, #f59e0b))`
2. Store-wide filter `fluent_cart/reviews/star_colors` → `ReviewModule::printStarColors()` on `wp_head` priority 101 prints `<style id="fluent-cart-review-star-colors">:root:root{…}</style>` (`app/Modules/Reviews/ReviewModule.php:22`, `:67`)
3. `:root` default `#f59e0b` / `#d1d5db`

`product-card.scss` reads the same star tokens; the card review count uses the palette secondary text under the colour gate. Stylesheet contract: `dev-docs/appearance/04-stylesheet-contract.md`.

---

## Public REST Reads

Group `public/reviews` with `PublicPolicy` (`app/Http/Routes/frontend_routes.php:107-114`), controller `app/Http/Controllers/FrontendControllers/ProductReviewFrontendController.php`. All reads 404 unless `isReviewEnabledForProduct()` **and** the product is `publish`.

| Method | Route | Handler (line) | Returns |
|---|---|---|---|
| GET | `/public/reviews/{postId}` | `getReviews` (41) | `reviews` (paginator), `reviews_html`, `pagination_html`, + `fluent_cart/review/public_response` additions |
| GET | `/public/reviews/{postId}/summary` | `getRatingSummary` (162) | `summary {breakdown,total,average}`, `can_submit`, `stars_html`, `stars_label` |
| GET | `/public/reviews/{postId}/{reviewId}/replies` | `getReplies` (842) | approved replies, paginated (`per_page` 1–100, default 50); rows pass through `redactReviewerIdentity()` (`:885`) |
| GET | `/public/reviews/{postId}/{reviewId}/modal` | `getModalView` (710) | `view` (ReviewModalRenderer HTML) |
| GET | `/public/reviews/all` | `getAllProductsReviews` (187) | Same shape as `/public/reviews/{postId}`, across products. Takes `product_ids`, `category_ids`; `per_page` ≤50; 404 when reviews are off store-wide. Scoped by `ProductReviewResource::scopeToReviewableProducts()`. `client_id` keeps a Review List block's composed row on later pages. `include_summary=1` adds `summary`, `stars_html` and `stars_label` from `getProductsRatingSummary()` (the combined card's refresh) |

### `getReviews` parameters

| Param | Handling |
|---|---|
| `page` | `max(1, …)` |
| `per_page` | 0 → store `reviews_per_page`; clamped 1–`MAX_REVIEWS_PER_PAGE` (100) |
| `sort_by` / `sort_order` | Resource whitelist `id`, `rating`, `created_at`, `reviewer_name`; order `ASC`/`DESC`; tie-break `id`. Other columns only via filter `fluent_cart/review/sort_query` |
| `rating` | 1–5 exact star (chip) |
| `has_media` | `withMedia()` scope |
| `verified_only` | `is_verified = 1` |
| `client_id` | Composition token → `minRatingOfComposition()` + `savedRowRenderer()` |
| display flags | `show_*` (default on), `max_words` (0–500), `media_*`, `photos_first`, `rating_first`, `badge_last`, `show_meta`, `item_class` (whitelisted), `media_more`, `pagination_type` (whitelisted) |

Query: `ProductReviewResource::get()` (`api/Resource/ProductReviewResource.php`) → `topLevel()`, `ofStatus('approved')`, `ofProduct`, `ofRating`, `minRating`. Payload: `ProductReviewService::getPublicReviewsPayload()` (`app/Services/ProductReviewService.php:1344`) adds `is_owner`, `reply_count` (one batched `withCount`), item labels, hides `reviewer_email`, `user_id`, `customer_id`, `order_id`, `meta`, then filter `fluent_cart/review/public_response` (Pro adds vote counts / media).

Server-side first page uses the same payload function with explicit `page => 1`, so SSR and REST rows are identical.

---

## Hooks Fired on the Storefront

| Hook | Type | Where |
|---|---|---|
| `fluent_cart/review/renderer_options` | filter | `ProductReviewRenderer::__construct` |
| `fluent_cart/review/container_data_attrs` | filter | `render()` |
| `fluent_cart/review/after_section` | action | end of `render()` |
| `fluent_cart/review/form_extra_fields` | action `($postId, $userId, $existingReview)` | `renderForm()` |
| `fluent_cart/review/after_form_section` | action | end of `renderForm()` |
| `fluent_cart/review/sort_options` | filter | `renderControls()`, `InnerBlocks::sortOptions()` |
| `fluent_cart/review/filter_chips` | action | `renderControls()`, `InnerBlocks::renderListFilter()` |
| `fluent_cart/review/media_item_html` | filter | `ReviewThreadMarkup::mediaItemHtml()` |
| `fluent_cart/review/modal_footer` | action | `ReviewModalRenderer::render()` |
| `fluent_cart/review/public_response` | filter | `getPublicReviewsPayload()` — receives rows already passed through `redactReviewerIdentity()` |
| `fluent_cart/review/show_reviewer_name`, `show_reviewer_avatar`, `reviewer_name_format` | filter | `ProductReviewService` — read by `redactReviewerIdentity()`, `ReviewListRenderer`, `ReviewModalRenderer`, `InnerBlocks` |
| `fluent_cart/review/reviewer_display_name` | filter | `ProductReviewService::formatReviewerName()` |
| `fluent_cart/review/sort_query` | filter | `ProductReviewResource::get()` |
| `fluent_cart/review/allow_multiple_replies` | filter | `isMultipleRepliesAllowed()` |
| `fluent_cart/review/js_vars` | filter | `AssetLoader::reviewJsVars()` |
| `fluent_cart/review/submission_form_assets_loaded` | action | `loadReviewSubmissionFormAssets()` |
| `fluent_cart/reviews/star_colors` | filter | `ProductReviewRenderer::starColors()` |
| `fluent_cart/single_product_page/show_reviews` | filter | `TemplateActions::shouldShowReviewsOnProductPage()` |

---

## Known Inconsistencies (recorded, not fixed)

- **Shortcode columns cap is 4; the renderer allows 6** (`gridColumns` clamped 2–6 in `render()`; Photo Strip asks for 6). The shortcode cannot reproduce Photo Strip, and its class comment "the block caps itself at the same numbers" is only true of the inspector control.
- **Shortcode comment says `summary="side|top|cta"`**, but `summary` is the yes/no toggle; position is read from `summary_position`. A misplaced docblock (max-words text) also sits above `summaryMode()`.
- **No way to hide the pager** from the shortcode or an uncomposed list: `paginationTypes()` has no `none`, while `builderSettings()` uses `pagination: 'none'`. `showPagination` is read by `render()` but nobody sets it.
- **`pagination_type`** in the shortcode is an alias for the **slider dots** type, while `pagination` is the list pager — easy to confuse.
- **`review-list-pagination` has no `ancestor`**, unlike its three header siblings, so the inserter offers it outside a Review List.
- **Private products**: blocks/SSR render reviews for a private product the viewer can open, but every public REST read requires `post_status = publish`, so sort / filter / page 404 there.
- `ReviewModule::register()` runs whether or not the module is on, so `printStarColors()` still prints when only the filter is set.
