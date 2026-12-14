# Workflow: Products

Read this when working on products, variations, attributes, stock management, or bundle products.

## Key Files

- `app/Models/Product.php` — WordPress CPT model (uses `posts` table)
- `app/Models/ProductDetail.php` — Product pricing, stock config, variation type
- `app/Models/ProductVariation.php` — SKU, price, stock per variant
- `app/Models/ProductDownload.php` — Downloadable files
- `app/Models/ProductMeta.php` — Thumbnails, integration metadata
- `app/Models/AttributeGroup.php` / `AttributeTerm.php` / `AttributeRelation.php` — Attributes system
- `app/Http/Controllers/ProductController.php` (~42KB, 39 methods) — Largest controller
- `api/Resource/ProductResource.php` (~29KB) — Product business logic
- `api/Resource/ProductVariationResource.php` (~19KB) — Variation business logic
- `api/Resource/ProductDetailResource.php` (~6KB) — Detail business logic
- `app/CPT/FluentProducts.php` — CPT registration
- `app/Modules/StockManagement/StockManagement.php` (~40KB) — Stock tracking

## Product CPT Architecture

Products use the **WordPress posts table** — NOT a custom `fct_*` table:

```php
class Product extends Model
{
    protected $table = 'posts';          // WordPress posts table
    protected $primaryKey = 'ID';        // Not 'id'
    const CREATED_AT = null;             // Uses WordPress timestamps
    const UPDATED_AT = null;
    // Global scope: post_type = 'fluent-products', excludes auto-draft
}
```

**CPT name:** `fluent-products` (registered in `FluentProducts::CPT_NAME`)

**Registered taxonomies:**
- `product-categories`
- `product-tags`
- `product-brands`
- `product_media` (for variant images)

## Product Data Model

```
Product (posts table, CPT: fluent-products)
  ├── ProductDetail (fct_product_details) — 1:1
  │     ├── fulfillment_type: physical|digital|service|mixed
  │     ├── variation_type: simple|simple_variations|advanced_variations
  │     ├── min_price, max_price (auto-calculated from variants)
  │     ├── manage_stock, stock_availability
  │     ├── default_variation_id
  │     ├── default_media (JSON)
  │     └── other_info (JSON): payment_type, times, repeat_interval, trial_days, etc.
  │
  ├── ProductVariation (fct_product_variations) — 1:N
  │     ├── sku (unique), variation_title, variation_identifier
  │     ├── payment_type: onetime|subscription
  │     ├── fulfillment_type: physical|digital|service|mixed
  │     ├── item_price, item_cost, compare_price (all in cents)
  │     ├── Stock: total_stock, on_hold, committed, available
  │     ├── stock_status: in-stock|out-of-stock
  │     ├── item_status: active|inactive
  │     ├── other_info (JSON): subscription details, bundle_child_ids
  │     └── downloadable: true|false
  │
  ├── ProductDownload (fct_product_downloads) — 1:N
  │     ├── download_identifier (unique)
  │     ├── driver: local|s3|google-drive|dropbox
  │     └── settings (JSON): download_limit, download_expiry
  │
  └── ProductMeta (fct_product_meta) — 1:N
        ├── object_type: product_integration|product_thumbnail
        └── meta_value (JSON)
```

## Variation Types

| Type | Value | Description |
|------|-------|-------------|
| Simple | `simple` | Single variant per product |
| Simple Variations | `simple_variations` | Multiple variants, same attributes |
| Advanced Variations | `advanced_variations` | Complex attribute combinations |

## Product Types (by fulfillment + payment)

**Fulfillment types:** `physical`, `digital`, `service`, `mixed`
**Payment types:** `onetime`, `subscription`

Combined product types: simple physical, simple digital, subscription, downloadable, bundle.

## Attributes System

```
AttributeGroup (fct_atts_groups) — e.g., "Color", "Size"
  ├── title, slug, description, settings (JSON)
  └── terms() → HasMany AttributeTerm

AttributeTerm (fct_atts_terms) — e.g., "Red", "Blue", "Small"
  ├── group_id → FK to AttributeGroup
  ├── title, slug, serial (display order)
  └── group() → BelongsTo AttributeGroup

AttributeRelation (fct_atts_relations) — Links terms to products/variations
  ├── group_id, term_id, object_id
  └── Connects to ProductDetail or ProductVariation
```

## Product Relationships

```php
$product->detail()              → HasOne ProductDetail
$product->variants()            → HasMany ProductVariation
$product->downloadable_files()  → HasMany ProductDownload
$product->categories()          → Terms via product-categories taxonomy
$product->tags()                → Terms via product-tags taxonomy
$product->orderItems()          → HasMany OrderItem
$product->integrations()        → HasMany ProductMeta (product_integration)
```

## Price Handling

