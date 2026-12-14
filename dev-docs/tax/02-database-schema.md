# Tax System — Database Schema

> All amounts are stored as integers in the **smallest currency unit** (cents). All timestamps are UTC.
> See [index.md](README.md) for the full file map.

---

## `fct_tax_classes` — Tax Class (Profile) Definitions

| Column | Type | Nullable | Default | Notes |
|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | NO | AUTO_INCREMENT | PK |
| `title` | VARCHAR(192) | YES | NULL | Display name (e.g. "Standard", "Reduced") |
| `slug` | VARCHAR(100) | YES | NULL | UNIQUE. Auto-generated from title. Protected slugs: `standard`, `reduced`, `zero` |
| `meta` | JSON | YES | NULL | `{categories: [term_taxonomy_id, ...], priority: int}` |
| `created_at` | DATETIME | YES | NULL | |
| `updated_at` | DATETIME | YES | NULL | |

**Indexes:** `UNIQUE (slug)`

**Default seed:** One row: `slug='standard'`, `title='Standard'`

**`meta` shape:**
```json
{
  "categories": [137, 245],
  "priority": 10
}
```
`categories` = WP `term_taxonomy_id` values. When a product belongs to one of these categories, this tax class is used automatically.

**Limits:** Maximum 6 tax classes enforced. Deleting a class migrates all references (products, variations, EU registrations, overrides, rates) to Standard before deleting.

---

## `fct_tax_rates` — Rate Rows per Class + Location

| Column | Type | Nullable | Default | Notes |
|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | NO | AUTO_INCREMENT | PK |
| `class_id` | BIGINT UNSIGNED | NO | | FK → `fct_tax_classes.id` |
| `country` | VARCHAR(45) | YES | NULL | ISO alpha-2 (e.g. `DE`, `US`). `EU` for EU group rows. |
| `state` | VARCHAR(45) | YES | NULL | ISO state code or empty for country-level |
| `city` | VARCHAR(45) | YES | NULL | City name or empty |
| `postcode` | TEXT | YES | NULL | Comma-separated list or `-` range (e.g. `9300-9399`) |
| `rate` | VARCHAR(45) | YES | NULL | Tax rate percentage (stored as string, used as float) |
| `name` | VARCHAR(45) | YES | NULL | Display label (e.g. "VAT", "GST") |
| `group` | VARCHAR(45) | YES | NULL | Region group code (e.g. `EU`, `AS`, `NA`) |
| `priority` | INT UNSIGNED | YES | 1 | Sort order for compound tax stacking |
| `is_compound` | TINYINT UNSIGNED | YES | 0 | 1 = compound (stacks on previously-applied tax) |
| `for_shipping` | DECIMAL(10,2) | YES | NULL | If set, overrides `rate` for shipping tax calc. `0` = zero shipping tax. `NULL` = inherit from `rate`. |
| `for_order` | TINYINT UNSIGNED | YES | 0 | Reserved; not used in active calc path |

**Indexes:** `(class_id)`, `(priority)`

**Lookup query at calc time:**
```sql
SELECT * FROM fct_tax_rates
WHERE class_id = ?
  AND country = ?
  AND (state = ? OR state IS NULL OR state = '')
  AND (city = ? OR city IS NULL OR city = '')
  AND (postcode LIKE ? OR postcode IS NULL OR postcode = '')
ORDER BY priority ASC
```
The calculator applies override specificity-scoring before this query for product-category overrides.

> **Note:** `for_shipping` changed from `TINYINT` (boolean) to `DECIMAL(10,2)` (percentage) in the 1.3.28 upgrade. The migration auto-converted old `for_shipping=1` → `NULL`.

---

## `fct_order_tax_rate` — Per-Order Per-Rate Tax Record

Written once at order placement. Original rows are never mutated (future refund rows will use `adjustment_type`).

