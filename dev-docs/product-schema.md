# Product Schema

FluentCart generates a Schema.org Product JSON-LD node on single product pages. It describes the product, its active offers, assigned brands, and eligible reviews using current store data.

This document describes the implementation on `feat/product-json-ld-filter`. The new filters and schema extensions documented here are not a claim that a release has been published.

## Why this was added

The original Product schema implementation exposed the whole node through a review-named filter and represented subscription prices without billing units. Stores also needed a direct way to disable FluentCart schema when another provider manages it.

The changes add:

- Global or per-product schema enable/disable control.
- A clearly named filter for customizing or replacing the complete Product node.
- Subscription billing units and finite payment durations on each offer.
- VAT inclusion based on existing tax configuration and variation overrides.
- Brand nodes from the existing product brand taxonomy.

The original review filter remains compatible. There is no new store setting and no new database table, column, or stored schema payload.

## Architecture and render flow

| Component | Responsibility |
|---|---|
| [`TemplateActions`](../app/Modules/Templating/TemplateActions.php) | Registers `renderProductJsonLd()` on `wp_head` and limits automatic rendering to single `fluent-products` pages. |
| [`ProductSchema`](../app/Services/Schema/ProductSchema.php) | Builds the Product array and renders the JSON-LD script. |
| [`ProductVariation`](../app/Models/ProductVariation.php) | Supplies prices, subscription terms, SKU, stock and variation tax overrides. |
| `fluent_cart_tax_configuration_settings` option | Supplies pricing flags directly, using the same defaults as `TaxModule`, without loading VAT registrations. |
| [`ProductReviewService`](../app/Services/ProductReviewService.php) | Supplies the maintained product rating summary. |
| [`ProductReviewRenderer`](../app/Services/Renderer/ProductReviewRenderer.php) | Supplies review visibility rules shared with the page. |
| [`FluentProducts`](../app/CPT/FluentProducts.php) | Registers the existing `product-brands` taxonomy. |

```text
wp_head
  → TemplateActions::renderProductJsonLd()
  → Single product page and valid page ID?
  → ProductSchema::render(postId)
  → ProductSchema::get(postId)
      → schema_enabled filter
      → Product visibility checks
      → Active variations, price bounds and eligible rating summary
      → Nothing to sell and no visible reviews? Return []
      → Product fields, brands, offers and reviews
      → product/json_ld filter
      → Legacy review/json_ld filter
  → Empty result? Render nothing
  → Otherwise render one application/ld+json script
```

`get()` returns an array. `render()` serializes it with `wp_json_encode()` and `JSON_HEX_TAG | JSON_HEX_AMP`, preventing text values from closing the script tag.

The node is assembled on each request, using normal WordPress/model data access and caches. Updates to prices, terms, brands or approved reviews are reflected when the page is regenerated. External page caches may require their normal invalidation.

## Default Product fields

| Field | Source and behavior |
|---|---|
| `@context` | `https://schema.org`. |
| `@type` | `Product`. |
| `name` | Product post title, converted to plain text. |
| `url` | Product permalink. |
| `description` | Product excerpt, otherwise a stripped and shortened content excerpt. Omitted when empty. |
| `image` | First gallery image, otherwise the first available variation thumbnail. Omitted when unavailable. |
| `sku` | Included at Product level only when a single active variation represents the product and has an SKU. |
| `brand` | Assigned `product-brands` terms. One term becomes one `Brand` object; multiple terms become an array. |
| `offers` | One `Offer`, or an `AggregateOffer` containing variation offers. |
| `aggregateRating` | Eligible visible review summary, when there are reviews. |
| `review` | Eligible individual reviews, capped to the displayed page length and at most 20. |

Names and descriptions use the service's text normalization: strip HTML tags, decode HTML entities and trim whitespace.

### Visibility

- Automatic output runs only on single FluentCart product pages.
- Missing products, draft/pending products and password-protected products requiring a password produce no schema.
- Published and private products pass the service's status check; normal WordPress page access still governs private pages.
- A product with neither active offers nor eligible reviews produces no schema.
- Disabling reviews removes review-related fields, not the product's offers.

## Offers and availability

Active variations are ordered by `serial_index`, then ID. A single variation produces an `Offer`. Multiple variations produce an `AggregateOffer` with `lowPrice`, `highPrice`, `offerCount`, and nested offers.

Each offer includes the product URL, price, currency and availability. Variation name is added for multi-variation products; an SKU is included when present.