All prices stored in **cents** (BIGINT):
```php
Helper::toCent($price)      // Display → storage (multiply by 100)
Helper::toDecimal($cents)   // Storage → display (divide by 100)
```

Fields: `item_price`, `item_cost`, `compare_price` on ProductVariation.

`ProductDetail.min_price` and `max_price` are auto-calculated from variants.

## Stock Management

**Module:** `app/Modules/StockManagement/StockManagement.php` (~40KB)

**Stock fields on ProductVariation:**
| Field | Purpose |
|-------|---------|
| `total_stock` | Total quantity received |
| `available` | Free stock = total - on_hold - committed |
| `on_hold` | Reserved for pending orders |
| `committed` | Stock sold/shipped |
| `stock_status` | `in-stock` or `out-of-stock` |
| `manage_stock` | Whether stock tracking is enabled |
| `backorders` | Allow backorders |

**Stock lifecycle hooks:**
| Hook | Action |
|------|--------|
| `fluent_cart/order_created` | available → on_hold |
| `fluent_cart/order_paid` | on_hold → committed |
| `fluent_cart/shipping_status_changed` | Delivered: on_hold → committed |
| `fluent_cart/order_status_changed` | Canceled: restores all |
| `fluent_cart/order_refunded` | committed → available |
| `fluent_cart/order_updated` | Recalc for quantity changes |

## Bundle Products

**Flag:** `ProductDetail.other_info['is_bundle_product'] = 'yes'`
**Child IDs:** `ProductVariation.other_info['bundle_child_ids'] = [ids]`

**Key behaviors:**
- Parent variation uses `BundleChildrenRelation` custom relation
- Purchase validation checks all children are in stock
- Stock management recursively updates children
- `$variation->isBundleChildrenInStock()` checks nested children

## Purchase Validation

```php
$variation->canPurchase($quantity)  // Returns WP_Error|bool
```

Checks:
1. `item_status` is active
2. Product is published
3. Stock is available (if managed)
4. Subscription quantity limits
5. Bundle children stock availability

## ProductController Methods (39 public)

**CRUD:** `index`, `find`, `create`, `update`, `delete`, `duplicate`, `get`
**Pricing:** `getPricingWidgets`, `updateProductDetail`
**Variants:** `updateVariantOption`, `searchVariantByName`, `searchProductVariantOptions`, `findSubscriptionVariants`, `fetchVariationsByIds`
**Taxonomy:** `syncTaxonomyTerms`, `deleteTaxonomyTerms`, `addProductTerms`, `getProductTermsList`, `getProductTermListByParent`
**Bundles:** `getBundleInfo`, `saveBundleInfo`
**Upgrade paths:** `getUpgradeSettings`, `saveUpgradeSetting`, `deleteUpgradePath`, `updateUpgradePath`, `getUpgradePaths`
**Stock:** `updateInventory`, `updateManageStock`
**Tax/Shipping:** `updateTaxClass`, `removeTaxClass`, `updateShippingClass`, `removeShippingClass`
**Bulk:** `handleBulkActions`
**Other:** `searchProductByName`, `fetchProductsByIds`, `createDummyProducts`, `getMaxExcerptWordCount`, `updateLongDescEditorMode`, `getRelatedProducts`

## Product Resource API

**File:** `api/Resource/ProductResource.php` (~29KB)

```php
ProductResource::create($data)
  → Creates WP post + ProductDetail + initial variant + gallery images

ProductResource::update($product, $postId)
  → Updates post data, variants, details
  → Batch updates variants, price conversions to cents
  → Dispatches StockChanged event

ProductResource::delete($postId)
  → Checks for pending orders
  → Cascades: variants, detail, downloads, licenses, taxonomies

ProductResource::syncVariantOption($productId, $data)
  → Syncs attribute-based variant matrix
  → Creates/deletes variants based on attribute combinations
```

## Query Scopes

```php
Product::published()                    // WHERE post_status = 'publish'
Product::adminAll()                     // Admin-visible statuses
Product::byVariantTypes('subscription') // Filter by payment/fulfillment type
Product::bundle()                       // Bundle products only
Product::nonBundle()                    // Non-bundle products
Product::filterByTaxonomy($taxonomies)  // Filter by categories/tags
Product::cartable()                     // Non-licensed, non-subscription variants
```

## Common Tasks

### Adding a new product field
1. Add column to `ProductDetail` or `ProductVariation` migration (or use `other_info` JSON)
2. Add to model's `$fillable` array
3. Update `ProductResource::create()` and `update()` to handle the field
4. Update controller method if new endpoint needed
5. Add to frontend form component

### Working with product images
- Gallery images stored in `wp_postmeta` (key: `fluent-products-gallery-image`)
- Variant images stored in `ProductMeta` (object_type: `product_thumbnail`)
- Featured media via `ProductDetail.default_media` (JSON)
