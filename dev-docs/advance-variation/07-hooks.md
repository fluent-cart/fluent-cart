# Advanced Variations — Hooks & Extension Points

> Last updated: 2026-06-23

All hooks below are registered in the **free** plugin, in `AdvancedVariationHandler::register()` and `AttributesHandler::register()`. No Pro gate.

---

## All Hooks

| Hook | Type | Where fired | Payload |
|---|---|---|---|
| `fluent_cart/variation_types` | FILTER | `Helper::getVariationTypes()` | `['simple' => '…', 'simple_variations' => '…', 'advanced_variations' => '…']` |
| `fluent_cart/product/get_response_data` | FILTER | `ProductController::get` (`ProductController.php:594`) | `['product' => array, …]` full product payload |
| `fluent_cart/product/variant_save_data` | FILTER | `ProductResource::syncProductData`, per-variant (`ProductResource.php:281`) | `($variant, $postId)` |
| `fluent_cart/product/variant_option_sync` | FILTER | `ProductResource::syncVariantOption` (`ProductResource.php:514`) | `['product_id' => int, 'data' => array, 'handled' => bool, 'response' => mixed]` |
| `fluent_cart/product/gallery_variation_data` | FILTER | `ProductRenderer` gallery render (`ProductRenderer.php:428`) | `($data, $product)` |
| `fluent_cart/product/render_advanced_variation` | FILTER | `ProductRenderer` storefront render (`ProductRenderer.php:311`) | `['rendered' => bool, 'product' => Product, 'selector_style' => string]` |
| `fluent_cart/product/single/before_variant_item` | ACTION | renderer, per attribute group (`AdvancedVariationRenderer.php:221`, `ProductRenderer.php`) | `['product' => Product, 'group' => Group, 'scope' => 'attribute_selector_group']` |
| `fluent_cart/product/single/after_variant_item` | ACTION | renderer, per attribute group (`AdvancedVariationRenderer.php:237`) | `['product' => Product, 'group' => Group, 'scope' => 'attribute_selector_group']` |
| `fluent_cart/advanced_variation/asset_page_types` | FILTER | asset enqueue (`AdvancedVariationHandler.php:161`) | `['single_product', 'shop', 'product_taxonomy']` |
| `fluent_cart/advanced_variation/enqueue_assets` | ACTION | Gutenberg blocks / product purchase surfaces | none |
| `fluent_cart/after_migrate` | ACTION | `DBMigrator::migrate()` | none — triggers `AttributeSeeder::seed()` |
| `fluent_cart/loading_app` | ACTION | admin bootstrap | none — enqueues `attributes/attributes.js` |
| `fluent_cart/admin_submenu_added` | ACTION | menu handler | none — adds the `↳ Attributes` submenu |
| `fluent_cart/admin_filter_options` | FILTER | admin table config | `($filterOptions, $args)` — adds `attr_groups_filter_options` / `attr_terms_filter_options` |
| `fluent_cart/admin_table_saved_views` | FILTER | admin table config | `($tableConfig, $args)` — adds `attr_groups_table` / `attr_terms_table` |
| `fluent_cart/product/variants_updated` | ACTION | `ProductVariationController::groupBulkUpdate` (after commit) | `['post_id' => int, 'variants' => array]` |

---

## Key payload shapes

### `fluent_cart/variation_types`

Registers the `advanced_variations` type directly — **no Pro gate**:

```php
add_filter('fluent_cart/variation_types', function ($types) {
    $types[Helper::PRODUCT_TYPE_ADVANCE_VARIATION] = __('Advanced Variations', 'fluent-cart');
    return $types;
});
// $types: ['simple' => '…', 'simple_variations' => '…', 'advanced_variations' => 'Advanced Variations']
```

### `fluent_cart/product/get_response_data`

Fired by `ProductController::get`. The handler only acts when the product is an advanced-variation product, then runs it through `AdvancedVariationService::hydrateProductData`:

```php
add_filter('fluent_cart/product/get_response_data', function ($payload) {
    $product       = Arr::get($payload, 'product', []);
    $variationType = Arr::get($product, 'detail.variation_type');
    if ($variationType !== Helper::PRODUCT_TYPE_ADVANCE_VARIATION) {
        return $payload; // untouched for other product types
    }
    $payload['product'] = AdvancedVariationService::hydrateProductData($product);
    return $payload;
});
```

### `fluent_cart/product/variant_save_data`

Declared 2-arg `($variant, $postId)` to match the `apply_filters` site contract. `$postId` is intentionally unused. The handler strips the derived `attr_map` field before save:

```php
add_filter('fluent_cart/product/variant_save_data', function ($variant, $postId) {
    // attr_map is hydrated from AttributeRelation — NOT a column on fc_product_variations.
    unset($variant['attr_map']);
    return $variant;
}, 10, 2);
```

### `fluent_cart/product/variant_option_sync`

