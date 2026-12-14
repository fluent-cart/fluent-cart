# FluentCart — Pricing & Tax Developer Reference

> **Last updated:** 2026-06-05
> **Verified against:** actual source code (not docs alone)
>
> **Tax stages:** 1 (rounding) ✅ · 2 (admin order tax) ✅ · 3 (refund tax) ⏳ · 4 (subscription renewal tax) ⏳
>
> **Dynamic pricing:** Core hooks ✅ · Addon plugin ⏳ (not yet built)

---

## Contents

1. [System Map](#1-system-map)
2. [Tax System](#2-tax-system)
   - [Architecture](#21-architecture)
   - [Database Schema](#22-database-schema)
   - [Data Storage Map](#23-data-storage-map)
   - [Calculation Engine](#24-calculation-engine)
   - [Checkout Display](#25-checkout-display)
   - [Post-Order Display](#26-post-order-display)
   - [EU VAT & Reverse Charge](#27-eu-vat--reverse-charge)
   - [Configuration & Settings](#28-configuration--settings)
   - [Hooks](#29-hooks)
   - [Edge Cases](#210-edge-cases)
   - [Roadmap](#211-roadmap)
   - [QA Test Cases](#212-qa-test-cases)
   - [Implementation Runbook — Stages 3–4](#213-implementation-runbook--stages-34)
3. [Dynamic Pricing](#3-dynamic-pricing)
   - [Architecture](#31-architecture)
   - [Database Schema](#32-database-schema)
   - [Rule Structure](#33-rule-structure)
   - [Core Hooks (in FluentCart main plugin)](#34-core-hooks-in-fluentcart-main-plugin)
   - [Addon Architecture](#35-addon-architecture)
   - [Rule Engine](#36-rule-engine)
   - [Condition System](#37-condition-system)
   - [Stacking & Priority](#38-stacking--priority)
   - [BOGO](#39-bogo)
   - [Frontend Display](#310-frontend-display)
   - [Admin UI](#311-admin-ui)
   - [Implementation Status](#312-implementation-status)
   - [Runbook — Phases 2–8 (Addon Build)](#313-runbook--phases-28-addon-build)
4. [Interaction Between Tax and Dynamic Pricing](#4-interaction-between-tax-and-dynamic-pricing)
5. [Hard Rules](#5-hard-rules)
6. [Money Units at the REST API Boundary](#6-money-units-at-the-rest-api-boundary)

---

## 1. System Map

```
┌─────────────────────────── FluentCart Core ─────────────────────────────┐
│                                                                           │
│  Product → Cart → [Dynamic Pricing hooks] → Totals → Checkout → Order    │
│                            │                                              │
│              ┌─────────────┴──────────────┐                              │
│              │         Tax Engine          │                              │
│              │  TaxCalculator (Modules/)   │                              │
│              │  TaxModule (hooks/logic)    │                              │
│              │  TaxRenderer (checkout UI)  │                              │
│              │  TaxSummaryHelper (display) │                              │
│              └─────────────────────────────┘                              │
│                                                                           │
│  Hooks provided for add-ons:                                              │
│  fluent_cart/cart/item_price          (item unit price)                  │
│  fluent_cart/cart/item_dynamic_discount (per-item adjustments)           │
│  fluent_cart/cart/items_total          (cart-level adjustments)          │
│  fluent_cart/cart/shipping_total       (shipping adjustments)            │
│  fluent_cart/checkout/summary_extra_lines (inject display lines)         │
│  fluent_cart/discount/pre_apply        (interact with coupons)           │
│  fluent_cart/product/display_price     (product page display)            │
│  fluent_cart/cart/context_data         (build evaluation context)        │
│  fluent_cart/order/after_items_calculated (post-order record keeping)    │
│  fluent_cart/cart/before/after_totals_calculation (surround totals)      │
└───────────────────────────────────────────────────────────────────────────┘
                              │
               ┌──────────────▼──────────────┐
               │  Dynamic Pricing Addon       │
               │  (fluent-cart-dynamic-pricing│
               │   — NOT YET BUILT)           │
               └──────────────────────────────┘
```

**Order of operations at checkout:**

```
1. Item added       → fluent_cart/cart/item_price (DP intercepts unit price)
2. Cart updated     → fluent_cart/cart/item_dynamic_discount (DP line discounts)
3. Coupons applied  → fluent_cart/discount/pre_apply
4. Totals calc      → fluent_cart/cart/items_total (cart-level DP)
                    → fluent_cart/cart/shipping_total (shipping DP)
5. Tax calc         → TaxModule::maybeRecalculateTaxAmount()
                      (tax is calculated AFTER DP adjustments)
6. Order placed     → fluent_cart/order/after_items_calculated (DP usage record)
                    → TaxModule::prepareOtherData() → persistTaxRates()
```

**Key principle:** Dynamic pricing runs before tax. Tax is always calculated on the post-DP subtotal.

---

## 2. Tax System

### 2.1 Architecture

#### What It Does

FluentCart calculates, persists, and displays transaction taxes across: checkout, order confirmation (thank-you page), receipt/PDF, transactional emails, the admin single-order page, and the customer-account order page.

Tax is calculated at three moments:
1. **Live** — during checkout as the customer types their address (debounced 400ms)
2. **On placement** — server-side recalc at order placement (writes to DB)
3. **Admin** — when an admin creates or edits an order

#### One Calculator (Canonical Truth)

There is **one** authoritative tax calculator:

| Calculator | Path | Used by |
|---|---|---|
| **Main** | `app/Modules/Tax/TaxCalculator.php` | Checkout, admin order create/edit |

> **Docs note:** Previous documentation referenced a "utility calculator" at `app/Services/Tax/TaxCalculator.php`. **That file does not exist.** There is only one TaxCalculator. The `app/Services/Tax/` directory contains only `AdminOrderTaxService.php`, `TaxManager.php`, `config.php`, `index.php`, and `rates/`.

#### Key Files

| File | Role |
|---|---|
| `app/Modules/Tax/TaxCalculator.php` | The calculator — rate resolution, formula, rounding (1,129 lines) |
| `app/Modules/Tax/TaxModule.php` | Hook orchestration, persistence (`persistTaxRates()`), thin render delegates (1,809 lines) |
| `app/Services/Renderer/TaxRenderer.php` | All checkout tax renderers — summary box, rows, line-item badges/tooltips (964 lines) |
| `app/Services/Tax/TaxManager.php` | Config singleton, EU rate lookup, country toggle |
| `app/Services/Tax/AdminOrderTaxService.php` | Admin order wrapper (`@since 1.3.11`) |
| `app/Services/Tax/config.php` | Tax config bootstrap |
| `app/Services/Tax/rates/` | Hardcoded country/EU VAT rate presets |
| `app/Models/Order.php` | Normalized tax display helpers, accessors |
| `app/Models/TaxRate.php` | `fct_tax_rates` ORM |
| `app/Models/TaxClass.php` | `fct_tax_classes` ORM |
| `app/Models/OrderTaxRate.php` | `fct_order_tax_rate` ORM |
| `app/Services/Renderer/VatFieldRenderer.php` | VAT number input field (all countries) |
| `app/Services/Renderer/CartItemRenderer.php` | Line-item badge/tooltip render hooks |
| `app/Services/Renderer/Receipt/ThankYouRender.php` | Thank-you page |
| `app/Services/Renderer/Receipt/ReceiptRenderer.php` | Receipt / PDF |
| `app/Services/Renderer/Receipt/TaxSummaryHelper.php` | Shared tax summary computation |
| `app/Views/emails/parts/items_table.php` | Email order items + tax rows |
| `app/Services/ShortCodeParser/Parsers/OrderParser.php` | Shortcode invoice / PDF tax summary |
| `app/Views/emails/parts/subscription_item.php` | Subscription email tax |
| `resources/admin/Modules/Orders/SingleOrder.vue` | Admin order page tax display |
| `resources/public/customer-profile/Vue/SingleOrder.vue` | Customer account order tax display |
| `resources/public/checkout/TaxService.js` | VAT validation UI |
| `resources/public/checkout/DataWatcher.js` | Address field watcher |

---

### 2.2 Database Schema

> All amounts are stored as integers in the **smallest currency unit** (cents). All timestamps are UTC.

#### `fct_tax_classes` — Tax Class (Profile) Definitions

| Column | Type | Nullable | Default | Notes |
|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | NO | AUTO_INCREMENT | PK |
| `title` | VARCHAR(192) | YES | NULL | Display name (e.g. "Standard", "Reduced") |
| `slug` | VARCHAR(100) | YES | NULL | UNIQUE. Auto-generated. Protected: `standard`, `reduced`, `zero` |
| `meta` | JSON | YES | NULL | `{categories: [term_taxonomy_id, ...], priority: int}` |
| `created_at` | DATETIME | YES | NULL | |
| `updated_at` | DATETIME | YES | NULL | |

**Indexes:** `UNIQUE (slug)`

**Default seed:** One row: `slug='standard'`, `title='Standard'`

#### `fct_tax_rates` — Rate Rows per Class + Location

| Column | Type | Nullable | Default | Notes |
|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | NO | AUTO_INCREMENT | PK |
| `class_id` | BIGINT UNSIGNED | NO | | FK → `fct_tax_classes.id` |
| `country` | VARCHAR(45) | YES | NULL | ISO alpha-2. `EU` for EU group rows. |
| `state` | VARCHAR(45) | YES | NULL | ISO state code or empty |
| `city` | VARCHAR(45) | YES | NULL | |
| `postcode` | TEXT | YES | NULL | Comma-separated or `-` range (e.g. `9300-9399`) |
| `rate` | VARCHAR(45) | YES | NULL | Tax rate % (string, used as float) |
| `name` | VARCHAR(45) | YES | NULL | Display label (e.g. "VAT", "GST") |
| `group` | VARCHAR(45) | YES | NULL | Region group code (e.g. `EU`, `AS`, `NA`) |
| `priority` | INT UNSIGNED | YES | 1 | Sort order for compound tax stacking |
| `is_compound` | TINYINT UNSIGNED | YES | 0 | 1 = compound (stacks on previously-applied tax) |
| `for_shipping` | DECIMAL(10,2) | YES | NULL | Overrides `rate` for shipping tax |
| `for_order` | TINYINT UNSIGNED | YES | 0 | Reserved; unused |

**Indexes:** `(class_id)`, `(priority)`

#### `fct_order_tax_rate` — Per-Order Per-Rate Tax Record

Written once at order placement. **Original rows are never mutated** (future refund rows use `adjustment_type` — Stage 3).

| Column | Type | Nullable | Default | Notes |
|---|---|---|---|---|
| `id` | BIGINT(20) UNSIGNED | NO | AUTO_INCREMENT | PK |
| `order_id` | BIGINT(20) UNSIGNED | NO | | FK → `fct_orders.id` |
| `tax_rate_id` | BIGINT(20) UNSIGNED | NO | | FK → `fct_tax_rates.id`. Sentinel `0` when no rate configured. |
| `shipping_tax` | BIGINT | YES | NULL | Shipping portion of tax (cents) |
| `order_tax` | BIGINT | YES | NULL | Product/item portion of tax (cents) |
| `total_tax` | BIGINT | YES | NULL | `shipping_tax + order_tax` |
| `meta` | JSON | YES | NULL | Audit snapshot (see shape below) |
| `filed_at` | DATETIME | YES | NULL | Tax filing timestamp |
| `created_at` | DATETIME | YES | NULL | |
| `updated_at` | DATETIME | YES | NULL | |

**Unique constraint:** `(order_id, tax_rate_id)`

**Current `$fillable`:** `['order_id', 'tax_rate_id', 'shipping_tax', 'order_tax', 'total_tax', 'meta', 'filed_at']`

> **Stage 3 columns (not yet added):** `adjustment_type VARCHAR(30) DEFAULT NULL`, `parent_tax_rate_id BIGINT UNSIGNED DEFAULT NULL`, `refund_id BIGINT UNSIGNED DEFAULT NULL`. These require a DB migration before Stage 3 can be wired.

**`meta` shape:**
```json
{
  "inclusive":                          true,
  "shipping_inclusive":                 true,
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

`shipping_inclusive` — store-level inclusive flag for shipping tax. Distinct from `inclusive` (per-product-rate flag). Written by `TaxModule::prepareOtherData()` (checkout), `OrderResource::applyAdminOrderTax()` (admin create), and `OrderResource::persistRecalculatedTaxRates()` (admin edit). Read by `TaxSummaryHelper::isShippingTaxInclusive()`.

> `vat_reverse` in `meta` is **legacy** — migrated to `fct_order_meta.business_info` by `OrderMetaMigrator`. New orders write to `business_info` only.

**Zero-rate sentinel row:** When `$taxLines` is empty, `persistTaxRates()` inserts one row with `tax_rate_id=0`, `total_tax=0`. Signals "tax module ran, zero result" vs "tax module never ran".

#### `fct_orders` — Tax Columns

| Column | Type | Default | Notes |
|---|---|---|---|
| `tax_total` | BIGINT | 0 | Total tax for all rates (cents) |
| `shipping_tax` | BIGINT | 0 | Shipping tax (cents) — stored for ALL modes including inclusive |
| `tax_behavior` | TINYINT(1) | 0 | **0** = no tax, **1** = exclusive, **2** = inclusive |
| `discount_tax` | BIGINT | 0 | Tax on discounted amounts (reserved) |

`tax_behavior` meanings:
- `0` — tax not applied (disabled or exempt / reverse charge)
- `1` — prices are exclusive of tax (added on top)
- `2` — prices are inclusive of tax (baked in)

> **Inclusive orders:** `fct_orders.shipping_tax` holds the actual inclusive shipping tax amount. It is **not** zeroed for inclusive orders — only reverse-charge orders (behavior=0) store 0. `CheckoutProcessor` guards with `if ($taxBehavior !== 2)` before zeroing.

#### `fct_order_items` — Tax Columns

| Column | Type | Default | Notes |
|---|---|---|---|
| `tax_amount` | BIGINT | 0 | Per-line-item tax total (cents) |
| `line_meta` | JSON | NULL | Contains `tax_config` (see shape below) |

**`line_meta.tax_config` shape:**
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

#### `fct_order_meta` — Business Info (Tax Identity)

**Tax-related `meta_key` values:**

| `meta_key` | Status | Notes |
|---|---|---|
| `business_info` | **Current** | JSON object — company name, VAT number, VIES validation state |
| `vat_tax_id` | **Legacy** | Plain string — migrated to `business_info.tax_number` by `OrderMetaMigrator` |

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

Written at priority 9 on `fluent_cart/checkout/prepare_other_data` — before `persistTaxRates()` at priority 10.

#### `fct_subscriptions` — Tax Columns

| Column | Type | Default | Notes |
|---|---|---|---|
| `initial_tax_total` | BIGINT UNSIGNED | 0 | Tax on signup fee (cents) |
| `recurring_tax_total` | BIGINT UNSIGNED | 0 | Tax per billing cycle (cents) |

> **Stage 4 column (not yet added):** `tax_recalc_mode VARCHAR(20) NOT NULL DEFAULT 'freeze'`. Requires migration.

#### `fct_meta` — Generic Meta (Country Toggles + EU Registrations)

**Tax-related rows:**

| `object_type` | `meta_key` | Shape | Purpose |
|---|---|---|---|
| `'tax'` | `fluent_cart_tax_enabled_{COUNTRY}` | `{"enabled":0}` | Disable tax for country |
| `'eu_vat_registration'` | Country code (e.g. `DE`) | `{country, vat, rates, tax_label}` | EU VAT registrations |
| `'tax_override'` | `product_category_override` | `{country, state, city, postcode, ...}` | Product-category overrides |

EU VAT registration `meta_value` shape:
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

---

### 2.3 Data Storage Map

| Data | Table / Key | Written by | Read by |
|---|---|---|---|
| Order total tax | `fct_orders.tax_total` | `TaxModule::persistTaxRates()` | All order surfaces |
| Order shipping tax | `fct_orders.shipping_tax` | `CheckoutProcessor` / `OrderResource` | `TaxSummaryHelper::computeTaxSummary()` |
| Shipping tax inclusive flag | `fct_order_tax_rate.meta.shipping_inclusive` | `TaxModule::prepareOtherData()` | `TaxSummaryHelper::isShippingTaxInclusive()` |
| Tax behavior | `fct_orders.tax_behavior` | `TaxModule::persistTaxRates()` | All order surfaces |
| Per-line tax amount | `fct_order_items.tax_amount` | `CheckoutApi::placeOrder()` | Item-level display |
| Per-line rate breakdown | `fct_order_items.line_meta.tax_config` | `TaxCalculator::getTaxedLines()` | Item pills on all surfaces |
| Per-rate tax totals | `fct_order_tax_rate` | `TaxModule::persistTaxRates()` | Tax summary box, receipts, emails |
| RC original shipping tax | `fct_order_tax_rate.meta.reverse_charge_original_shipping_tax` | `TaxModule::prepareOtherData()` | `TaxSummaryHelper::computeTaxSummary()` |
| RC original tax total | `fct_order_tax_rate.meta.reverse_charge_original_tax_total` | `TaxModule::prepareOtherData()` | `TaxSummaryHelper::computeTaxSummary()` |
| Business info | `fct_order_meta[business_info]` | `TaxModule::storeBusinessInfoOnOrder()` | All order surfaces |
| EU VAT registrations | `fct_meta[eu_vat_registration]` | `TaxManager::saveEuVatRegistration()` | `TaxCalculator::getRatesFromRegistrations()` |
| Country tax enable/disable | `fct_meta[tax]` | `TaxRateController::updateCountryStatus()` | `TaxManager::isTaxEnabledForCountry()` |
| Product-category overrides | `fct_meta[tax_override]` | `TaxRateController::saveProductOverride()` | `TaxCalculator::setupMaps()` |
| In-flight cart tax | `fc_carts.checkout_data.tax_data` | `TaxModule::maybeRecalculateTaxAmount()` | `CartSummaryRender`, `CartItemRenderer` |
| RC in-flight shipping tax | `checkout_data.tax_data.reverse_charge_shipping_tax` | `TaxModule::calculateTax()` | `TaxModule::renderShippingTaxRow()`, `renderTaxSummaryBox()` |
| Per-fee tax breakdown (post-order) | `fct_order_meta[fee_tax_lines]` | `CheckoutProcessor` (reads from `CheckoutApi` which reads cart `tax_data.fee_tax_lines`) | `TaxSummaryHelper::computeTaxSummary()` → all post-order surfaces |

#### In-Flight Cart Tax Data Shape (`checkout_data.tax_data`)

```json
{
  "tax_total":                       1900,
  "exclusive_tax_total":             1900,
  "tax_behavior":                    1,
  "tax_country":                     "DE",
  "shipping_tax":                    380,
  "shipping_tax_lines": [
    { "rate_id": 1, "label": "VAT", "rate_percent": 19, "shipping_tax": 380 }
  ],
  "fee_tax":                         40,
  "fee_tax_lines": [
    { "label": "Processing Fee", "tax_amount": 40, "inclusive": false }
  ],
  "tax_lines": [
    { "rate_id": 1, "label": "VAT", "tax_amount": 1900, "is_compound": false }
  ],
  "valid":                           true,
  "vat_number":                      "FR12345678901",
  "country":                         "FR",
  "reverse_charge_shipping_tax":     380
}
```

| Field | Notes |
|---|---|
| `tax_total` | Total tax including exclusive + inclusive |
| `exclusive_tax_total` | Exclusive items only — used by `estimated_total` filter |
| `shipping_tax_lines` | Per-rate breakdown; zeroed to `[]` on reverse charge |
| `fee_tax` | Total fee tax in cents (sum across all fees). Read by `CheckoutApi` and passed to `CheckoutProcessor`. |
| `fee_tax_lines` | Per-fee breakdown: `[{label, tax_amount, inclusive}]`. Written by `TaxModule::calculateCartTax()`. Read by `CheckoutApi` → passed to `CheckoutProcessor` → stored in `fct_order_meta[fee_tax_lines]` for post-order display. |
| `reverse_charge_shipping_tax` | Pre-zeroed shipping tax (RC orders only). Unset when customer removes VAT number. |

---

### 2.4 Calculation Engine

#### Entry Points

```
┌─ 1. Address field change ──────────────────────────────────────────────────┐
│  DataWatcher.js (debounce 400ms) → AJAX fc_checkout_action=save_checkout_data
│  → WebCheckoutHandler::patchCheckoutData()
│  → TaxModule::maybeRecalculateTaxAmount() @priority 10
└────────────────────────────────────────────────────────────────────────────┘

┌─ 2. Cart item change ───────────────────────────────────────────────────────┐
│  Cart::addItem() / removeItem() / updateItem()
│  → action: fluent_cart/cart/cart_data_items_updated
│  → TaxModule::recalculateTax()
└────────────────────────────────────────────────────────────────────────────┘

┌─ 3. Order placement ────────────────────────────────────────────────────────┐
│  wp_ajax_fluent_cart_place_order → CheckoutApi::placeOrder()
│  → action: fluent_cart/checkout/prepare_other_data
│  → TaxModule::prepareOtherData() @priority 10  ← WRITES fct_order_tax_rate
└────────────────────────────────────────────────────────────────────────────┘

┌─ 4. Admin order create / edit ──────────────────────────────────────────────┐
│  POST /orders → OrderResource::updatedPlaceOrder() → applyAdminOrderTax()
│  POST /orders/calculate-tax → OrderController::calculateTax() (pure calc)
│  Both → AdminOrderTaxService::calculate() → TaxCalculator → persistTaxRates()
└────────────────────────────────────────────────────────────────────────────┘
```

#### Rate Resolution (per line item)

`TaxCalculator::setupMaps()` calls `getRatesByLineItem()` for each line:

```
1. variation.other_info.tax_exempt === 'yes'  → [] STOP (no tax)
2. variation.other_info.tax_class (slug)       → load TaxClass by slug
3. product categories                          → getTaxClassByTermIds()
4. fallback                                    → 'standard' tax class
5. EU country check                            → getEuTaxRates(class_id, slug)
   - OSS mode:      DB rows from fct_tax_rates (country-scoped EU rows)
   - home mode:     getRatesFromRegistrations() → virtual TaxRate in-memory (id = -$classId)
   - specific mode: getRatesFromRegistrations() → virtual TaxRate in-memory
6. Country toggle check                        → TaxManager::isTaxEnabledForCountry(country)
                                                 if disabled: [] STOP
7. else                                        → DB: fct_tax_rates WHERE class_id=? AND country=?
                                                 ORDER BY priority ASC
```

#### Product-Category Override Specificity Scoring

| Matched fields | Score |
|---|---|
| country only | 0 |
| country + state | 1 |
| country + state + city | 2 |
| country + state + city + postcode | 3 |

- Higher score always wins
- `override_state_tax = yes` — override replaces both country and state rates
- `override_state_tax = no` — override replaces country rate only; state rate still applies
- Postcode supports `-` range syntax (numeric only)

#### Calculation Formula

```php
taxableAmount = max(0, subtotal - discount_total)   // floor to 0

// compound rate stacks on previous tax
if (is_compound): taxableAmount += accumulated_line_tax_so_far

// $lineInclusive resolved per-line (see Per-Line Inclusive Resolution)
if (inclusive):  taxAmount = (taxableAmount * rate) / (100 + rate)
else:            taxAmount = (taxableAmount * rate) / 100

taxAmount = roundTax(taxAmount)   // mode-aware
```

#### Per-Line Inclusive Resolution

`inclusive` is **not** a global flag — resolved per line item in `getVariantInclusiveForLineItem()`:

1. `variation.other_info.tax_inclusion === 'included'` → `$lineInclusive = true`
2. `variation.other_info.tax_inclusion === 'excluded'` → `$lineInclusive = false`
3. `''` or missing → `$lineInclusive = $this->inclusive` (store-level setting)

Shipping tax always uses the store-level `$this->inclusive` — it is not per-variation.

#### Rounding Modes

Controlled by `tax_rounding` in Tax Settings (default `item`).

| Mode | Behaviour |
|---|---|
| `item` (default) | `round(taxAmount, 0, PHP_ROUND_HALF_UP)` per line item |
| `subtotal` | Accumulate raw floats per rate across all items; `round()` once per rate |
| `total` | Accumulate raw floats across all rates and items; single `round()` at end |

Internal helpers:
- `roundTax($amount)` — item mode: `PHP_ROUND_HALF_UP` to int; subtotal mode: passthrough float
- `finalRound($amount)` — always `(int) round($amount, 0, PHP_ROUND_HALF_UP)`

#### Shipping Tax Formula

```php
effectiveRate = rate.for_shipping ?? rate.rate
shippingBase  = shipping_charge
if (is_compound): shippingBase += accumulatedShippingTax
if (inclusive):  shippingTax = (shippingBase * effectiveRate) / (100 + effectiveRate)
else:            shippingTax = (shippingBase * effectiveRate) / 100
```

Guard: `effectiveRate > 0` checked before inclusive division (division-by-zero protection).

#### Compound Tax (Canada Example)

```
QC order: $100 product
GST 5% (non-compound):  $100 × 5%   = $5.00
QST 9.975% (compound):  $105 × 9.975% = $10.47
Total tax: $15.47
```

#### `TaxModule::persistTaxRates()` Signature

```php
public static function persistTaxRates(
    int   $orderId,
    array $taxLines,             // [['rate_id', 'label', 'tax_amount', 'is_compound'], ...]
    array $taxMeta,              // merged into every fct_order_tax_rate row's meta
    int   $shippingTax = 0,
    array $shippingTaxLines = [] // per-rate breakdown from TaxCalculator::getShippingTaxByRates()
);
```

When exact `$shippingTaxLines` are provided (checkout), each rate row gets its exact value. Rounding differences are absorbed into the last row. When empty (admin path), a proportional split is used with the same last-row correction.

---

### 2.5 Checkout Display

#### VAT / Tax Number Field

Rendered by `TaxModule::renderTaxField()` → `VatFieldRenderer::render()`.

```html
<div class="fct_tax_field" data-fluent-cart-checkout-page-tax-wrapper>
  <div class="fct_tax_input_wrapper">
    <input type="text" name="fct_billing_tax_id"
           data-fluent-cart-checkout-page-tax-id
           data-b2b-required="yes|no" />
    <!-- EU only: -->
    <button data-fluent-cart-checkout-page-tax-apply-btn>Apply</button>
    <!-- after validation: -->
    <button data-fluent-cart-tax-remove-btn>Remove</button>
  </div>
  <div class="fct_vat_valid_note" data-fluent-cart-tax-valid-note-wrapper>
    <div class="fct_vat_declaration_note_wrapper">
      <textarea name="fct_vat_declaration_note" data-fluent-cart-vat-declaration-note></textarea>
    </div>
  </div>
</div>
```

- Shown to **all customers worldwide** (not just EU)
- **Apply button** appears only when billing/shipping country is an EU country
- VIES validation fires on Apply click → AJAX `fluent_cart_validate_vat`
- **Fragment replacement rule:** only replace `[data-fluent-cart-checkout-page-tax-wrapper]` inner content via `VatFieldRenderer::renderInner()` — never render the outer wrapper again or the section heading duplicates

#### Line-Item Tax Badges

Rendered by `TaxModule::renderCheckoutLineItemTaxLabel()` on `fluent_cart/cart/line_item/footer_start`.

- `is-inclusive` → green (`#EAF3DE` bg / `#3B6D11` text)
- `is-exclusive` → amber (`#FAEEDA` bg / `#854F0B` text)
- `is-reversed` → line-through + 0.6 opacity
- Controlled by `checkout_tax_breakdown_display` setting (`both`|`label`|`tooltip`)

#### Tax Summary Box

Rendered by `TaxModule::renderTaxSummaryBox()` on `fluent_cart/checkout/before_summary_total`.

Rows:
- "Included in item prices" — only if inclusive tax > 0
- "Added on products" — only if exclusive product tax > 0
- "Added on shipping" / "Included in shipping prices" — only if `shipping_tax > 0`
- "Total payable tax" — exclusive product + shipping (exclusive only). Hidden when all tax is inclusive.
- "Total tax in this order" — full tax informational
- On reverse charge: muted shipping row with strikethrough, then "Tax reversed" row

---

### 2.6 Post-Order Display

#### Order Model Helpers — Use These, Not Raw Queries

| Method | Returns |
|---|---|
| `Order::getBusinessInfo()` | `business_info` array from `fct_order_meta` |
| `Order::getCustomerTaxNumber()` | `business_info.tax_number` with legacy fallback |
| `Order::hasValidatedCustomerTaxNumber()` | `true` if VIES-validated |
| `Order::getCustomerTaxName()` | VIES-validated business name |
| `Order::isReverseChargeTaxOrder()` | `true` when validated VAT + zero tax totals |
| `Order::getDisplayTaxLines()` | Per-rate display lines from `fct_order_tax_rate` |
| `Order::getDisplayTaxLinesAttribute()` | Serialized (`display_tax_lines`) for API/Vue |
| `Order::getDisplayShippingTaxLines()` | Per-rate shipping tax lines; `rate_id` stripped for security (SEC-002) |
| `Order::getDisplayShippingTaxLinesAttribute()` | Serialized (`display_shipping_tax_lines`) for API/Vue |

#### `TaxSummaryHelper::computeTaxSummary()` Return Shape

```php
[
    'shouldRender'        => bool,
    'isReverseCharge'     => bool,
    'inclusiveTax'        => int,   // cents — product inclusive tax only (fee portion stripped)
    'exclusiveTax'        => int,   // cents — product exclusive tax only (fee portion stripped)
    'feeTaxLines'         => array, // [{label, tax_amount, inclusive}] — from fct_order_meta[fee_tax_lines]
    'inclusiveFeeTax'     => int,   // cents — sum of inclusive fee tax
    'shippingTax'         => int,   // cents — from fct_orders.shipping_tax
    'shippingTaxLines'    => array, // [{label, shipping_tax}] — rate_id stripped
    'payableTax'          => int,   // exclusiveTax + exclusiveFeeTax + (!isShippingInclusive ? shippingTax : 0)
    'totalOrderTax'       => int,   // inclusiveTax + inclusiveFeeTax + (isShippingInclusive ? shippingTax : 0) + payableTax
    'isShippingInclusive' => bool,
    'reversedTaxTotal'    => int,   // pre-zeroed total on RC orders
    'reversedShippingTax' => int,   // pre-zeroed shipping on RC orders
]
```

Three-tier fallback: (1) `fct_order_tax_rate` rows with `meta.inclusive`, (2) `order.tax_behavior` column, (3) per-item `tax_amount` sum (admin-order fallback). Data-integrity guard: if the rate-row sum differs from `order.tax_total` and also differs from `order.tax_total - totalFeeTax` (product-only expected), resets to 0 and falls through to item-level. For non-mixed orders a stripping step removes the fee portion from the product buckets after the guard passes.

#### `order.tax_summary` Vue Shape

| Key | Type | Notes |
|---|---|---|
| `shouldRender` | bool | `false` when nothing to display |
| `isReverseCharge` | bool | |
| `inclusiveTax` | int | cents — product inclusive tax only (fee portion stripped) |
| `exclusiveTax` | int | cents — product exclusive tax only (fee portion stripped) |
| `feeTaxLines` | array | `[{label, tax_amount, inclusive}]` from order meta. Empty for fee-less / pre-feature orders. |
| `inclusiveFeeTax` | int | cents — sum of inclusive fee tax |
| `shippingTax` | int | cents — aggregate |
| `shippingTaxLines` | array | `[{label, shipping_tax}]`. Empty on old orders — renderers fall back to aggregate. |
| `payableTax` | int | `exclusiveTax + exclusiveFeeTax + (!isShippingInclusive ? shippingTax : 0)` |
| `totalOrderTax` | int | always the full tax amount |
| `isShippingInclusive` | bool | |
| `reversedTaxTotal` | int | pre-zeroed total on RC |
| `reversedShippingTax` | int | pre-zeroed shipping on RC |

#### Display Fallback Chain (All Surfaces)

```
1. fct_order_tax_rate rows with line_meta.tax_config.rates
   → per-rate breakdown (one pill per rate per item)
2. item.tax_amount > 0
   → aggregate pill: "Tax (Incl.)" or "Tax (Excl.)"
3. skip item-level tax display
```

#### Shortcode / Invoice PDF (`OrderParser.php`)

Used by the shortcode parser to render order totals in invoice and print-to-PDF layouts. Builds the tax summary as a concatenated HTML string (no separate view file).

**Tax summary rows** (same row order as thank-you page):
- "Included in item prices" — only if `inclusiveTax > 0`
- "Added on products" — only if `exclusiveTax > 0`
- Per-fee rows from `feeTaxLines` — one row per fee with non-zero tax amount. Label: `"Added on {label}"` (exclusive, bold) or `"Included in {label}"` (inclusive, muted). Empty for fee-less / pre-feature orders.
- "Added on shipping" / "Included in shipping prices" — aggregate (no per-rate breakdown in this renderer)
- "Total payable tax" — only if `payableTax > 0`
- "Total tax in this order" — when `inclusiveTax > 0 || inclusiveFeeTax > 0`

Reverse charge: "Tax reversed" row (or "Charge reversed") replaces all the above.

#### Customer Profile Label

**Customer-facing label: `VAT/Tax ID`** — do NOT use "EU VAT" (field is globally collected).

---

### 2.7 EU VAT & Reverse Charge

#### Three Modes

| Mode | Rate source | DB rows needed |
|---|---|---|
| `oss` (One-Stop Shop) | `fct_tax_rates` (EU group rows) | Yes |
| `home` | `fct_meta[eu_vat_registration]` for home country | No (virtual `TaxRate`) |
| `specific` | `fct_meta[eu_vat_registration]` for customer country | No (virtual `TaxRate`) |

Virtual `TaxRate` in-memory: `id = -$taxClassId` (negative avoids DB collisions).

#### Reverse Charge Logic

```
Valid EU VAT number (VIES) + (local_reverse_charge = 'yes' OR customer ≠ store country)
→ capture shipping_tax → reverse_charge_shipping_tax (before zeroing)
→ zero out tax_total + shipping_tax
→ persist pre-zeroed values to fct_order_tax_rate.meta:
    reverse_charge_original_shipping_tax
    reverse_charge_original_tax_total
→ persist to fct_order_meta.business_info.{tax_number_validated=true, ...}
```

#### Two-Key Naming Pattern (Intentional)

| Key | Lives in | Purpose |
|---|---|---|
| `reverse_charge_shipping_tax` | `checkout_data.tax_data` | Transient — checkout display only. Unset when customer removes VAT number. |
| `reverse_charge_original_shipping_tax` | `fct_order_tax_rate.meta` | Persisted — read by `TaxSummaryHelper` for all post-order surfaces. |

#### VIES Validation

- Fires on "Apply" click, not at order placement
- `TaxModule::handleVatValidation()` → SOAP to EU VIES API
- AJAX: `fluent_cart_validate_vat` (logged-in + nopriv)
- Timeout: 10s

**Edge cases:**
- `name="---"` → member-state temporarily unavailable → user-friendly message
- `MS_MAX_CONCURRENT_REQ` fault → rate limit message
- `SoapFault` → generic "temporarily unavailable"
- VIES down at order time → apply B2C rate; mark `vat_validation_pending`

**Security:** Returns 422 if `checkout_data`/`form_data` empty, or if billing/shipping/store country is not EU.

---

### 2.8 Configuration & Settings

**Stored in `wp_options` key `fluent_cart_tax_configuration_settings`:**

| Key | Type | Default | Notes |
|---|---|---|---|
| `enable_tax` | bool | `false` | Master tax switch |
| `tax_inclusion` | string | `'excluded'` | `'included'` or `'excluded'` |
| `tax_calculation_basis` | string | `'shipping'` | `'shipping'`, `'billing'`, `'store'` |
| `tax_rounding` | string | `'item'` | `'item'`, `'subtotal'`, `'total'` |
| `price_suffix_included` | string | `''` | Suffix when price is inclusive |
| `price_suffix_excluded` | string | `''` | Suffix when price is exclusive |
| `price_suffix` | string | `''` | **Legacy** — single suffix before split |
| `checkout_tax_breakdown_display` | string | `'both'` | `'both'`, `'label'`, `'tooltip'` |
| `eu_vat_settings` | array | `{}` | EU VAT config (method, local_reverse_charge) |
| `store_country` | string | | Injected by `getSettings()`, not stored here |

**Per-Variation Tax Settings (`other_info` JSON on `fct_product_variations`):**

| Field | Values | Fallback |
|---|---|---|
| `tax_exempt` | `'yes'`, `'no'`, `''` | Missing = charge tax |
| `tax_class` | slug | Missing = product category or `standard` |
| `tax_inclusion` | `'included'`, `'excluded'`, `''` | Missing = store-level |

---

### 2.9 Hooks

#### All Tax Hooks (registered in `TaxModule::register()`)

| Hook | Type | Priority | Handler | Conditional |
|---|---|---|---|---|
| `fluent_cart/checkout/prepare_other_data` | ACTION | 9 | `storeBusinessInfoOnOrder` | Always |
| `fluent_cart/checkout/after_patch_checkout_data_fragments` | FILTER | 10 | `maybeRerenderEuVatField` | Always |
| `fluent_cart/checkout/b2b_extra_fields` | ACTION | 10 | `renderTaxField` | Always |
| `wp_ajax_fluent_cart_validate_vat` | ACTION | — | `handleVatValidation` | Always |
| `wp_ajax_nopriv_fluent_cart_validate_vat` | ACTION | — | `handleVatValidation` | Always |
| `wp_ajax_fluent_cart_remove_vat` | ACTION | — | `removeVat` | Always |
| `wp_ajax_nopriv_fluent_cart_remove_vat` | ACTION | — | `removeVat` | Always |
| `fluent_cart/cart/line_item/footer_start` | ACTION | 10 | `renderCheckoutLineItemTaxLabel` | Tax enabled |
| `fluent_cart/cart/line_item/after_setup_fee_info` | ACTION | 10 | `renderCheckoutSetupFeeTaxLabel` | Tax enabled |
| `fluent_cart/cart/line_item/setup_fee_price_info` | ACTION | 10 | `renderCheckoutSetupFeeTaxTooltip` | Tax enabled |
| `fluent_cart/cart/line_item/after_total` | ACTION | 10 | `renderCheckoutLineItemTaxTooltip` | Tax enabled |
| `fluent_cart/cart/estimated_total` | FILTER | 10 | inline | Tax enabled |
| `fluent_cart/checkout/before_patch_checkout_data` | FILTER | 10 | `maybeRecalculateTaxAmount` | Tax enabled |
| `fluent_cart/cart/tax_behavior` | FILTER | 10 | inline | Tax enabled |
| `fluent_cart/checkout/before_summary_total` | ACTION | default | inline | Tax enabled |
| `fluent_cart/checkout/prepare_other_data` | ACTION | 10 | `prepareOtherData` | Tax enabled |
| `fluent_cart/product/after_price` | ACTION | 10 | inline | Tax enabled |
| `fluent_cart/product/price_suffix_atts` | FILTER | 10 | inline | Tax enabled |
| `fluent_cart/cart/cart_data_items_updated` | ACTION | default | `recalculateTax` | Tax enabled |
| `fluent_cart/cart/fees` | FILTER | 20 | `applyRcFeeAdjustments` | Tax enabled |

#### Admin REST Routes (Tax)

| Route | Controller | Notes |
|---|---|---|
| `POST /orders/calculate-tax` | `OrderController::calculateTax()` | Pure calc, no DB writes. Max 100 items. |
| `POST /orders` | `OrderResource::updatedPlaceOrder()` | Calls `applyAdminOrderTax()` after draft creation |
| `GET/POST tax/classes` | `TaxRateController` | Max 6 classes |
| `DELETE tax/classes/{id}` | `TaxRateController` | |
| `POST tax/country-status/{country_code}` | `TaxRateController::updateCountryStatus()` | |
| `GET/POST/DELETE tax/product-overrides` | `TaxRateController` | |

---

### 2.10 Edge Cases

#### Acknowledged & Handled

| # | Case | Behavior |
|---|---|---|
| 1 | Tax-exempt variation | `tax_exempt = 'yes'` → rate resolution returns `[]`, zero tax |
| 2 | EU reverse charge | Valid VIES VAT + cross-border or local opt-in → zero tax; pre-zeroed shipping captured in both transient and persisted meta |
| 3 | Compound tax (Canada QST) | `is_compound = 1` + `priority` → stacks on accumulated tax |
| 4 | Mixed inclusive/exclusive cart | `exclusive_tax_total` separates the exclusive portion |
| 5 | Country change mid-checkout | Full recalc triggered |
| 6 | Zero-total order | Tax calculated on $0 = $0; sentinel row still written |
| 7 | Discount before tax | `taxableAmount = max(0, subtotal - discount_total)` |
| 8 | Rate deleted while in cart | Server-side recalc at placement uses current rates |
| 9 | Postcode range matching | `-` range syntax — numeric only |
| 10 | Category override specificity | Most-specific location wins |
| 11 | Division by zero (inclusive rate) | Guard: `effectiveRate > 0` before division |
| 12 | Historical orders without tax_config | Per-surface fallback to aggregate `item.tax_amount` |
| 13 | EU OSS mode | Destination country rate from `fct_tax_rates` EU group rows |
| 14 | EU home/specific mode | Virtual `TaxRate` in-memory; no DB row needed |
| 15 | Legacy `vat_tax_id` / `vat_reverse` | `OrderMetaMigrator` promotes both to `business_info` |
| 16 | VIES `name="---"` | Member-state unavailable → user-friendly message |
| 17 | VIES `MS_MAX_CONCURRENT_REQ` | Rate limit message; checkout proceeds with B2C rate |
| 18 | Tax rounding mode | `tax_rounding` from settings forwarded to `TaxCalculator::__construct()` |
| 19 | Setup fee tax | Computed separately as `signup_fee_tax`; separate badges/tooltips |
| 20 | Subscription recurring tax | Frozen from parent order at current state (recalc planned in Stage 4) |
| 21 | Shipping override `for_shipping` | `for_shipping = 0` zeros shipping tax without touching product tax |
| 22 | `override_state_tax = yes/no` | `yes` = override replaces all rates; `no` = country rate only |
| 23 | Admin order = checkout parity | Both paths use `TaxCalculator`; `AdminOrderTaxService` wraps it |
| 24 | Sentinel row for no-rate orders | `persistTaxRates()` writes `tax_rate_id=0, total_tax=0` when `$taxLines` is empty |
| 25 | Inclusive shipping excluded from payable | `isShippingInclusive` resolved before `payableTax`; inclusive shipping routes into `totalOrderTax` only |
| 26 | Inclusive orders: `shipping_tax` was being zeroed | Fixed: `CheckoutProcessor` guard is now `if ($taxBehavior !== 2)` |
| 27 | Per-rate shipping tax with aggregate fallback | All post-order surfaces loop `shippingTaxLines`; fall back to aggregate for old orders |
| 28 | Customer profile shipping tax silent drop | Fixed: `SingleOrder.vue` now renders shipping inside `shouldRender` block |
| 29 | Fee tax not appearing on post-order surfaces | Fixed across two rounds. Round 1: `fee_tax_lines` was only in `cart.checkout_data.tax_data` and never persisted — `CheckoutApi` now reads it from the cart and passes it to `CheckoutProcessor`, which stores it in `fct_order_meta[fee_tax_lines]`; `TaxSummaryHelper` returns `feeTaxLines` + `inclusiveFeeTax`; `ThankYouRender` and `ReceiptRenderer` loop `feeTaxLines`. Round 2 (three missed surfaces): `items_table.php` (email) had no fee loop; `OrderParser.php` (invoice/PDF shortcode) had no fee loop and its "Total tax in this order" condition didn't check `inclusiveFeeTax`; admin `SingleOrder.vue` computed `taxSummary` manually mapped `order.tax_summary` fields but omitted `feeTaxLines` and `inclusiveFeeTax` from the returned object — template code was correct but data never arrived. All three now fixed. |
| 30 | Fee tax guard firing for mixed-inclusive orders | Fixed: For mixed-inclusive orders `splitMixedRateTax()` skips fee items (empty `line_meta`), producing a product-only sum smaller than `order.tax_total`. Guard now also accepts the sum when it equals `order.tax_total - totalFeeTax`. For non-mixed orders a stripping step subtracts the fee portion from `exclusiveTax`/`inclusiveTax` before rendering. |
| 31 | Fee tax inclusive flag was hardcoded `false` | Fixed: `Cart::buildFeeCartItem()` removed a hardcoded `'inclusive' => false`. Fees now follow the store-level `tax_inclusion` setting via the standard `TaxCalculator` path. |

#### Known Gaps

| # | Case | Status | Severity |
|---|---|---|---|
| 1 | Block checkout on undetermined tax | Silent $0 | HIGH |
| 2 | Refund tax adjustment rows | Not implemented — Stage 3 | HIGH |
| 3 | Subscription renewal tax recalc | Tax frozen at original rate — Stage 4 | HIGH |
| 4 | US nexus model | Not implemented | HIGH (US merchants) |
| 5 | UK £135 import threshold | No explicit logic | MED |
| 6 | VIES 24h cache | Re-validates every time | LOW |
| 7 | EU €10k B2C YTD threshold tracker | Not implemented | LOW |
| 8 | NI dual treatment (EU goods/UK services) | Not implemented | LOW |
| 9 | Multi-currency EUR conversion for OSS | Not implemented | LOW |
| 10 | Cart-level discount pro-rata verification | Logic exists; unverified | MED |

---

### 2.11 Roadmap

| Stage | Status | Scope |
|---|---|---|
| Stage 1 — Rounding fix | **DONE** | Replaced all `ceil()` with `roundTax()`/`finalRound()` |
| Stage 2 — Admin order tax | **DONE** | `AdminOrderTaxService`, `calculateTax` endpoint, `persistTaxRates()` static |
| Stage 3 — Refund tax | **TODO** | Append negative adjustment rows to `fct_order_tax_rate` |
| Stage 4 — Subscription renewal tax | **TODO** | Opt-in `tax_recalc_mode = recalc` per subscription |
| Phase 3 — EU compliance | TODO | NI dual treatment, €10k tracker, VIES async retry |
| Phase 4 — UK post-Brexit | TODO | £135 import threshold, UK local reverse charge |
| Phase 5 — US sales tax | TODO | Nexus model, origin vs. destination, customer exemption |
| Phase 6 — OSS reporting | TODO | ECB FX rate, OSS quarterly CSV export |

**Unmerged branches ahead of `development`:**

| Branch | Commits | Description |
|---|---|---|
| `feat/admin-order-tax-auto-on-save` | 11 | Auto-calculate tax on admin order save, N+1 fix, stale-tax guard |
| `feat/tax-admin-settings` | 34 | Large EU VAT settings refactor |
| `feat/tax-override-class-selector` | 17 | Per-class selector for shipping overrides, race guards |
| `feat/tax-override-city-postcode` | 6 | City/postcode override hardening |
| `feat/onboarding-tax-prototype` | 8 | Tax onboarding step refinements |

**Code health (post-Stage 4):**
- **CH.1** — Merge the two documented-but-actually-one TaxCalculators into one clean path with a constants file
- **CH.2** — Extract pure functions from TaxModule: `TaxResolutionService`, `TaxRecalcService`
- **CH.3** — `app/Modules/Tax/TaxConstants.php` (`MODE_OSS`, `BASIS_SHIPPING`, `ROUNDING_ITEM`, …)

---

### 2.12 QA Test Cases

**Preconditions:** Tax enabled; tax-inclusive pricing; `standard` class has category `137` (Menswear); `tax_rounding = item`.

**Fixtures:**

| Item | Value |
|---|---|
| Country | `BD` (Bangladesh), state `BD-60` (Sylhet) |
| Product | `Cozy Fleece Hoodie` (ID 2476) in Menswear (term ID 137) |
| Variation A (White, item 2) | `tax_class = reduced` |
| Variation B (Peach, item 3) | No override |
| BD country rate | 15% |
| BD Sylhet state rate | 20% |
| Product override | BD/BD-60, Menswear, `Menswear Tax`, 5%, `override_state_tax = yes` |
| Shipping override | `for_shipping = 0` |

| TC | Input | Expected |
|---|---|---|
| 1 | item_id=3, BD/Sylhet, `override_state_tax=yes` | `tax_total=476`, `shipping_tax=0`, only `Menswear Tax` line |
| 2 | item_id=3, BD/Sylhet, `override_state_tax=no` | `tax_total=2143`, `shipping_tax=0`, `Menswear Tax` + `State Tax` |
| 3 | item_id=3, BD/Sylhet, `for_shipping=0` | Product tax per active override; `shipping_tax=0` |
| 4 | item_id=3, BD/Sylhet, delete shipping override | Product tax unchanged; `shipping_tax > 0` |
| 5 | item_id=2, BD/Sylhet (Variation A) | Tax from `reduced` class, NOT Menswear override |
| 6 | item_id=3, BD non-Sylhet state | Override does NOT apply; falls back to base rate |
| 7 | item_id=3, BD/Sylhet, city=Sylhet, city override rate=3% | City override wins (score 2) over state (score 1) |
| 8 | item_id=3, BD/Sylhet, city=Dhaka, city override for Sylhet | City override does NOT apply; state override applies |
| 9 | item_id=3, BD/Sylhet, postcode=9300, range `9300-9399` rate=2% | Postcode override wins |
| 10 | item_id=3, BD/Sylhet, postcode=9400, range `9300-9399` active | Override does NOT apply; out-of-range |
| 11 | Admin: create order, item_id=3, BD/Sylhet | Same tax result as TC-1 (admin = checkout parity) |

**Runtime verification:**
```bash
wp --path=/Volumes/Projects/wp --allow-root eval '
$lines = [["post_id" => 2476, "subtotal" => 10000, "discount_total" => 0, "shipping_charge" => 1000, "itemwise_shipping_charge" => 0]];
$calc = new \FluentCart\App\Modules\Tax\TaxCalculator($lines, ["country" => "BD", "state" => "BD-60", "city" => "", "postcode" => "", "tax_rounding" => "item"]);
echo json_encode(["tax_total" => $calc->getTotalTax(), "shipping_tax" => $calc->getShippingTax(), "tax_lines" => $calc->getTaxLinesByRates()]);
'
```

**DB verification:**
```sql
-- Product override
SELECT id, object_id, meta_key, meta_value FROM wp_fct_meta
WHERE object_type = 'tax_override' AND meta_key = 'product_category_override' AND object_id = 137;

-- Tax rate rows
SELECT id, class_id, country, state, rate, for_shipping FROM wp_fct_tax_rates
WHERE country = 'BD' ORDER BY state, id;

-- Order tax rates (after place order)
SELECT otr.*, tr.name as rate_name FROM wp_fct_order_tax_rate otr
LEFT JOIN wp_fct_tax_rates tr ON tr.id = otr.tax_rate_id
WHERE otr.order_id = ?;
```

---

### 2.13 Implementation Runbook — Stages 3–4

> **Hard Rules:**
> 1. Never run a DB migration without showing SQL to user first and waiting for confirmation.
> 2. Never expand scope — adjacent findings go in Notes, then stop.
> 3. Never touch `Refund::processRefund()` money logic — wire tax via refund action hooks only.
> 4. Never consolidate the two documented TaxCalculators (there is only one; don't create a second).
> 5. Never change defaults of existing settings.
> 6. If a pre-flight grep does not match, stop and report.
> 7. Work one stage only. Update tracker when done, then stop.
> 8. PHP 7.4 ONLY — no `?->`, no `match`, no named arguments.

#### Stage 3 — Refund Tax

**Goal:** Append negative adjustment rows to `fct_order_tax_rate` on refund. Original rows never mutated.

**Pre-flight greps:**
```bash
grep -in "OrderTaxRate\|fct_order_tax_rate\|tax" app/Services/Payments/Refund.php | grep -v "//\|tax_total\|tax_behavior"
grep -n "order_refunded\|order_fully_refunded\|order_partially_refunded" app/Events/Order/OrderRefund.php
grep -n "add_action\|add_filter" app/Modules/Tax/TaxModule.php | head -20
```

**Step 1 — DB migration** (STOP — show to user before running):
```sql
ALTER TABLE fct_order_tax_rate
  ADD COLUMN adjustment_type VARCHAR(30) DEFAULT NULL,
  ADD COLUMN parent_tax_rate_id BIGINT UNSIGNED DEFAULT NULL,
  ADD COLUMN refund_id BIGINT UNSIGNED DEFAULT NULL,
  ADD KEY idx_fct_otr_adjustment (order_id, adjustment_type);
```

Add new columns to `$fillable` in `app/Models/OrderTaxRate.php`.

**Step 2 — New service:** `app/Services/Tax/RefundTaxService.php`

- `applyRefund(Order $order, $refundAmount, $refundId, $itemIds = null)`
- Reads original rows (where `adjustment_type IS NULL`), computes negative amounts, inserts adjustment rows
- Per-item refund: ratio = `item_subtotal / order_subtotal`
- Partial amount refund: ratio = `min(1, refundAmount / order_total_amount)`
- After insertion: update `order.tax_total` and `order.shipping_tax` to sum of all rows (floored to 0)
- Reverse-charge orders (tax = 0) → no adjustment row

**Step 3 — Wire hooks in `TaxModule::register()`:**
```php
add_action('fluent_cart/order_fully_refunded', function($order, $refund) {
    // RefundTaxService::applyRefund($order, $order->total_amount, $refund->id, null);
}, 10, 2);

add_action('fluent_cart/order_partially_refunded', function($order, $refund) {
    // $itemIds = Arr::get($refund, 'item_ids');
    // $refundAmount = Arr::get($refund, 'refund_amount', 0);
    // RefundTaxService::applyRefund($order, $refundAmount, $refund->id, $itemIds ?: null);
}, 10, 2);
```

Read `app/Events/Order/OrderRefund.php` to confirm payload shape before wiring.

**Manual QA:**
1. Place DE order → `fct_order_tax_rate` has positive `total_tax`
2. Full refund → original row unchanged + new row: negative `total_tax`, `adjustment_type = 'refund'`
3. `SELECT SUM(total_tax) FROM wp_fct_order_tax_rate WHERE order_id = X` → 0
4. 50% partial → adjustment `total_tax = -(original × 0.5)`
5. Refund reverse-charge order → no adjustment row

**Commit:** `feat(tax): append adjustment rows to fct_order_tax_rate on refund`

#### Stage 4 — Subscription Renewal Tax

**Goal:** Renewal orders optionally recalculate tax using current rates and customer address.

**Pre-flight:**
```bash
grep -n "tax_total\|recurring_tax\|taxTotal" app/Modules/Subscriptions/Services/SubscriptionService.php | head -20
grep -rn "subscription_renewed" app/ --include="*.php" | head -10
grep -rn "tax_recalc_mode" app/ --include="*.php"   # must return 0 hits
```

**Step 1 — DB migration** (STOP — show to user):
```sql
ALTER TABLE fct_subscriptions
  ADD COLUMN tax_recalc_mode VARCHAR(20) NOT NULL DEFAULT 'freeze';
```

**Step 2 — New service:** `app/Services/Tax/TaxRecalcService.php`

- `forRenewal(Subscription $sub)` → `{tax_total, shipping_tax, tax_lines, tax_behavior}` or `null`
- Reads current customer billing address + current rates via `TaxCalculator`
- Returns `null` if no address or no product

**Step 3 — Wire into `SubscriptionService.php`:**
```php
if ($subscriptionModel->tax_recalc_mode === 'recalc') {
    $recalcResult = TaxRecalcService::forRenewal($subscriptionModel);
    if ($recalcResult !== null) {
        TaxModule::persistTaxRates($renewalOrderId, $recalcResult['tax_lines'], [...]);
    }
}
```

**Step 4 — Global setting:** add `default_subscription_tax_recalc_mode` to `TaxConfigurationController::saveSettings()` (values: `freeze` | `recalc`, default `freeze`).

**Commit:** `feat(tax): opt-in tax recalculation on subscription renewals`

---

## 3. Dynamic Pricing

### 3.1 Architecture

Dynamic Pricing is a rules-based pricing engine that **automatically adjusts prices** at the cart/checkout level based on configurable conditions — no coupon codes needed.

**Distribution:** Free addon bundled with FluentCart Pro (`fluent-cart-dynamic-pricing`). The core plugin exposes hook points; the addon consumes them.

**Implementation status as of 2026-06-05:**

| Area | Status |
|---|---|
| Core hooks in FluentCart main plugin | **DONE** — all 11 hooks present |
| Addon plugin (`fluent-cart-dynamic-pricing`) | **NOT YET BUILT** — phases 2–8 pending |
| DB tables (`fct_dynamic_pricing_rules`, `fct_dynamic_pricing_usage`) | Not created yet |

#### High-Level Data Flow

```
┌─────────────────────────── FluentCart Core ─────────────────────────────┐
│                                                                           │
│  Cart → [fluent_cart/cart/item_price]         ← DP overrides unit price  │
│       → [fluent_cart/cart/item_dynamic_discount] ← DP line adjustments  │
│       → Coupon  [fluent_cart/discount/pre_apply] ← DP interacts         │
│       → Totals  [fluent_cart/cart/items_total]  ← DP cart-level         │
│       → Shipping [fluent_cart/cart/shipping_total] ← DP free shipping   │
│       → Summary  [fluent_cart/checkout/summary_extra_lines] ← DP labels │
│       → Product  [fluent_cart/product/display_price] ← DP pricing table │
│                                                                           │
└──────────────────────────────────────────────────────────────────────────┘
                              │
               ┌──────────────▼──────────────────────┐
               │  fluent-cart-dynamic-pricing (TODO)  │
               │  RuleEngine → ConditionEvaluator     │
               │  AdjustmentCalculator                │
               │  StackingResolver                    │
               │  BogoHandler                         │
               └─────────────────────────────────────┘
```

---

### 3.2 Database Schema

**Tables to be created by the addon's migration:**

```sql
-- Main rules table
CREATE TABLE fct_dynamic_pricing_rules (
    id               BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    title            VARCHAR(255) NOT NULL,
    display_name     VARCHAR(255) DEFAULT NULL,        -- customer-facing
    status           VARCHAR(20) DEFAULT 'draft',      -- draft|active|inactive|scheduled
    rule_type        VARCHAR(30) NOT NULL,             -- discount|fee|bogo
    target           VARCHAR(20) NOT NULL,             -- line_item|cart|shipping
    priority         INT DEFAULT 10,
    is_exclusive     TINYINT(1) DEFAULT 0,
    adjustment_type  VARCHAR(20) NOT NULL,             -- percentage|fixed_amount|fixed_price
    adjustment_value BIGINT NOT NULL,                  -- cents or basis points for %
    max_discount     BIGINT DEFAULT NULL,              -- optional cap in cents
    conditions       LONGTEXT DEFAULT NULL,            -- JSON condition groups
    bogo_config      LONGTEXT DEFAULT NULL,            -- JSON BOGO config
    schedule_start   TIMESTAMP NULL DEFAULT NULL,
    schedule_end     TIMESTAMP NULL DEFAULT NULL,
    day_of_week      VARCHAR(50) DEFAULT NULL,         -- JSON array [1,2,3,4,5]
    settings         LONGTEXT DEFAULT NULL,
    created_by       BIGINT UNSIGNED DEFAULT NULL,
    created_at       TIMESTAMP NULL DEFAULT NULL,
    updated_at       TIMESTAMP NULL DEFAULT NULL,
    INDEX idx_status_priority (status, priority),
    INDEX idx_target (target),
    INDEX idx_schedule (schedule_start, schedule_end)
) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

-- Usage tracking (v2 — deferred)
CREATE TABLE fct_dynamic_pricing_usage (
    id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    rule_id         BIGINT UNSIGNED NOT NULL,
    order_id        BIGINT UNSIGNED DEFAULT NULL,
    customer_id     BIGINT UNSIGNED DEFAULT NULL,
    discount_amount BIGINT DEFAULT 0,
    created_at      TIMESTAMP NULL DEFAULT NULL,
    INDEX idx_rule_customer (rule_id, customer_id),
    INDEX idx_order (order_id)
) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
```

**Global settings** stored in `fct_meta` via `fluent_cart_update_option()`.

#### Conditions JSON

```json
{
    "match": "any",
    "groups": [
        {
            "match": "all",
            "conditions": [
                { "attribute": "line_item_quantity", "operator": "gte", "value": 5 },
                { "attribute": "product_category", "operator": "in", "value": [12, 45] }
            ]
        },
        {
            "match": "all",
            "conditions": [
                { "attribute": "customer_role", "operator": "is", "value": "wholesale" }
            ]
        }
    ]
}
```

Logic: `(qty >= 5 AND category in [12, 45]) OR (role = wholesale)`

#### BOGO Config JSON

```json
{
    "buy": { "quantity": 2, "type": "specific_products", "product_ids": [101, 102] },
    "get": { "quantity": 1, "type": "same_products", "product_ids": [] },
    "discount": { "type": "percentage", "value": 10000 },
    "apply_to": "cheapest",
    "repeat": false,
    "max_free_quantity": 1
}
```

---

### 3.3 Rule Structure

Every rule has 5 components:

```
RULE = {
    identity:    Name, Display Name, Status, Priority
    target:      Where the rule applies (line_item / cart / shipping)
    adjustment:  What change to make (Discount/Fee — Percentage/Fixed/Fixed Price)
    conditions:  When to apply (AND/OR groups)
    schedule:    Time window (Start, End, Days of Week)
}
```

#### Rule Targets

| Target | Scope | Example |
|---|---|---|
| `line_item` | Individual product line in cart | "10% off Product X when qty >= 5" |
| `cart` | Entire cart subtotal | "$20 off when cart > $200" |
| `shipping` | Shipping charge | "Free shipping when cart > $75" |

#### Adjustment Types

| Type | Description |
|---|---|
| Percentage Discount | % off the target |
| Fixed Amount Discount | Flat amount off |
| Fixed Price Override | Set absolute price (line item only) |
| Percentage Fee | % surcharge |
| Fixed Amount Fee | Flat surcharge |

#### Pre-Built Templates

| # | Template | Target | Conditions |
|---|---|---|---|
| 1 | Bulk Purchase Discount | Line Item | Quantity >= 10 |
| 2 | Buy One Get One Free | Line Item | Qty >= 2 |
| 3 | Free Shipping (Min Order) | Shipping | Cart Subtotal >= $75 |
| 4 | First-Time Customer | Line Item | Customer Order Count = 0 |
| 5 | Member/VIP Discount | Line Item | User Role = subscriber/vip |
| 6 | Tiered Quantity Pricing | Line Item | Qty 5-9: 5%, 10-24: 10%, 25+: 15% |
| 7 | Subscription Renewal Discount | Line Item | Order Type = renewal |
| 8 | Cart Value Discount | Cart Total | Cart Subtotal >= $200 |
| 9 | Processing Fee (Installments) | Cart Total | Payment Type = subscription |
| 10 | Low Order Surcharge | Cart Total | Cart Subtotal < $25 |
| 11 | Clearance Category Sale | Line Item | Category = "Clearance" |
| 12 | Happy Hour Pricing | Line Item | Day of Week in (Fri, Sat) |

---

### 3.4 Core Hooks (in FluentCart Main Plugin)

All 11 hooks are implemented and verified in the codebase. Do not add them again.

| Hook | Type | File : Line | Purpose |
|---|---|---|---|
| `fluent_cart/cart/item_price` | FILTER | `app/Helpers/CartHelper.php:34` | Override unit price when cart item created |
| `fluent_cart/cart/before_totals_calculation` | ACTION | `app/Models/Cart.php:1080` | Before totals calculated |
| `fluent_cart/cart/item_dynamic_discount` | FILTER | `app/Models/Cart.php:1084` | Per-item discount/fee adjustments |
| `fluent_cart/cart/after_totals_calculation` | ACTION | `app/Models/Cart.php:1123` | After totals finalized |
| `fluent_cart/cart/context_data` | FILTER | `app/Models/Cart.php:1173` | Build evaluation context |
| `fluent_cart/cart/shipping_total` | FILTER | `app/Models/Cart.php:742` | Shipping discount/surcharge |
| `fluent_cart/cart/items_total` | FILTER | `app/Services/OrderService.php:438` | Cart-level discount/fee |
| `fluent_cart/discount/pre_apply` | FILTER | `app/Services/Coupon/DiscountService.php:215` | Interact with coupon application |
| `fluent_cart/checkout/summary_extra_lines` | FILTER | `app/Services/Renderer/CartSummaryRender.php:123` | Inject discount/fee display lines |
| `fluent_cart/product/display_price` | FILTER | `app/Services/Renderer/ProductCardRender.php:344`, `ProductRenderer.php:736` | Product page price display |
| `fluent_cart/order/after_items_calculated` | ACTION | `api/Checkout/CheckoutApi.php:220` | Record usage after order |

**Hook payload convention:** All hooks follow the 2-arg form — extra context packed into a single array. Example:
```php
apply_filters('fluent_cart/cart/item_price', $itemPrice, [
    'variation' => $variation,
    'quantity'  => $quantity,
    'cart'      => null
]);
```

**`fluent_cart/cart/context_data` payload:**
```php
apply_filters('fluent_cart/cart/context_data', [
    'cart_subtotal'       => $cart->getItemsSubtotal(),
    'cart_item_count'     => count($cart->cart_data),
    'cart_total_quantity' => array_sum(array_column($cart->cart_data, 'quantity')),
    'shipping_method'     => Arr::get($cart->checkout_data, 'shipping_data.method_id'),
    'payment_method'      => Arr::get($cart->checkout_data, 'payment_method'),
    'customer_id'         => $cart->customer_id,
    'order_type'          => Arr::get($cart->checkout_data, 'order_type', 'initial'),
], ['cart' => $cart]);
```

---

### 3.5 Addon Architecture

**Plugin location:** `/wp-content/plugins/fluent-cart-dynamic-pricing/`

**Bootstrap:** Waits for `fluentcart_loaded` action. Checks FluentCart version >= 1.5.0 and active Pro license. Falls through to `UpgradePrompt` (menu item + feature overview page) for free users.

**Namespace:** `FluentCartDynamicPricing\App\`

#### Directory Structure

```
fluent-cart-dynamic-pricing/
├── fluent-cart-dynamic-pricing.php    # Bootstrap + license check
├── app/
│   ├── Boot.php                       # Register hooks, routes, migrations
│   ├── Hooks/
│   │   ├── CartHooks.php              # Hook into cart filters
│   │   ├── CheckoutHooks.php          # Checkout summary lines
│   │   ├── ProductDisplayHooks.php    # Product page display
│   │   └── OrderHooks.php             # Order completion
│   ├── Models/
│   │   └── PricingRule.php            # Eloquent model
│   ├── Services/
│   │   ├── RuleEngine.php             # Load, cache, evaluate rules
│   │   ├── ConditionEvaluator.php     # AND/OR condition logic
│   │   ├── AdjustmentCalculator.php   # Compute price adjustments
│   │   ├── BogoHandler.php            # BOGO-specific logic
│   │   ├── StackingResolver.php       # Apply stacking strategies
│   │   ├── ContextBuilder.php         # Build evaluation context
│   │   └── PricingTableGenerator.php  # Product page pricing table
│   ├── Http/
│   │   ├── Controllers/
│   │   │   ├── RuleController.php     # CRUD (index, store, show, update, destroy, duplicate, updatePriority)
│   │   │   └── SettingsController.php # Global stacking/display settings
│   │   └── Routes/api.php
│   └── Database/Migrations/
│       ├── 001_create_pricing_rules.php
│       └── 002_create_pricing_usage.php  (v2 — deferred)
├── resources/
│   ├── admin/                          # Vue 3 admin SPA
│   └── public/                         # Storefront components
└── assets/css/pricing-table.css
```

---

### 3.6 Rule Engine

**`RuleEngine::evaluate(string $target, array $cartItems, array $context): array`**

```
1. Load active rules for $target (cached per request)
2. Filter by schedule (start/end date, day of week)
3. Check usage limits (global + per-customer)
4. Evaluate conditions via ConditionEvaluator
5. Collect matched rules; stop on first exclusive match
6. Apply stacking strategy via StackingResolver
7. Return ['adjustments' => [...], 'total_adjustment' => int]
```

**Caching:** All active rules loaded once via `PricingRule::where('status', 'active')->orderBy('priority', 'ASC')->get()`, cached as `self::$rulesCache`. Call `RuleEngine::clearCache()` after cart updates.

---

### 3.7 Condition System

**Logic:** OR between groups, AND within each group.

**`ConditionEvaluator::evaluate(?array $conditions, array $cartItems, array $context): bool`**

Returns `true` when conditions are empty (no conditions = always matches).

#### Condition Attributes

**Line Item:**

| Attribute | Value source |
|---|---|
| `specific_products` | `item.object_id` |
| `product_category` | `wp_get_post_terms(post_id, 'fluent-product-category')` |
| `product_tags` | `wp_get_post_terms(post_id, 'fluent-product-tag')` |
| `product_sku` | `item.sku` |
| `product_type` | `item.variation_type` |
| `line_item_quantity` | `item.quantity` |
| `line_item_subtotal` | `item.subtotal` |
| `payment_type` | `item.other_info.payment_type` |
| `billing_interval` | `item.other_info.repeat_interval` |

**Cart / Customer / Time (resolved from context):**

| Attribute | Source |
|---|---|
| `cart_subtotal` | `context.cart_subtotal` |
| `cart_item_count` | `context.cart_item_count` |
| `cart_total_quantity` | `context.cart_total_quantity` |
| `customer_role` | `context.user_role` |
| `customer_logged_in` | `!empty(context.customer_id)` |
| `customer_order_count` | DB query on `fct_orders` |
| `customer_total_spend` | DB sum on `fct_orders.total` |
| `customer_email_domain` | Parse `context.customer_email` |
| `payment_method` | `context.payment_method` |
| `shipping_method` | `context.shipping_method` |
| `order_type` | `context.order_type` (`initial`/`renewal`) |
| `day_of_week` | `gmdate('N')` (1=Mon, 7=Sun) |
| `current_date` | `gmdate('Y-m-d')` |

**Operators:** `is`, `is_not`, `gt`, `lt`, `gte`, `lte`, `in`, `not_in`, `contains`, `not_contains`, `between`, `before`, `after`.

---

### 3.8 Stacking & Priority

**Global settings per target × type:**

| Strategy | Behavior |
|---|---|
| `all` | All matching rules apply (default) |
| `first` | Only the first matching rule by priority |
| `largest` | Only the rule producing the largest adjustment |
| `smallest` | Only the rule producing the smallest adjustment |

Each rule also has:
- `priority` (integer, lower = higher priority)
- `is_exclusive` — if this rule matches, skip all others for this target
- `max_discount` — optional ceiling on the discount amount

Default strategies per target:
```json
{
    "line_item": { "discount": "all", "fee": "all" },
    "cart":      { "discount": "first", "fee": "all" },
    "shipping":  { "discount": "largest", "fee": "all" }
}
```

---

### 3.9 BOGO

**`BogoHandler` handles:**

- Buy X Get X (same product) — e.g. Buy 1 Get 1 Free
- Buy X Get Y (different product) — e.g. Buy Product A Get Product B Free
- Buy from category, cheapest/most expensive free
- Repeat flag: Buy 2 Get 2, Buy 4 Get 4
- Apply-to strategy: `cheapest`, `most_expensive`, `specific`
- Discount on "get" items: percentage (100% = free), fixed amount
- `max_free_quantity` cap

**Evaluation flow:**
```
1. filterBuyItems(cartItems, bogo.buy)
2. totalBuyQty >= bogo.buy.quantity? → else skip
3. sets = bogo.repeat ? floor(totalBuyQty / bogo.buy.quantity) : 1
4. freeQty = sets × bogo.get.quantity
5. filterGetItems(cartItems, bogo.get)
6. sort by apply_to strategy (cheapest/most_expensive)
7. applyBogoDiscount(getItems, freeQty, bogo.discount)
```

---

### 3.10 Frontend Display

#### Checkout Summary Line Items

Between Subtotal and Total:
```
Subtotal:                    $149.97
Bulk Discount (10% off):     -$15.00    ← dynamic pricing
Free Shipping:               -$9.99     ← dynamic pricing
Shipping:                     $9.99
Tax:                         $10.80
─────────────────────────────────────
Total:                       $135.78
```

Injected via `fluent_cart/checkout/summary_extra_lines` returning:
```php
[['label' => 'Bulk Discount', 'amount' => -500, 'type' => 'discount'], ...]
```

#### Product Page Pricing Table

```
┌──────────┬───────────┬──────────┐
│ Quantity │ Price     │ Savings  │
├──────────┼───────────┼──────────┤
│ 1-4      │ $29.99    │ —        │
│ 5-9      │ $28.49    │ 5% off   │
│ 10-24    │ $26.99    │ 10% off  │
│ 25+      │ $25.49    │ 15% off  │
└──────────┴───────────┴──────────┘
```

Real-time price updates as quantity changes via `fluentcart_quantity_changed` event → `GET /dynamic-pricing/preview`.

---

### 3.11 Admin UI

**Rule List Page:**
- Sortable table: Name, Status, Target, Type, Priority, Schedule
- Filters: Status, Target, Search by name
- Quick actions: Enable/Disable, Edit, Duplicate, Delete
- Drag-and-drop priority reordering
- Bulk actions: Activate, Deactivate, Delete

**Rule Editor:**
- Template gallery modal (12 templates)
- Target selector (Line Item / Cart / Shipping)
- Rule type (Discount / Fee / BOGO)
- Adjustment type + value
- Max discount cap + Exclusive rule toggle
- Schedule: start/end dates, day-of-week checkboxes
- Visual AND/OR condition builder

**BOGO Configurator:**
- Buy section: quantity + product/category selector
- Get section: quantity + same/specific selector
- Discount type and value
- Apply-to strategy + repeat toggle + max free quantity

**Global Settings Page:**
- Stacking strategy per target × type
- Display options: pricing table, strikethrough, savings badge, discount name in checkout
- General: apply before tax, apply before coupon, exclude sale items

---

### 3.12 Implementation Status

| Phase | Description | Status |
|---|---|---|
| 1 | Core hooks in FluentCart main plugin | **DONE** — all 11 hooks present and verified |
| 2 | Addon scaffold + DB + CRUD API | **TODO** |
| 3 | Rule engine (RuleEngine, ConditionEvaluator, AdjustmentCalculator, StackingResolver, ContextBuilder) | **TODO** |
| 4 | Cart integration (CartHooks hooking all filters, order persistence) | **TODO** |
| 5 | BOGO (BogoHandler, all buy/get/repeat variants) | **TODO** |
| 6 | Admin UI (Vue 3 — rule list, editor, condition builder, template gallery, BOGO configurator, settings) | **TODO** |
| 7 | Frontend display (pricing table, real-time updates, checkout summary lines) | **TODO** |
| 8 | Polish & QA (caching, edge cases, gateway compat, translation strings) | **TODO** |
| V2 | Usage tracking, per-customer limits, analytics dashboard | **DEFERRED** |

---

### 3.13 Runbook — Phases 2–8 (Addon Build)

#### Phase 2 — Scaffold (start here)

```bash
mkdir -p /Volumes/Projects/wp/wp-content/plugins/fluent-cart-dynamic-pricing/{app/{Boot,Hooks,Models,Services,Http/{Controllers,Routes},Database/Migrations},resources/{admin,public},assets/css}
```

1. Create `fluent-cart-dynamic-pricing.php` — bootstrap with `fluentcart_loaded` hook, version + Pro license check, `UpgradePrompt` fallback
2. Create `app/Boot.php` — register hooks, routes, run migrations
3. Create DB migration for `fct_dynamic_pricing_rules` (without `usage_count`, `usage_limit`, `per_customer` — deferred)
4. Create `app/Models/PricingRule.php` — Eloquent model, `$fillable`, `$casts` (conditions/bogo_config as JSON)
5. Create `app/Http/Routes/api.php` — REST routes: CRUD + duplicate + updatePriority
6. Create `app/Http/Controllers/RuleController.php` — index, store, show, update, destroy, duplicate, updatePriority
7. Verify: activate plugin, hit the API, check DB table created

**Pre-flight:**
```bash
# Rule engine hook name: confirmed from CartHelper
grep -n "fluent_cart/cart/item_price" /Volumes/Projects/wp/wp-content/plugins/fluent-cart/app/Helpers/CartHelper.php
# Must return exactly 1 hit at line 34
```

#### Phase 3 — Rule Engine

1. `ContextBuilder::build(Cart $cart): array`
2. `ConditionEvaluator::evaluate(?array $conditions, array $cartItems, array $context): bool`
3. `AdjustmentCalculator::compute(array $rule, int $baseAmount): array`
4. `StackingResolver::resolve(array $matchedRules, string $target, ...): array`
5. `RuleEngine::evaluate(string $target, array $cartItems, array $context): array`

**PHP 7.4 checklist:** no `?->`, no `match`, no named args, no union types — use ternary and null coalescing throughout.

#### Phase 4 — Cart Integration

Wire `app/Hooks/CartHooks.php`:

```php
add_filter('fluent_cart/cart/item_dynamic_discount', [$this, 'applyLineItemRules'], 10, 2);
add_filter('fluent_cart/cart/items_total', [$this, 'applyCartRules'], 10, 2);
add_filter('fluent_cart/cart/shipping_total', [$this, 'applyShippingRules'], 10, 2);
add_filter('fluent_cart/checkout/summary_extra_lines', [$this, 'getExtraLines'], 10, 2);
add_action('fluent_cart/order/after_items_calculated', [$this, 'persistAppliedRulesToOrderMeta'], 10);
add_action('fluent_cart/cart/cart_data_items_updated', function() { RuleEngine::clearCache(); });
```

**Tax interaction:** Dynamic pricing runs before tax. The `fluent_cart/cart/items_total` filter fires before `TaxModule::maybeRecalculateTaxAmount()`. Set `discount_total` on line items so the tax calculator picks up the post-DP subtotal via `max(0, subtotal - discount_total)`.

#### Phase 5 — BOGO

Implement `BogoHandler::apply(array $rule, array $cartItems): array` returning adjustment objects. Handle all four variants (Buy X Get X, Buy X Get Y, category-based, repeat flag). Add `max_free_quantity` cap guard.

#### Phase 6 — Admin UI

Vue 3 SPA in `resources/admin/`. Follow the FluentCart admin design system (`dev/admin-design/DESIGN_SYSTEM.md`). Use `<script setup>`, `translate()` for i18n, `<UserCan>` for permission gating, `Rest.get/post/put/delete` for API calls. Do not use arbitrary hex colors — use design tokens.

#### Phase 7 — Frontend Display

- PHP: `PricingTableGenerator::generate(int $variationId): array` — returns tier rows
- REST endpoint: `GET /dynamic-pricing/preview?variation_id=X&quantity=Y`
- JS: listen for `fluentcart_quantity_changed` → fetch preview → update price display
- PHP: `CheckoutHooks::renderExtraLines()` hooked on `fluent_cart/checkout/summary_extra_lines`

#### Phase 8 — Polish

- Rule query caching (already in `RuleEngine::$rulesCache`)
- Edge cases: empty cart, zero-price items, subscription renewals with `order_type = renewal`, plan changes
- Translation strings with text domain `fluent-cart-dynamic-pricing`
- UpgradePrompt page for FluentCart Free users

---

## 4. Interaction Between Tax and Dynamic Pricing

### Pipeline Order

```
Item added → item_price filter (DP) → subtotal set
Cart updated → item_dynamic_discount filter (DP) → discount_total set on items
Coupons → discount stacked
items_total filter (DP) → cart-level adjustments
shipping_total filter (DP) → shipping adjusted
Tax recalculation (TaxModule) → reads post-DP subtotal via max(0, subtotal - discount_total)
```

### `apply_before_tax` Setting

Dynamic pricing has an `apply_before_tax` global setting (default `true`). When `false`, the addon should apply cart-level adjustments AFTER the `fluent_cart/cart/estimated_total` filter (which includes exclusive tax). Line-item `discount_total` always runs before tax regardless (it's structural — tax reads it from the cart item shape).

### Inclusive Tax Ordering

When store uses inclusive pricing and DP applies a percentage discount: the discount reduces the price-inclusive-of-tax. Tax is then re-extracted from the lower inclusive amount. No special handling needed — the tax calculator reads `subtotal - discount_total` and applies the inclusive formula.

### Reverse Charge + DP

A reverse-charge B2B customer with a DP discount: DP runs first, sets `discount_total`. Tax calculator then computes on reduced amount, then zeros everything for RC. RC pre-zeroed amounts captured before zeroing are based on the DP-adjusted base. This is correct behavior.

### Display

In checkout summary:
1. Subtotal (pre-DP, pre-tax)
2. DP discount/fee lines (from `summary_extra_lines`)
3. Coupon lines
4. Tax lines (from TaxModule)
5. Shipping
6. Total

---

## 5. Hard Rules

These rules apply to ALL work on both systems:

1. **Never run a DB migration without showing SQL to user first and waiting for confirmation.**
2. **Never expand scope.** Adjacent findings go in Notes; stop.
3. **Never touch `Refund::processRefund()` money logic** — wire tax via refund action hooks only.
4. **Never create a second TaxCalculator.** There is one at `app/Modules/Tax/TaxCalculator.php`. Do not create `app/Services/Tax/TaxCalculator.php`.
5. **Never change defaults of existing settings.**
6. **If a pre-flight grep does not match, stop and report.**
7. **Work one stage only.** Update tracker when done, then stop.
8. **PHP 7.4 ONLY** — no `?->`, no `match`, no named arguments, no union types, no enums.
9. **Hook payloads are single arrays** — never `do_action($tag, $a, $b, $c)` with 3+ separate args. Pack extras into one array.
10. **DP runs before tax** — never reorder the hook priority such that tax recalc fires before `item_dynamic_discount`.
11. **Never commit `config/app.php`** — this file is always excluded from commits (global rule).
12. **Never run `npm run dev` or `npm run build` without asking first.**


## 6. Money Units at the REST API Boundary

**On the endpoints listed in §6.2, every amount is in cents — sent, stored and returned.**
`1299` means **$12.99**. Read and write use the same unit there, so a client can send back
exactly what it was given.

> ⚠️ **This is not yet true of the entire API.** Coupon and order-discount writes still take
> **dollars** while their reads return cents. **Read §6.5 before calling either.** Look the
> endpoint up in §6.2 or §6.5 rather than assuming the rule is universal — it is not, yet.

The cents rule exists because the alternative caused a real bug. Before 2026-08, product reads
returned cents while product writes expected dollars, so an integrator who echoed back a value
they had just read created a product priced 100× too high: `129900` meant as $1,299.00 was
stored as $129,900.00, with no error raised.

Order endpoints already took cents, so there was no single rule to learn either. The published
REST documentation had described the cents contract correctly all along; the code contradicted
its own spec, which is how the asymmetry went unnoticed for so long.

### 6.1 The two converters

| Helper | Input is | Does | Use at |
|---|---|---|---|
| `Helper::roundCent($v)` | **already cents** | normalizes float artifacts (`1998.9999999999998` → `1999`); **does not scale** | every REST write boundary |
| `Helper::toCent($v)` | **dollars** | multiplies by 100 | only where the input genuinely is dollars — see 6.4 |

`roundCent()` is idempotent. Running it twice is harmless, which is what makes it safe on a
merged payload where some fields were resent by the caller and others came from storage.

Reaching for `toCent()` on a REST write is almost always a bug. Reaching for a bare `(int)`
cast instead of `roundCent()` is also a bug — `(int) 1998.9999999999998` is `1998`.

### 6.2 Endpoints that take cents

Converted 2026-08-19, shipping in **1.6.2**. **Breaking for integrations written before 1.6.2.**

> ⚠️ **This table describes 1.6.2 as a whole, not any single branch.** The conversion landed as
> three separate PRs — #2614 (refunds), #2615 (product editor) and #2616 (bulk edit, bulk insert,
> CSV import) — and #2614 was reviewed on its own branch rather than in the chain with the other
> two, so git does not enforce the merge order. On a partially-merged branch, or any build before
> 1.6.2, confirm the handler named in the last column actually uses `roundCent()` before relying
> on that row: an endpoint still on `toCent()` takes dollars.

| Endpoint | Fields | Handled in |
|---|---|---|
| `POST /orders/{id}/refund` | `refund_info.amount` | `OrderController::refundOrder()` |
| `POST /products/{postId}/pricing` | `item_price`, `compare_price`, `item_cost`, `other_info.signup_fee` | `ProductResource::update()` |
| `POST /products/variants` | same | `ProductVariationResource::create()` |
| `POST /products/variants/{id}` | same | `ProductVariationResource::update()` |
| `POST /products/variants/bulk-update` | `item_price`, `compare_price` | `ProductVariationController::bulkUpdate()` |
| `POST /products/variants/group-bulk-update` | `item_price`, `item_cost`, `compare_price`, `signup_fee` | `ProductVariationController::groupBulkUpdate()` |
| `POST /products/bulk-update` | `item_price`, `compare_price`, `item_cost`, `other_info.signup_fee` | `BulkProductUpdateService` |
| `POST /products/bulk-insert` | `item_price`, `compare_price`, `item_cost` | `BulkProductInsertService::sanitizePrice()` |

Already cents before this change, unchanged:

| Endpoint | Field | Handled in |
|---|---|---|
| `POST`/`PUT` orders | `shipping_total` | `OrderRequest`, `OrderResource` |
| Order line items | `price` / `item_price` | `OrderItemHelper` |

### 6.3 Where dollars become cents in the admin

Two places, and only two:

- **`resources/admin/Bits/Components/Inputs/PriceInput.vue`** — every price field a merchant
  types into. Takes cents, renders dollars, emits cents. No caller divides or multiplies.
- **`resources/admin/Modules/Products/BulkInsert/Importer.vue`** — CSV import, because a
  spreadsheet says `19.99`, not `1999`. Converts at parse time.

Both parse through `resources/admin/Bits/moneyInput.js`, so a typed `1.234,56` and an imported
`1.234,56` resolve to the same number of cents. Separator handling follows
`shop.decimal_separator`; unit tests are in `tests/js/money-input-parsing.test.js`.

The two boundaries differ deliberately in strictness:

- `dollarsToCents()` (typed input) is **lenient** — it salvages a number out of `$19.99`,
  because the merchant sees the parsed result immediately and can correct it.
- `csvValueToCents()` (imported input) is **strict** — a cell must be a bare money string.
  `$19.99`, `19.99abc`, `1e3` and `19-99` are handed back untouched so the server's
  `numeric` rule fails the row, and a negative keeps its sign so `min:0` fails it. An import
  is validated server-side with no human watching, so repairing a cell would turn a rejected
  row into a silently mispriced product.

### 6.4 Legitimate remaining uses of `toCent()`

These are correct and must not be "fixed":

| Where | Why |
|---|---|
| `PayPalGateway/*` (IPN, Processor, PayPalSubscriptions) | the gateway sends decimal strings like `"10.00"` |
| `BaseFilter`, `Order::search()`, `ShopResource` price range | a merchant types dollars into a search or filter box |
| `MCP/Tools/*` (`OrderTools`, `ProductTools`, `CouponTools`, `CustomerTools`, `ReportTools`, `SubscriptionTools`) | natural-language filters carry dollars |
| `FluentCRMDeepIntegration` (`ltv`, `aov`) | segment conditions are authored in dollars |
| `CartHelper` shipping costs | `fct_shipping_classes.cost` and method amounts are `DECIMAL(10,2)` — genuinely dollars |
| `CouponHelper` percentage math | not a money conversion at all — `toCent()` is being used to turn a ratio into a percentage |

### 6.5 Not yet migrated — these still take DOLLARS on write ⚠️

| Endpoint | Fields | Handled in |
|---|---|---|
| Coupons | `amount`, `conditions.max_discount_amount`, `conditions.min_purchase_amount` | `CouponResource::formatAmount()` |
| Order manual discount | `discount.value` | `OrderResource::distributeManualDiscount()` |

**These still carry the exact asymmetry §6.2 removed everywhere else.** The stored column and
the read response are in cents, but the write multiplies by 100. Echoing back a value you just
read produces a 100× error here, the same way product endpoints did before 2026-08. Do not
generalise the §6.2 rule to them.

One further trap on coupons: `amount` is only converted when `type` is **not** `percentage`. For
a percentage coupon the field is a raw percentage, so the unit of `amount` depends on the
coupon's type.

Both have their own admin forms and move in a later round. The split is known and deliberate
rather than forgotten — but until it closes, "the API takes cents" is a statement about §6.2,
not about the whole API.

### 6.6 Rule for new code

1. A new REST write field carrying money **takes cents**. Normalize with `roundCent()`.
2. Never divide by 100 in a Vue component. If a value looks 100× wrong on screen, the caller
   is pre-converting — fix the caller, not the display.
3. New price inputs use `PriceInput`. Do not build another one.
4. Display cents with `formatNumber()`; never interpolate a raw amount into a string. This bit
   `billing_summary`, which is **persisted**, so the wrong string was stored as well as shown.
5. Reach for `toCent()` only when you can name where the dollars came from — a gateway, a
   human-typed filter, or a `DECIMAL` column.

---

---

### Handoff Prompt

```
You are picking up FluentCart Pricing & Tax work.
Read dev-docs/PRICING-AND-TAX.md before touching any code.

Tax status: Stages 1 & 2 DONE. Stages 3 (refund tax) and 4 (subscription renewal tax) are TODO.
Dynamic Pricing status: Core hooks are DONE (all 11 in core). The addon plugin does NOT exist yet — Phases 2–8 are TODO.

Store: https://wp.test | Admin: admin / 123456
PHP 7.4 only. No ?->, no match, no named args.
Never run DB migrations without showing SQL first and waiting for confirmation.
Never run npm run dev/build without asking first.
```