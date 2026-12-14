# Product Reviews — Schema / SEO (Product JSON-LD)

> **Last updated:** 2026-10-01
> See [README.md](README.md) for the full file map.

FluentCart prints one schema.org `Product` node per single product page. Reviews contribute `aggregateRating` and `review[]`; the same node carries `offers`, `brand`, `image`, `description`, `sku`. Introduced in `31ebe39e9e`; filters, brand, `priceSpecification` added in `edbd637085`; tax settings read directly in `2b320b68da`.

---

## Files

| File | Role |
|---|---|
| `app/Services/Schema/ProductSchema.php` | Builds (`get()`) and prints (`render()`) the node. Nothing stored |
| `app/Modules/Templating/TemplateActions.php` | `add_action('wp_head', [$this, 'renderProductJsonLd'])` (`:34`); `renderProductJsonLd()` (`:399`) gates on `is_singular('fluent-products')` + `get_the_ID()` |
| `app/Services/Renderer/ProductReviewRenderer.php` | `isVisibleFor()` (`:336`) — shared review visibility policy |
| `app/Services/ProductReviewService.php` | `getProductRatingSummary()` (`:1446`), `getReviewSettings()` (`:1417`) |
| `tests/codeception/Integration/Services/ProductSchemaTest.php` | 24 tests |
| `dev-docs/product-schema.md` | Feature doc from `edbd637085` (see accuracy notes below) |

---

## Render Flow

```
wp_head
  → TemplateActions::renderProductJsonLd()            single fluent-products page only
  → ProductSchema::render($postId)                     :446
  → ProductSchema::get($postId)                        :57
      1. filter fluent_cart/product/schema_enabled (true, ['post_id'])   :69  → false = []
      2. post exists, status publish|private, !post_password_required    else []
      3. variations = activeVariations()   bounds = offerBounds()   offers = offersNode()
      4. summary = reviewsVisible() ? getProductRatingSummary() : {total:0, average:0, breakdown:[]}
      5. no offers AND summary.total == 0 → []
      6. assemble node (name, url, brand, image, description, sku, offers, aggregateRating, review)
      7. filter fluent_cart/product/json_ld ($schema, $context)          :167
      8. filter fluent_cart/review/json_ld  ($schema, $context)          :170  (FILTER_HOOK, legacy, always last)
  → empty → nothing; else <script type="application/ld+json"> wp_json_encode(…, JSON_HEX_TAG | JSON_HEX_AMP)
```

`$context = ['post_id' => int, 'summary' => array]` for both data filters.

### Review gate — `reviewsVisible()` (`:200`)

```
ModuleSettings::isActive('reviews') && ProductReviewRenderer::isVisibleFor($postId)
```

`isVisibleFor()` = store/product review enable (`isReviewEnabledForProduct`) → on a singular product page `show_reviews_in_single_page` + filter `fluent_cart/single_product_page/show_reviews`. Reviews hidden ⇒ `aggregateRating` and `review` are omitted; offers remain.

---

## Node Fields

| Field | Source | Method (line) | Rule |
|---|---|---|---|
| `@context`, `@type` | constant | — | `https://schema.org`, `Product` |
| `name` | `post_title` | `text()` (538) | strip tags, decode entities, trim |
| `url` | `get_permalink()` | — | |
| `brand` | `product-brands` terms | `brandNodes()` (174) | One term → object; several → array; never the store name |
| `image` | gallery meta `fluent-products-gallery-image`[0].url, else first variation `product_thumbnail` (one `ProductMeta` query) | `featuredImageUrl()` (584) | Array of one URL |
| `description` | excerpt, else `wp_trim_words(strip_shortcodes(content), 55)` | `description()` (634) | |
| `sku` | `variations[0]->sku` | — | Only when offers is a single `Offer` |
| `offers` | `fct_product_variations` | `offersNode()` (268) | See below |
| `aggregateRating` | `getProductRatingSummary()` | — | Only when `summary.total > 0` |
| `review` | `fct_product_reviews` | `reviewNodes()` (478) | Only when rated rows exist |

### `aggregateRating`

```json
{"@type":"AggregateRating","ratingValue":"<average>","reviewCount":<total>,"bestRating":"5","worstRating":"1"}
```

Values come from `fct_product_details.other_info` (`average_rating`, `review_count`), maintained by `ProductReviewResource::recalculateProductRatings()` (`api/Resource/ProductReviewResource.php:670`): `average` over **approved top-level rows rated 1–5**; `review_count` = **all approved top-level rows, rated or not**. A missing `rating_breakdown` triggers a one-off backfill behind a 60s transient lock.

### `review[]`

| Aspect | Rule |
|---|---|
| Query | `topLevel()`, `ofStatus('approved')`, `ofProduct`, `rating BETWEEN 1 AND 5`, `created_at DESC, id DESC` |
| Count | `reviewLimit()` (461) = `clamp(store reviews_per_page, 1, MAX_REVIEWS=20)` |
| `author` | `Person` with `reviewer_name`, empty → `__('Anonymous')` (`authorName()`, 549) |
| `datePublished` | `created_at` (GMT) → `gmdate('c')`, `+00:00` (`datePublished()`, 560) |
| `name` / `reviewBody` | `title` / `content` accessor (= `review` column), via `text()`; omitted when empty |
| `reviewRating` | `{"@type":"Rating","ratingValue":"N","bestRating":"5","worstRating":"1"}` |

### `offers`