Mediated handoff: the filter site (`ProductResource::syncVariantOption`) seeds the payload, the handler claims it by setting `handled = true` and putting the result in `response`. The site returns `response` when `handled` is truthy, otherwise it returns an "Illegal data provided" error.

```php
// Site (ProductResource.php:514)
$result = apply_filters('fluent_cart/product/variant_option_sync', [
    'product_id' => (int) $productId,
    'data'       => $data,
    'handled'    => false,
    'response'   => null,
]);
if (!empty($result['handled'])) {
    return $result['response'];
}

// Handler (only for advanced_variations)
add_filter('fluent_cart/product/variant_option_sync', function ($payload) {
    $data = Arr::get($payload, 'data', []);
    if (Arr::get($data, 'variation_type') !== Helper::PRODUCT_TYPE_ADVANCE_VARIATION) {
        return $payload;
    }
    $productId = (int) Arr::get($payload, 'product_id');
    $payload['handled']  = true;
    $payload['response'] = AdvancedVariationService::syncVariantOption($productId, $data);
    return $payload;
});
```

### `fluent_cart/product/render_advanced_variation`

Storefront server-side render. The renderer echoes HTML directly; the `apply_filters` site captures that output around the call. `render()` returns `true` only when it actually emitted markup (it no-ops for a product switched to advanced variations before its attributes are configured), and that bool is propagated into `rendered` so core skips its default block when we rendered and falls through when we didn't.

```php
add_filter('fluent_cart/product/render_advanced_variation', function ($context) {
    $product       = Arr::get($context, 'product');
    $selectorStyle = Arr::get($context, 'selector_style', 'auto');
    if ($product) {
        $context['rendered'] = (new AdvancedVariationRenderer($product))->render($selectorStyle);
    }
    return $context;
});
// $context in: ['rendered' => false, 'product' => Product, 'selector_style' => 'auto'|...]
```

### `fluent_cart/product/single/before_variant_item` / `after_variant_item`

Fired once per attribute group as the renderer walks the selector. Single array payload:

```php
do_action('fluent_cart/product/single/before_variant_item', [
    'product' => $this->product,
    'group'   => $group,
    'scope'   => 'attribute_selector_group',
]);
```

### `fluent_cart/product/gallery_variation_data`

2-arg `($data, $product)`. Builds two maps for the gallery renderer and merges them into `$data`:

- `variant_term_map` — `variantId => primary-visual-term ID` (first `color`/`image`-type group)
- `variant_first_media_map` — `variantId => ['id' => int, 'url' => string]` (variant's first image)

Returns `$data` unchanged if `attribute_config` is empty or has no `color`/`image` group.

### `fluent_cart/advanced_variation/asset_page_types`

```php
$advVariationAssetPages = apply_filters(
    'fluent_cart/advanced_variation/asset_page_types',
    ['single_product', 'shop', 'product_taxonomy']
);
```

Gates the `wp_enqueue_scripts` registration of `advanced-variations.scss` and `advanced-variation-public.js` to those FC page types (compared against `TemplateService::getCurrentFcPageType()`). Add a page type here to enqueue the selector assets in a custom context.

### `fluent_cart/advanced_variation/enqueue_assets`

No payload. Fired from every product purchase surface (Shop, Product List, Carousel, Related Products, Product Info, Buy Section, product shortcodes, quick-view modal). The handler registers the selector CSS + JS, guarded by a static `$enqueued` flag so it only registers once per request even when fired multiple times.

### `fluent_cart/product/variants_updated`

Fired by `ProductVariationController::groupBulkUpdate()` after the DB transaction commits successfully. Use this to invalidate caches, trigger re-indexing, or run post-save side effects across a batch of variants.

```php
add_action('fluent_cart/product/variants_updated', function ($payload) {
    $postId   = Arr::get($payload, 'post_id');   // int — parent product ID
    $variants = Arr::get($payload, 'variants');   // array of updated rows (each includes 'id' + changed columns)
    // e.g. clear a product cache keyed on $postId
});
```

`variants` contains only the rows that were actually written (rows where no fields changed are excluded). Each entry includes `id` and whatever columns were part of the update (e.g. `item_price`, `compare_price`, `stock_status`, `other_info`, `updated_at`).

---

## Common pitfalls

- **Never assume `fluent_cart/product/variant_save_data` passes `attr_map`.** The handler `unset()`s `attr_map` from the variant before save — it is hydrated from `AttributeRelation`, not a column on `fc_product_variations`. A callback reading `$variant['attr_map']` will find it gone.
- **`fluent_cart/advanced_variation/enqueue_assets` may fire multiple times per request.** It is broadcast from many surfaces; the handler uses a static `$enqueued` guard so registration is idempotent. Your own callback on this hook should be re-entrant for the same reason.
- **`fluent_cart/product/variant_option_sync` must set `$payload['handled'] = true`** to short-circuit the default sync. If you produce a `response` but leave `handled` falsy, the site ignores your response and returns an "Illegal data provided" error.
