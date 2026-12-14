# Review thresholds

Minimum individual rating filters **review rows**. Minimum review count and
minimum average rating control **aggregate Product Rating visibility**; they do
not remove rows or hide the review form/summary.

## Filters

All callbacks receive the value and a context array (`add_filter(..., 10, 2)`).

| Hook | Value | Context |
| --- | --- | --- |
| `fluent_cart/review/list_min_rating` | Integer 0–5; 0 means all reviews | `post_id`, `client_id` |
| `fluent_cart/review/min_review_count` | Nonnegative integer; 0 disables threshold | `post_id`, `product`, `attributes`, `block` |
| `fluent_cart/review/min_average_rating` | Number 0–5, including fractions | Same as count |

```php
add_filter('fluent_cart/review/list_min_rating', function ($minimum, $context) {
    return $context['post_id'] === 123 ? 4 : $minimum;
}, 10, 2);

add_filter('fluent_cart/review/min_review_count', function ($minimum, $context) {
    return 5;
}, 10, 2);

add_filter('fluent_cart/review/min_average_rating', function ($minimum, $context) {
    return 4.5;
}, 10, 2);
```

List thresholds are resolved at initial render and carried in a product-bound
signed `rating_token` during refresh. Each instance retains its own setting,
including after sorting, rating/photo/verified filters and pagination. The
signed resolved value prevents applying the callback twice. Requests without a
valid token retain Gutenberg composition lookup and the filter fallback.

This is editorial filtering of approved public reviews, **not access control**.
Tokens do not grant access to unpublished products or reviews. Tokens are stable
for page caching; purge page caches when changing the filter or WordPress auth
salt. Gutenberg's separate `client_id` continues to select the saved row layout.

## Shortcodes

```text
[fluent_cart_product_reviews id="123" min_rating="4"]
```

Omit `id` inside a product context. The shortcode requires the Reviews module.

## Blocks

Use the existing Review Item minimum rating within Review List (including lists
inside Product Reviews). Product Rating has `minReviewCount` and
`minAverageRating` attributes. Global filters also apply to standard lists with
no composed rows. The signed setting preserves the resolved floor while the
composition token preserves custom row markup.

## Addons and custom renderers

Use core renderers to receive the hooks automatically:

```php
(new \FluentCart\App\Services\Renderer\ProductReviewRenderer($product->ID, [
    'minRating' => 4,
]))->render();

(new \FluentCart\App\Services\Renderer\ProductCardRender($product))
    ->renderStarRatingBlock('class="fct-product-card-rating"', [
        'minReviewCount' => 5,
        'minAverageRating' => 4.5,
    ]);
```

Custom rating markup can call
`ProductReviewService::ratingMeetsThresholds($product, $attributes)` once before
rendering instead. Do not call it again if using `renderStarRatingBlock()`.
Core product-card ratings also use this helper, while retaining their existing
store visibility switches and empty-rating behavior.

Current Divi and Elementor rating widgets already use the shared core renderer,
so the filters can hide their rating output. Their own earlier visibility checks
still apply: to let a core filter override a widget's configured threshold in
both directions, replace its local check with the shared helper or pass its
attributes to the core renderer. Core cannot restore markup an addon has already
chosen not to render.

Addons using their own review AJAX client must send the renderer's
`data-rating-token` as `rating_token` alongside any existing `client_id`.
Core `Reviews.js` does this automatically. No addon-specific token or stored
configuration is required when using the core renderer and script.