Prices are decimal strings in the store currency. Stored amounts are in cents: `700` becomes `"7.00"`. Schema amounts are not cents or localized display strings. Zero-decimal currencies use the existing zero-decimal formatting behavior.

At most 100 variations are expanded into nested offers. Aggregate bounds and count still cover all active variations.

Availability follows stock management:

- With stock management disabled, offers are marked `InStock`.
- With it enabled, product and variation stock must permit sale.
- Bundle availability considers child variations, loaded in a batch.

## Subscription billing details

A subscription offer gets a `priceSpecification` of type `UnitPriceSpecification`. Its price and currency match the parent offer's recurring item price.

Schema resolves intervals through `Helper::getAvailableSubscriptionIntervalMaps()`, the same helper used by frontend subscription terms. The map includes changes made through `fluent_cart/available_subscription_interval_options`. Schema then converts the resolved unit into machine-readable units; localized frontend labels are not used as `unitCode` values.

| Stored `repeat_interval` | Frontend mapped unit | `referenceQuantity.value` / `billingIncrement` | `unitCode` |
|---|---|---:|---|
| `daily` | `day` | 1 | `DAY` |
| `weekly` | `week` | 1 | `WEE` |
| `monthly` | `month` | 1 | `MON` |
| `quarterly` | `quarter` | 3 | `MON` |
| `half_yearly` | `half_year` | 6 | `MON` |
| `yearly` | `year` | 1 | `ANN` |

`referenceQuantity` states the period purchased by the price. `billingIncrement` gives the billing increment in the indicated unit.

For finite plans where `other_info.times > 0`, `billingDuration` is the interval quantity multiplied by the number of payments. For example, four quarterly payments produce `billingDuration: 12` with `unitCode: MON`.

For ongoing subscriptions (`times` is zero), `billingDuration` is omitted. It must not incorrectly describe an ongoing monthly subscription as a one-month contract. Custom interval aliases mapped to a supported frontend unit receive the same schema billing fields. Intervals with unrecognized units retain the price specification but omit inferred billing units, reference quantity and duration; extensions can supply these through the Product filter.

Example price specification for an ongoing €7 monthly subscription with tax-inclusive pricing:

```json
{
  "@type": "UnitPriceSpecification",
  "price": "7.00",
  "priceCurrency": "EUR",
  "valueAddedTaxIncluded": true,
  "unitCode": "MON",
  "billingIncrement": 1,
  "referenceQuantity": {
    "@type": "QuantitativeValue",
    "value": 1,
    "unitCode": "MON"
  }
}
```

Trial timing and signup fees are not currently modeled as separate price components. Aggregate price ranges remain ranges of stored variation amounts; they do not normalize monthly and yearly prices to a shared period.