| Variations (active) | Output |
|---|---|
| 0 | no `offers` |
| 1 | single `Offer` |
| ≥2 | `AggregateOffer {url, priceCurrency, lowPrice, highPrice, offerCount, offers[]}` |

| Piece | Rule |
|---|---|
| Variation set | `item_status = active`, `serial_index ASC, id ASC`, max `MAX_OFFERS` (100), eager `product`, `product.detail` (`activeVariations()`, 215) |
| Bounds | One aggregate over **all** active variations: `COUNT`, `MIN(item_price)`, `MAX(item_price)` (`offerBounds()`, 238) |
| Price | cents → `number_format(cents/100, 0|2, '.', '')` (`price()`, 432); decimals 0 when `is_zero_decimal` |
| Currency | `CurrencySettings::get()['currency']`, uppercased (not `Helper::shopConfig()`) |
| Availability | Stock module off → `InStock`. On → product-level (`detail.manage_stock` / `stock_availability`) **and** `$variation->isStock($bundleChildren)`; bundle children batch-loaded once (`ProductVariation::loadBundleChildren()`) |
| Offer `name` | `variation_title` when `offerCount > 1` |
| Offer `sku` | when non-empty |
| `priceSpecification` | `priceSpecification()` (369), below |

### `priceSpecification` (`edbd637085`)

Emitted when the variation is a subscription **or** tax is enabled. Tax flags come from `get_option('fluent_cart_tax_configuration_settings')` with defaults `enable_tax=no`, `tax_inclusion=included` — not `TaxModule::getSettings()`, which would also load EU VAT registrations (`2b320b68da`).

| Condition | Adds |
|---|---|
| subscription | `@type: UnitPriceSpecification`; else `PriceSpecification` |
| tax enabled | `valueAddedTaxIncluded` = variation `other_info.tax_inclusion` (if `included`/`excluded`) else store `tax_inclusion` |
| subscription with known unit | `unitCode`, `billingIncrement`, `referenceQuantity {QuantitativeValue, value, unitCode}` |
| … and `other_info.times > 0` | `billingDuration = quantity × times` |

Unit map (`repeat_interval` → `Helper::getAvailableSubscriptionIntervalMaps()` → schema):

| Mapped unit | Quantity | `unitCode` |
|---|---|---|
| `day` | 1 | `DAY` |
| `week` | 1 | `WEE` |
| `month` | 1 | `MON` |
| `quarter` | 3 | `MON` |
| `half_year` | 6 | `MON` |
| `year` | 1 | `ANN` |

Unknown units keep the price specification without unit fields. Trials and signup fees are not modelled.

---

## Visibility Matrix

| Case | Output |
|---|---|
| `schema_enabled` → false | nothing (no queries run) |
| draft / pending / trash / missing | nothing |
| password-protected and not unlocked | nothing |
| `private` | node (crawler cannot reach it anyway) |
| reviews module off, or review toggle off, or `show_reviews_in_single_page = no` | offers only |
| no active variations and no approved reviews | nothing |
| reviews exist but none rated | `aggregateRating` only (see issue 1) |

---

## Filters

| Hook | Args | Runs | Use |
|---|---|---|---|
| `fluent_cart/product/schema_enabled` | `bool $enabled`, `['post_id' => int]` | first, before any query | Disable globally or per product (another SEO plugin owns Product schema) |
| `fluent_cart/product/json_ld` | `array $schema`, `['post_id','summary']` | after assembly | Change/replace node; `[]` suppresses |
| `fluent_cart/review/json_ld` (`ProductSchema::FILTER_HOOK`) | same | last | Legacy; can repopulate an emptied node |

Neither data filter runs when `get()` returned early. There is no automatic SEO-plugin detection.

---

## `dev-docs/product-schema.md` — accuracy check (2026-10-01)

Behaviour, field table, offers, subscription units, VAT rules, brand data, filters and execution order all match `develop`. Stale or unverifiable:

| Line(s) | Says | Reality |
|---|---|---|
| 5 | "implementation on `feat/product-json-ld-filter` … not a claim that a release has been published" | Merged to `develop` (`edbd637085`, `2b320b68da`) |
| 273 | "24 tests, 228 assertions passed" | 24 test methods exist; the run result is a point-in-time claim, not re-run here |
| 275 | Gate stops at a permission-inventory mismatch (20 vs 19) | Branch-era gate status; not verified here |
| — | Does not say `reviewCount` includes unrated reviews while `ratingValue` averages only rated ones | See issue 1 |
| — | Does not say `review[]` ignores the placed list's own sort / page length / filters | See issue 2 |

---

## Known Issues (recorded, not fixed)

1. **All-unrated reviews produce an invalid rating.** With approved reviews but none rated (possible when star rating is optional or disabled), `summary.total > 0` and `average = 0`, so the node emits `aggregateRating.ratingValue: "0"` against `worstRating: "1"`. `reviewCount` also counts unrated reviews while `ratingValue` averages only rated ones. Gate on rated count (breakdown sum) instead of `total`.
2. **`review[]` does not follow the list the page shows.** It is always newest-first, sized by the store's `reviews_per_page`, unfiltered. A Review List / shortcode / preset with its own `perPage`, `defaultSort` (e.g. Testimonials sorts by rating), `minRating` or `hasMedia` (photo presets) shows different reviews — contrary to the class docblock's "only content the reader can see".
3. **Private products**: the node is emitted for `private`, but the public REST review endpoints require `publish` (see [05-storefront-display.md](05-storefront-display.md)). Harmless for crawlers; inconsistent policy.
