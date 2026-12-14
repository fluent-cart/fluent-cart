# `[fluent_cart_product_reviews]` — the reviews section outside the editor

Updated: 2026-10-08. Describes the current source implementation; the minimum-rating refresh and `scope="all"` support require the matching built `Reviews.js` asset.

Draws the same section the Review List block draws, through the same
`app/Services/Renderer/ProductReviewRenderer.php`, for pages that are not built
from blocks. The attributes below configure the shared renderer. Custom Gutenberg
row composition remains a block feature.

- Class: `app/Hooks/Handlers/ShortCodes/ProductReviewsShortCode.php`
- Registered in `app/Hooks/actions.php`, inside the
  `ModuleSettings::isActive('reviews')` guard — reviews off, shortcode gone.
- Attribute tests: `tests/codeception/Integration/Hooks/ProductReviewsShortCodeTest.php`
- Threshold and refresh tests: `tests/codeception/Integration/Http/ReviewThresholdsTest.php`
- All-products tests: `tests/codeception/Integration/Http/AllProductsReviewsTest.php`

The name carries the `fluent_cart_` prefix every other shortcode in the plugin
uses, not the bare `product_reviews` — a bare name in a shared
namespace collides with whatever else a store has installed.

## Attributes

| Attribute | Values | Default | Notes |
|---|---|---|---|
| `id` | product ID | current product | Published products only. No id outside a product template renders nothing. Ignored with `scope="all"`. |
| `scope` | `all` | — | Reviews from every product instead of one. See [All products](#all-products-scopeall). Any other value is the normal one-product shortcode. |
| `product_ids` | comma-separated product IDs | — | Only with `scope="all"`. Up to 100. |
| `categories` | comma-separated category slugs or term IDs | — | Only with `scope="all"`. Taxonomy `product-categories`. Up to 100. |
| `view_mode` | `list` `grid` `masonry` `slider` | `list` | Everything but `list` is Pro, gated by `resolveViewMode()` — a lapsed site renders a list whatever this says. |
| `columns` | 2–4 | `2` | Grid and slider only; clamped, not refused. |
| `per_page` | 1–100 (1–50 with `scope="all"`) | store setting | 0/absent/negative = the store's Reviews per page. |
| `max_words` | 1–500 | — | Words before a Read more. 0/absent = the whole review. |
| `pagination` | `numbers` `fraction` `bullets` | `numbers` | |
| `filter` | yes/no | `yes` | The star chips. |
| `sorting` | yes/no | `yes` | The sort control. Independent of `filter`. |
| `summary` | yes/no | `yes` | The rating summary above the list. |
| `photos` | `only` | — | Narrows the **query**, not the display. |
| `min_rating` | integer 0–5 | `0` | Minimum individual-review rating; 0 includes all ratings. Clamped to 0–5 and preserved on refresh. |
| `sort_by` | `created_at` `rating` | `created_at` | |
| `sort_order` | `ASC` `DESC` | `DESC` | |
| `star_color` | hex | `#f59e0b` | Non-hex is dropped, not passed through. |
| `arrow_position` | `overlap` `outside` `bottom` | `overlap` | Slider only. On the reviews, beside them, or in a row below them. |
| `date` | yes/no | `yes` | Review date on each row. |
| `reviewer_name` | yes/no | `yes` | |
| `verified_badge` | yes/no | store setting | Omitted, the store's **Show verified badge** stands; given, it wins. |
| `replies` | yes/no | `yes` | The View Reply trigger. |
| `arrows` | yes/no | `yes` | Slider only. |
| `arrow_size` | `sm` `md` `lg` | `md` | Slider only. |
| `autoplay` | `no` `yes` `hover` | `no` | Slider only. |
| `autoplay_delay` | 300–10000 ms | `3000` | Slider only; floored by the renderer. |
| `infinite` | yes/no | `no` | Slider only. |
| `summary_position` | `side` `top` `cta` | `side` | Where the rating summary goes: beside the reviews, across the top, or the Write a Review button alone. Separate from `summary`, which is whether it appears at all. |
| `count` | yes/no | `yes` | The review count line above the list. |
| `avatar` | yes/no | `yes` | The reviewer's avatar on each card. |
| `title` | yes/no | `yes` | The review's own title. |
| `text` | yes/no | `yes` | The review body. |
| `show_photos` | yes/no | `yes` | The attachments inside a card. Distinct from `photos=only`, which narrows the query instead. |
| `footer` | yes/no | `yes` | The row carrying the store reply and the helpful votes. |
| `variation` | yes/no | `yes` | The variation chip beside the name. |
| `meta` | yes/no | `yes` | The meta line under the name. |
| `photos_first` | yes/no | `no` | Attachments above the text rather than under it. |
| `rating_first` | yes/no | `no` | Stars above the name rather than beside it. |
| `badge_last` | yes/no | `no` | The verified badge after the variation rather than before it. |
| `media_visible` | nonnegative integer | `0` | Visible attachment tiles before the + tile; 0 shows all. Capped at the store's photos-per-review limit. |
| `media_width`, `media_height` | pixels | `0` | 0 uses the stylesheet size; positive values clamp to 16–400. |
| `media_full_width` | yes/no | `no` | Full-width attachment tiles. |
| `media_more` | `overlay` `tile` `none` | `overlay` | Placement of the remaining-attachments indicator. |
| `slider_pagination` (alias `show_pagination`) | yes/no | `no` | Slider dots, separate from the review-list pager. |
| `slider_pagination_type` (alias `pagination_type`) | `bullets` `fraction` `progressbar` `segmented` | `bullets` | Slider pagination style. |
| `media_backdrop` | yes/no | `no` | **Pro.** The first attachment fills the card and the review sits over it. Refused without Pro. |
| `media_flush` | yes/no | `no` | **Pro.** The attachment becomes the top of the card, no padding around it. Refused without Pro. |

yes/no attributes go through `Helper::toBool()`, so `yes`/`true`/`1`/`on` and
their opposites all read the same way. Anything else keeps the documented
default — a misspelt `filter="ye"` leaves the chips where they were rather than
silently removing them.

## All products (`scope="all"`)

```text
[fluent_cart_product_reviews scope="all"]
[fluent_cart_product_reviews scope="all" product_ids="10,22"]
[fluent_cart_product_reviews scope="all" categories="shoes,8"]
[fluent_cart_product_reviews scope="all" categories="shoes" view_mode="grid" columns="3" per_page="9"]
```

Lists approved reviews from every product in one section, optionally only some
products or some categories. Without `scope="all"` the shortcode is unchanged.

**What appears.** Approved, top-level reviews (no replies) of published
`fluent-products` whose own reviews switch is not off. Pending reviews, drafts,
private products and products with reviews turned off never appear, even when
named in `product_ids`. With reviews switched off store-wide, nothing renders.

**Narrowing.**

- `product_ids` and `categories` can be combined; a review must match both.
- `categories` takes slugs or term IDs, mixed freely: `categories="shoes,8"`. It
  matches products assigned to the category directly, not to its subcategories.
- Duplicates and blanks are dropped. Each list is capped at 100 entries.
- If a list is given but nothing in it exists (`categories="shoez"`,
  `product_ids="abc"`), the shortcode renders nothing rather than every review in
  the store. Unknown entries beside valid ones are ignored.

**What is different from the one-product list.**

- The rating summary adds up the listed products: total, star bars, and an
  average weighted by review. It follows the same `product_ids` and
  `categories`, and `summary` and `summary_position` work as usual.
- No Write a Review button or review form, since a review belongs to one
  product. `summary_position="cta"` (the button alone) therefore shows no
  summary, and `id` has no effect.
- Reviews look the same as on a product page; they do not name their product.
  Each row carries `data-review-post-id` so the review popup and Pro's reply
  form use the review's own product.
- `per_page` and the store's Reviews per page are both capped at 50.

Every other attribute works as documented above, including `view_mode`, the
chips, sorting, `photos`, `min_rating` and the Pro gate.

**Paging, chips and sorting** go through `GET /wp-json/fluent-cart/v2/public/reviews/all`
(`ProductReviewFrontendController::getAllProductsReviews()`). The container prints
`data-scope="all"` and `data-product-filters` (the resolved `product_ids` and
`category_ids`); `Reviews.js` sends them as comma-separated lists on every
request, so every page stays inside the same products or categories. The
minimum-rating token is signed for post id 0. The endpoint takes the same
display parameters as `/public/reviews/{postId}`, plus `product_ids` and
`category_ids`, and returns the same response shape. Extensions on
`fluent_cart/review/public_response` see post id 0 for this list.

**Scale.** Each request counts and sorts every matching approved review, and no
index covers `created_at` or `rating` across products. Fine at ordinary sizes;
expect slow requests around 100K reviews until such an index exists.

## Minimum individual-review rating

See [Review thresholds](review-thresholds.md) for the shared filter, block and addon APIs.

```text
[fluent_cart_product_reviews id="123" min_rating="4" per_page="5"]
```

This lists approved reviews rated 4 or 5. The floor survives sorting, star/photo/
verified-filter changes and pagination. The filtered list count and paginator
use the same query. Each shortcode instance retains its own floor, so one page
can contain lists with different minimum ratings.

`min_rating` is converted to an integer and clamped to 0–5: omitted, negative,
or nonnumeric values become 0; values above 5 become 5. A value of 0 includes
all ratings. This controls individual review rows, not a product's average.
The aggregate summary still describes all approved reviews for the product.

### Override through a filter

```php
add_filter('fluent_cart/review/list_min_rating', function ($minimum, $context) {
    return (int) $context['post_id'] === 123 ? 4 : $minimum;
}, 10, 2);
```

The callback receives the configured integer floor and a context array with
`post_id` and `client_id` (normally empty for a shortcode). Return an integer
from 0 to 5; invalid filter results resolve to 0. The shared renderer applies
this hook before the initial query, so it also covers blocks and addon renderers.

`fluent_cart/review/min_review_count` and
`fluent_cart/review/min_average_rating` control aggregate Product Rating
visibility. They are not attributes of this shortcode and do not filter review
rows. No Product Rating shortcode is added.

### How refresh retains the setting

The renderer signs the resolved floor for the product and prints it as
`data-rating-token`. `resources/public/single-product/Reviews.js` sends that value
as `rating_token` with each refresh request. Core verifies it before querying;
a valid token carries the already-filtered value without running the filter a
second time. Addons using their own AJAX client must forward the same token.

The token works without a stored Gutenberg composition. Gutenberg continues to
send its separate `client_id` to preserve custom row markup. Missing or invalid
rating tokens fall back to composition lookup and the minimum-rating filter;
a raw REST `min_rating` parameter is not used.

This is an editorial display setting, not an access restriction on approved
public reviews. Tokens cannot bypass the product-publication or reviews-enabled
checks. Tokens are stable for cached pages; purge page caches after changing
the filter or WordPress auth salt. Deploy the PHP changes and matching built
review script together so refreshes send the token.

### Verification

`ReviewThresholdsTest.php` covers shortcode initial output, sorted pagination,
star filters, separate renderer instances, signed-token tampering and product
binding, plus preservation of Gutenberg row composition. For a browser check,
use a published, review-enabled product with approved reviews both above and
below the floor; change sorting and filters, then page through the results.
Confirm that every row meets the floor and the list count/pager stay consistent.

## Pro, and where the gate is

Three of these attributes name something FluentCart Pro draws. None of them is
gated here, and that is deliberate — a gate repeated is a gate that will come
to disagree with itself.

| Attribute | Gate | Without Pro |
|---|---|---|
| `view_mode=grid\|masonry\|slider` | `ProductReviewService::resolveViewMode()`, called by this shortcode | Renders a list |
| `media_backdrop` | `ProductReviewService::isPhotoStylingAllowed()`, in `ReviewThreadMarkup` | The attachment stays inside the card at its own size |
| `media_flush` | the same | the same |

The two attachment styles travel as intent: the shortcode passes what was
asked for and the markup decides, which is the same path the block and the
Elementor widgets take. So a page written before Pro arrives draws as written
the day it does, and asking here cannot get round the gate.

## Two things the shortcode changed elsewhere

**Chips and sort split apart.** `ProductReviewRenderer` had one `showSortControls`
flag covering both, because the blocks only ever wanted both. `filter` and
`sorting` are separate attributes, so `renderControls($defaultSort, $showChips,
$showSort)` now takes them separately.

**`photos=only` had to survive a page change.** It is a query filter — the
excluded reviews never reach the page, so the count and the pager agree with
what is on screen — but sorting and paging are re-fetched from the REST
endpoint, which knew nothing about it, and page two would have quietly widened
to every review. The list now carries `data-only-with-photos`, and
`resources/public/single-product/Reviews.js` sends it with every request and
falls back to it when a chip is cleared (`#onlyWithPhotos`), rather than
clearing to "no filter".

## Bounds, and why each one is there

- **`per_page` caps at `ProductReviewFrontendController::MAX_REVIEWS_PER_PAGE`**
  (100), read from that constant rather than duplicated. Every page after the
  first is fetched through that endpoint, so a larger first page would silently
  shrink on the first click.
- **With `scope="all"`, `per_page` caps at `ProductReviewService::MAX_ALL_PRODUCTS_REVIEWS_PER_PAGE`**
  (50), the ceiling of `/public/reviews/all`. The store's Reviews per page is
  capped too, so page one never holds more rows than later pages.
- **`max_words` caps at `ProductReviewFrontendController::MAX_REVIEW_WORDS`**
  (500), from the same constant the endpoint clamps with. Later pages are drawn
  there, so a first page trimmed to a limit the endpoint would refuse would
  untrim itself on the first page change.
- **`columns` clamps to 2–4.** One column is the list view by another name; past
  four a review is too narrow to read, and the page has no styles for it.
- **`id` resolves against published products only**, the same rule
  `BlockEditor::resolveProduct()` follows — a hand-typed id must not surface a
  draft product's reviews on a public page.
- **Unknown `view_mode` / `pagination` fall back** rather than reaching the
  renderer as typed: an unrecognised view would render a list with no layout
  class at all.
- **`verified_badge` is only sent when it is asked for.** The renderer merges
  with `wp_parse_args($options, $defaults)`, so a passed option beats the
  default it builds from the store's `show_verified_badge` — sending one unasked
  would override that setting on every page carrying the shortcode.
- **Slider settings are passed through unvalidated on purpose** —
  `ProductReviewRenderer::normalizeSliderSettings()` is what the block's settings
  go through too, so both arrive at the storefront checked by the same code.

## What the count says under `photos=only` or `min_rating`

The section title ("N Reviews") follows the filter: `$displayedTotal` takes the
filtered list's own total when `hasMedia` or `minRating` is set, and the
summary's total otherwise. It has to hold across a page change too, so `Reviews.js` rewrites
`[data-reviews-total-count]` from the list response on every fetch, and the
summary refresh — which runs against the unfiltered summary endpoint — stops
writing that element while `#onlyWithPhotos` or `#minRating` is set.

The summary block itself does not follow the filter: its average, its total
(`[data-reviews-total]`) and its per-star breakdown stay the product's, because
that is what they are — the product's rating, not this list's. A filtered
average would be a different statistic wearing the same label.

## Test pages

Twelve pages on the local site, each printing its own shortcode at the top so
the markup and the source sit together. Index: `/sc-reviews-index/`.

| Page | Shortcode (all on product 15582) |
|---|---|
| `/sc-reviews-01-default/` | `[fluent_cart_product_reviews id=15582]` |
| `/sc-reviews-02-grid/` | `view_mode=grid columns=3 per_page=6` |
| `/sc-reviews-03-grid-4/` | `view_mode=grid columns=4 per_page=4 pagination=fraction` |
| `/sc-reviews-04-slider/` | `view_mode=slider columns=3 arrow_size=lg` |
| `/sc-reviews-05-slider-auto/` | `view_mode=slider columns=2 arrows=no autoplay=yes autoplay_delay=2500 infinite=yes` |
| `/sc-reviews-06-no-filter/` | `filter=no` |
| `/sc-reviews-07-no-sorting/` | `sorting=no` |
| `/sc-reviews-08-bare/` | `summary=no filter=no sorting=no per_page=5 pagination=bullets` |
| `/sc-reviews-09-photos/` | `photos=only` |
| `/sc-reviews-10-sorted/` | `sort_by=rating sort_order=DESC star_color=#e11d48 per_page=5` |
| `/sc-reviews-11-minimal-fields/` | `date=no reviewer_name=no verified_badge=no replies=no` |
| `/sc-reviews-12-garbage/` | `view_mode=griid columns=99 per_page=9999 pagination=carousel filter=ye sort_by=helpful sort_order=sideways star_color=red();` |

Product 15582 has 13 approved reviews, one of them with a photo — enough to page
at every page length above, and few enough with photos that `photos=only` is
visibly different rather than merely plausible. On another install, pick a
product that meets both conditions — without a photo review, `photos=only` is
indistinguishable from an empty list.

### What each page is for

Most are a single attribute doing what it says. The ones that earn their place:

- **03** — click to page two. The grid must stay at 4 per page rather than
  dropping to the store's setting, and the columns must not go ragged.
- **09** — page it, sort it, then click the **All** chip. The list must stay at
  the one photo review every time and never widen. This is the case the
  `data-only-with-photos` plumbing exists for.
- **12** — every attribute is wrong. The page must render a plain list with
  numbers and chips, at the store's page length, without a PHP notice.

Observed on a live fetch of each (HTTP 200 throughout): 01 → 13 rows, list,
numbers · 03 → 4 rows, `--grid`, 4 columns, fraction · 04 → 13 rows, `--slider`,
3 across · 08 → 5 rows, bullets, no chips, no sort control · 09 → 1 row,
`data-only-with-photos="1"` · 12 → falls all the way back.
