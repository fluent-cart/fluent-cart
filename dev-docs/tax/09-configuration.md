# Tax System — Configuration & Settings

> See [index.md](README.md) for the full file map.

---

## Global Settings (`wp_options` key `fluent_cart_tax_configuration_settings`)

| Key | Type | Default | Notes |
|---|---|---|---|
| `enable_tax` | bool | `false` | Master tax switch |
| `tax_inclusion` | string | `'excluded'` | `'included'` or `'excluded'` |
| `tax_calculation_basis` | string | `'shipping'` | `'shipping'`, `'billing'`, `'store'` |
| `tax_rounding` | string | `'item'` | `'item'`, `'subtotal'`, `'total'` |
| `price_suffix_included` | string | `''` | Suffix when price is tax-inclusive |
| `price_suffix_excluded` | string | `''` | Suffix when price is tax-exclusive |
| `price_suffix` | string | `''` | **Legacy** — single suffix before the split; used as fallback |
| `checkout_tax_breakdown_display` | string | `'both'` | `'both'`, `'label'`, `'tooltip'` |
| `eu_vat_settings` | array | `{}` | EU VAT config (method, local_reverse_charge, etc.) |
| `store_country` | string | | Injected by `getSettings()`, not stored here |

---

## Per-Variation Tax Settings (`other_info` JSON on `fct_product_variations`)

| Field | Values | Fallback |
|---|---|---|
| `tax_exempt` | `'yes'`, `'no'`, `''` | Missing = charge tax |
| `tax_class` | slug string | Missing = product category or `standard` |
| `tax_inclusion` | `'included'`, `'excluded'`, `''` | Missing = store-level setting |

These are set in the product editor via `VariationTaxClass.vue`. Shipping tax always uses the store-level `tax_inclusion` setting — per-variation does not override it.

---

## Price Suffix Resolution

`TaxModule::resolvePriceSuffix($variant)`:
1. Read `price_suffix_included` and `price_suffix_excluded` from settings
2. Per-variation override via `$variant->other_info['tax_inclusion']`
3. Store-level fallback via `settings['tax_inclusion']`
4. Legacy fallback: if chosen suffix is empty, use `settings['price_suffix']`

Skipped when `scope === 'price_range'` (price-range spans show min–max; suffix would be incorrect).

---

## Jurisdiction Resolution

```
tax_calculation_basis:
  'store'    → locationFor(settings.store_country)
  'shipping' → shipping address if ship_to_different, else billing address
  'billing'  → billing address, else precheckout_estimation_country, else defer
```

---

## EU VAT Settings (`eu_vat_settings` sub-key)

| Key | Values | Notes |
|---|---|---|
| `method` | `'oss'`, `'home'`, `'specific'` | Cross-border collection mode |
| `local_reverse_charge` | `'yes'`, `'no'` | Default `'yes'` since 1.3.28 |
| `home_vat` | string | Store VAT number for home-country mode |
| `oss_vat` | string | VAT number for OSS registrations |
| `excluded_categories` | array | Category IDs exempt from EU VAT |

EU VAT registration rows (per-country rates) are stored in `fct_meta`, not here. See [08-eu-vat.md](08-eu-vat.md).

---

## B2B Checkout Fields Schema

Controlled by `CheckoutFieldsSchema::isVatNumberEnabled()` and individual field visibility flags:

| Field | Admin toggle key | Notes |
|---|---|---|
| Company Name | `show_company_name` | Shown inside B2B section |
| Legal Registration ID | `show_legal_registration_id` | Global new field (1.3.28) |
| VAT/Tax ID | `show_vat_number` | Shown inside B2B section; Apply button only for EU countries |

Toggle visibility is suppressed when all three business fields are disabled in admin settings.