See [Schema.org UnitPriceSpecification](https://schema.org/UnitPriceSpecification) for field semantics.

## VAT inclusion

When tax is enabled, each offer's price specification includes a boolean `valueAddedTaxIncluded`:

1. Use variation `other_info.tax_inclusion` if it is `included` or `excluded`.
2. Otherwise use the effective store `tax_inclusion` setting from `fluent_cart_tax_configuration_settings` (default: `included`, matching `TaxModule`).
3. Emit `true` for included and `false` otherwise.

When tax is disabled, omit the VAT flag. Do not infer inclusion from inactive settings.

One-time offers receive a `PriceSpecification` when tax is enabled. Subscription offers use `UnitPriceSpecification` with the same VAT rules. One-time offers without active tax do not need a price specification.

This describes whether tax is included in the stored offer price. It does not calculate a visitor-specific tax amount, apply VAT-number exemptions or reverse-charge adjustments, or change checkout prices.

## Brand data

`brandNodes()` reads the product's assigned `product-brands` terms through `get_the_terms()`. Each nonempty normalized term name becomes:

```json
{
  "@type": "Brand",
  "name": "Acme"
}
```

Only assigned terms are included. Unassigned terms and taxonomy ancestors are not automatically added. No brand is inferred from the store name. Missing terms, a term lookup error, or no usable brand names cause the field to be omitted.

The Product data filter runs after brands are populated and can change or remove them.

## Filters

Register snippets in a custom plugin, code snippets plugin, or child theme before `wp_head` runs. The examples below are alternatives; do not install every example together.

### Enable or disable: `fluent_cart/product/schema_enabled`

Runs at the start of `ProductSchema::get()`, before loading product, offer and review data.

| Argument | Type | Meaning |
|---|---|---|
| `$enabled` | boolean | Defaults to `true`. Return `false` to skip all schema generation. |
| `$context` | array | Contains integer `post_id`. |

Disable FluentCart Product schema globally:

```php
add_filter('fluent_cart/product/schema_enabled', '__return_false');
```

Disable only product ID 123, preserving other callbacks' decisions:

```php
add_filter('fluent_cart/product/schema_enabled', function ($enabled, $context) {
    return $context['post_id'] === 123 ? false : $enabled;
}, 10, 2);
```

Allow schema only for selected products:

```php
add_filter('fluent_cart/product/schema_enabled', function ($enabled, $context) {
    return $enabled && in_array($context['post_id'], [123, 456], true);
}, 10, 2);
```

An enabled result still respects the service's product visibility and data checks. Disabling affects FluentCart output only, not JSON-LD from other plugins.

### Customize data: `fluent_cart/product/json_ld`

Runs after the default Product node is assembled. It controls the entire node, including offers, brands and reviews.

| Argument | Type | Meaning |
|---|---|---|
| `$schema` | array | The complete default Product node. Return the modified or replacement array. |
| `$context` | array | Contains integer `post_id` and `summary`, the visible review rating summary. |

The summary contains `total`, `average` and `breakdown`; when reviews are hidden, these are zero, zero and an empty array respectively.

Customize a brand for one product:

```php
add_filter('fluent_cart/product/json_ld', function ($schema, $context) {
    if ($context['post_id'] === 123) {
        $schema['brand'] = [
            '@type' => 'Brand',
            'name' => 'Custom Brand',
        ];
    }

    return $schema;
}, 10, 2);
```

The callback may replace the complete array. Return an array containing the intended `@context`, `@type` and product data; do not return an encoded JSON string or a script tag. FluentCart handles serialization and rendering. Use accurate values matching the product page.

Suppress the generated node through the data filter:

```php
add_filter('fluent_cart/product/json_ld', '__return_empty_array');
```

Prefer `schema_enabled` for disabling: it avoids building the node. The data filter only runs when the service has a Product node to emit, so it cannot create output for products rejected by earlier checks.

### Legacy compatibility: `fluent_cart/review/json_ld`

The legacy hook still receives the entire Product node and the same context. Existing snippets continue to work. `ProductSchema::FILTER_HOOK` retains this legacy name for existing integrations.

Execution order:

1. `fluent_cart/product/schema_enabled`
2. Default schema generation, if enabled and eligible
3. `fluent_cart/product/json_ld`
4. `fluent_cart/review/json_ld`
5. Render the resulting array if nonempty

The legacy data filter runs last, regardless of priorities registered on the new hook. It can override earlier modifications, including repopulating an empty array. Use the enable filter when output must be disabled before any data filters run. Avoid registering the same customization on both data hooks unless running it twice is intentional.

## SEO-plugin coexistence

There is no automatic SEO-provider detection in this implementation. If another provider already emits the intended Product schema, disable FluentCart's output with `schema_enabled` globally or for those products.

The existence of an active SEO plugin alone does not establish that it emits Product schema for FluentCart pages. Inspect actual page output when deciding which provider should own it.

## Verification

Regression coverage lives in [`ProductSchemaTest.php`](../tests/codeception/Integration/Services/ProductSchemaTest.php).

It covers the default Product output, visibility, reviews, prices, stock and bundles, plus:

- Global-capable and per-product enable control, including re-enabling through a later callback.
- Both data filters, shared context, execution order and suppression.
- All six subscription intervals, finite durations and unknown custom intervals.
- VAT inclusion defaults, variation overrides and disabled tax, without querying VAT registrations.
- Brand assignment, multiple brands, removal, name normalization and filter overrides.

Latest focused run for this implementation: **24 tests, 228 assertions passed**.

The full `npm test` gate currently stops at an existing permission-inventory mismatch: expected 20 public exemptions, found 19. This needs resolution before the complete gate is green.

For manual verification, view a product page's source and inspect the `application/ld+json` script. Check subscriptions with different intervals, tax-inclusive and tax-exclusive variations, products with and without assigned brands, and the disable/customization snippets. Purge page cache when necessary. Validate representative output with the [Schema.org validator](https://validator.schema.org/); valid Schema.org data does not guarantee a particular search-result presentation.