| Column | Type | Nullable | Default | Notes |
|---|---|---|---|---|
| `id` | BIGINT(20) UNSIGNED | NO | AUTO_INCREMENT | PK |
| `order_id` | BIGINT(20) UNSIGNED | NO | | FK → `fct_orders.id` |
| `tax_rate_id` | BIGINT(20) UNSIGNED | NO | | FK → `fct_tax_rates.id`. Sentinel value `0` when no rate configured but tax module ran. |
| `shipping_tax` | BIGINT | YES | NULL | Shipping portion of tax (cents) |
| `order_tax` | BIGINT | YES | NULL | Product/item portion of tax (cents) |
| `total_tax` | BIGINT | YES | NULL | `shipping_tax + order_tax` |
| `meta` | JSON | YES | NULL | Audit snapshot (see shape below) |
| `filed_at` | DATETIME | YES | NULL | Tax filing timestamp |
| `created_at` | DATETIME | YES | NULL | |
| `updated_at` | DATETIME | YES | NULL | |

**Unique constraint:** `(order_id, tax_rate_id)` — prevents duplicate rows per rate.

**`meta` shape (current):**
```json
{
  "inclusive":                          true,
  "tax_country":                        "DE",
  "store_vat_number":                   "DE123456789",
  "vat_reverse":                        { "vat_number": "FR12345", "country": "FR", "name": "ACME SA", "valid": true },
  "rates":                              [...],
  "label":                              "VAT",
  "rate_percent":                       19.0,
  "is_compound":                        false,
  "reverse_charge_original_tax_total":  1900,
  "reverse_charge_original_shipping_tax": 380,
  "reverse_charge_price_mode":          "fixed"
}
```

> `vat_reverse` in `meta` is a **legacy field** — migrated to `fct_order_meta.business_info` by `OrderMetaMigrator`. New orders write to `business_info` only.

**Zero-rate sentinel row:** When `$taxLines` is empty (e.g. no configured rates), `persistTaxRates()` inserts one row with `tax_rate_id=0`, `total_tax=0`. This signals "tax module ran, zero result" vs. "tax module never ran".

---

## `fct_orders` — Tax Columns

| Column | Type | Default | Notes |
|---|---|---|---|
| `tax_total` | BIGINT | 0 | Total tax for all rates (cents) |
| `shipping_tax` | BIGINT | 0 | Shipping tax (cents) |
| `tax_behavior` | TINYINT(1) | 0 | **0** = no tax, **1** = exclusive, **2** = inclusive, **3** = mixed |
| `discount_tax` | BIGINT | 0 | Tax on discounted amounts (reserved) |

`tax_behavior` meanings:
- `0` — tax not applied (tax disabled or exempt order)
- `1` — prices are exclusive of tax (tax added on top)
- `2` — prices are inclusive of tax (tax baked into price)
- `3` — mixed: some items inclusive, some exclusive

---

## `fct_order_items` — Tax Columns

| Column | Type | Default | Notes |
|---|---|---|---|
| `tax_amount` | BIGINT | 0 | Per-line-item tax total (cents) |
| `line_meta` | JSON | NULL | Contains `tax_config` (see shape below) |

**`line_meta.tax_config` shape (per order item):**
```json
{
  "inclusive": true,
  "rates": [
    {
      "rate_id":        1,
      "label":          "VAT",
      "tax_amount":     1900,
      "recurring_tax":  1900,
      "rate":           19.0,
      "rate_percent":   19.0,
      "for_shipping":   null,
      "country":        "DE",
      "is_compound":    false,
      "taxable_amount": 10000
    }
  ]
}
```
`recurring_tax` is present only for subscription line items.

---

## `fct_order_meta` — Business Info (Tax Identity)

| Column | Type | Notes |
|---|---|---|
| `order_id` | BIGINT | FK → `fct_orders.id` |
| `meta_key` | VARCHAR(192) | Key identifier |
| `meta_value` | LONGTEXT | JSON-encoded |

**Tax-related `meta_key` values:**

| `meta_key` | Status | Shape |
|---|---|---|
| `business_info` | **Current** | See below |
| `fee_tax_lines` | **Current** | Per-fee tax breakdown array |
| `vat_tax_id` | **Legacy** | Plain string VAT number — migrated to `business_info.tax_number` by `OrderMetaMigrator` |

