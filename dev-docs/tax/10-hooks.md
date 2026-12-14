# Tax System — Hooks & Extension Points

> See [index.md](README.md) for the full file map.

---

## All Tax Hooks (registered in `TaxModule::register()`)

| Hook | Type | Priority | Args | Handler | Conditional |
|---|---|---|---|---|---|
| `fluent_cart/checkout/prepare_other_data` | ACTION | 9 | 1 | `storeBusinessInfoOnOrder` | Always |
| `fluent_cart/checkout/after_patch_checkout_data_fragments` | FILTER | 10 | 2 | `maybeRerenderEuVatField` | Always |
| `fluent_cart/checkout/b2b_extra_fields` | ACTION | 10 | 1 | `renderTaxField` | Always |
| `wp_ajax_fluent_cart_validate_vat` | ACTION | — | 0 | `handleVatValidation` | Always |
| `wp_ajax_nopriv_fluent_cart_validate_vat` | ACTION | — | 0 | `handleVatValidation` | Always |
| `wp_ajax_fluent_cart_remove_vat` | ACTION | — | 0 | `removeVat` | Always |
| `wp_ajax_nopriv_fluent_cart_remove_vat` | ACTION | — | 0 | `removeVat` | Always |
| `fluent_cart/cart/line_item/footer_start` | ACTION | 10 | 1 | `renderCheckoutLineItemTaxLabel` | Tax enabled |
| `fluent_cart/cart/line_item/after_setup_fee_info` | ACTION | 10 | 1 | `renderCheckoutSetupFeeTaxLabel` | Tax enabled |
| `fluent_cart/cart/line_item/setup_fee_price_info` | ACTION | 10 | 1 | `renderCheckoutSetupFeeTaxTooltip` | Tax enabled |
| `fluent_cart/cart/line_item/after_total` | ACTION | 10 | 1 | `renderCheckoutLineItemTaxTooltip` | Tax enabled |
| `fluent_cart/cart/estimated_total` | FILTER | 10 | 2 | inline | Tax enabled |
| `fluent_cart/checkout/before_patch_checkout_data` | FILTER | 10 | 2 | `maybeRecalculateTaxAmount` | Tax enabled |
| `fluent_cart/cart/tax_behavior` | FILTER | 10 | 2 | inline | Tax enabled |
| `fluent_cart/checkout/before_summary_total` | ACTION | default | 1 | inline | Tax enabled |
| `fluent_cart/checkout/prepare_other_data` | ACTION | 10 | 1 | `prepareOtherData` | Tax enabled |
| `fluent_cart/product/after_price` | ACTION | 10 | 1 | inline | Tax enabled |
| `fluent_cart/product/price_suffix_atts` | FILTER | 10 | 2 | inline | Tax enabled |
| `fluent_cart/cart/cart_data_items_updated` | ACTION | default | 1 | `recalculateTax` | Tax enabled |

---

## `fluent_cart/product/after_price` Payload

```php
[
    'product'       => Product,       // always set
    'variant'       => Variant|null,  // null for variable/grouped product cards and for the
                                       // non-simple price summary (see below)
    'current_price' => int,           // cents
    'scope'         => string,        // 'product_card', 'product_variant_price', 'price_range'
]
```

`scope === 'price_range'` covers two single-product-page cases: the
simple-product main price (one confirmed variant — `variant` is set to it, so
its own `tax_inclusion` override is respected when present) and the
non-simple price summary shown below the gallery (min/max, or a single value
when every variant happens to price the same — `variant` is always `null`
there, since the summary isn't tied to one variant). TaxModule skips suffix
resolution when `scope === 'price_range'` AND `variant` is empty — in
practice this means the non-simple summary (which can span variants with
different `tax_inclusion` settings, so no single value applies) and the rare
case of a simple product with no variant at all. This is deliberate (see PR
#1767/#2271, which reinstated the guard when the suffix mechanism moved to
self-removing transient filters — those need an immediate consumer or they
leak into the next price resolved on the page, and the non-simple summary
was never wired to one). It does not affect a simple product that has its
variant, which is the case this ticket fixes.

---

## Third-Party Extension Filters

### Override EU VAT number validation

```php
apply_filters('fluent_cart/tax/validate_eu_vat_number', null, [
    'country_code' => 'DE',
    'vat_number'   => 'DE123456789',
])
// Return null      → SOAP VIES (default)
// Return array     → treat as successful validation
// Return WP_Error  → forward error to customer
```

### Override B2B detection

```php
apply_filters('fluent_cart/checkout/is_business', $bool, [
    'checkout_data' => $data,
    'order'         => $order,
])
```

### Control tax summary visibility

```php
apply_filters('fluent_cart/tax_summary_should_render', bool $shouldRender, Order $order)
```

---

## Changed Hook Signatures (non-breaking)

```php
// Before (no args)
do_action('fluent_cart/product/after_price');

// After (data array)
do_action('fluent_cart/product/after_price', [
    'product'       => Product,
    'variant'       => Variant|null,
    'current_price' => int,
    'scope'         => 'product_card|product_variant_price|price_range',
]);
// Existing callbacks with 0 args still work (PHP is arg-tolerant)

// Before (1 arg)
add_filter('fluent_cart/product/price_suffix_atts', function($atts) { ... });

// After (2 args)
add_filter('fluent_cart/product/price_suffix_atts', function($atts, $context) { ... }, 10, 2);
// Existing 1-arg callbacks still work
```

---

## Removed Hooks (1.3.28)

| Hook | Replacement |
|---|---|
| `fluent_cart/before_payment_methods` (VAT field render) | `fluent_cart/checkout/b2b_extra_fields` |

Any theme or plugin that hooked into `fluent_cart/before_payment_methods` to modify the VAT field needs to update.