**`business_info` JSON shape:**
```json
{
  "company_name":               "Acme GmbH",
  "legal_registration_id":      "HRB 123456",
  "tax_number":                 "DE123456789",
  "tax_number_validated":       true,
  "tax_number_country":         "DE",
  "tax_number_name":            "ACME GMBH",
  "reverse_charge_declaration": "I confirm reverse charge applies."
}
```

| Field | Source in `checkout_data` | Presence |
|---|---|---|
| `company_name` | `form_data.billing_company_name` | Optional |
| `legal_registration_id` | `form_data.billing_legal_registration_id` | Optional |
| `tax_number` | `tax_data.vat_number` | Optional |
| `tax_number_validated` | `true` when `tax_data.valid === true` (EU VIES) | Optional |
| `tax_number_country` | `tax_data.country` (EU-validated only) | Optional |
| `tax_number_name` | `tax_data.name` (EU-validated only) | Optional |
| `reverse_charge_declaration` | `tax_data.declaration_note`; fallback: `fct_vat_declaration_note` POST field | Optional |

Written at **priority 9** on `fluent_cart/checkout/prepare_other_data` — before `persistTaxRates()` at priority 10 — and unconditionally for every order.

**`fee_tax_lines` shape:**
```json
[
  { "label": "Processing Fee", "tax_amount": 40, "inclusive": false }
]
```
Written by `CheckoutProcessor` from `cart.checkout_data.tax_data.fee_tax_lines`. Empty array for fee-less orders and orders placed before this feature.

---

## `fct_meta` — Generic Meta (Country Toggles + EU Registrations)

| Column | Type | Notes |
|---|---|---|
| `object_type` | VARCHAR(50) | Namespace |
| `object_id` | BIGINT | `0` for non-entity rows |
| `meta_key` | VARCHAR(192) | Identifier |
| `meta_value` | LONGTEXT | JSON |

### Country tax toggles (`object_type = 'tax'`)

| `meta_key` | `meta_value` | Meaning |
|---|---|---|
| `fluent_cart_tax_enabled_{COUNTRY}` | `{"enabled":0}` | Disable tax collection for this country |
| `fluent_cart_tax_enabled_EU` | `{"enabled":0}` | Disable all EU tax collection |

- Missing row = enabled (default)
- Only explicit `0` disables
- Re-enabling **deletes** the row (never writes `{"enabled":1}`)
- All EU countries normalize to `EU` key

### EU VAT registrations (`object_type = 'eu_vat_registration'`)

| Field | Value |
|---|---|
| `meta_key` | Country code uppercase (e.g. `DE`) |
| `object_id` | `0` |
| `meta_value` | `{country, vat, rates: {slug: {rate, label}}, tax_label}` |

```json
{
  "country":    "DE",
  "vat":        "DE123456789",
  "tax_label":  "USt",
  "rates": {
    "standard": { "rate": 19, "label": "Standard" },
    "reduced":  { "rate": 7,  "label": "Reduced" }
  }
}
```

Legacy registrations stored a single `rate` at the root level (no `rates` map). `getRatesFromRegistrations()` falls back to the root `rate` when `taxClassSlug === 'standard'` and `rates` is absent.

**Added in DB v1.0.41** — migrated from `wp_options` blob by `EuVatRegistrationMigrator`.

### Product-category tax overrides (`object_type = 'tax_override'`)

| Field | Value |
|---|---|
| `meta_key` | `product_category_override` |
| `object_id` | WP `term_taxonomy_id` |
| `meta_value` | `{country, state, city, postcode, category_id, category_name, tax_label, rate, class_id, override_state_tax}` |

```json
{
  "country":            "BD",
  "state":              "BD-60",
  "city":               "Sylhet",
  "postcode":           "",
  "category_id":        137,
  "category_name":      "Menswear",
  "tax_label":          "Menswear Tax",
  "rate":               5,
  "class_id":           1,
  "override_state_tax": "yes"
}
```

---

## `fct_subscriptions` — Tax Columns

| Column | Type | Default | Notes |
|---|---|---|---|
| `initial_tax_total` | BIGINT UNSIGNED | 0 | Tax on signup fee (cents) |
| `recurring_tax_total` | BIGINT UNSIGNED | 0 | Tax per billing cycle (cents) |

`recurring_total` includes `recurring_tax_total` when pricing is exclusive.
