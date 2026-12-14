# Tax System — Admin Display

> Covers tax display and tax recalculation in the WordPress admin (order create, order edit, admin single-order page).
> See [index.md](README.md) for the full file map.

---

## Admin Single Order (`SingleOrder.vue`)

**Item-level tax pills:** from `line_meta.tax_config.rates` — one colored pill per rate per item. Strikethrough via `fct-tax-amount--reversed` CSS class (reverse charge orders).

**Setup fee tax rows:** shown for subscription items with a setup fee tax.

**Tax summary box:** same row breakdown as checkout/thank-you, including per-fee rows from `taxSummary.feeTaxLines`.

**Tax recalculation:** Automatic on every save. When the admin saves an order, `reapplyTaxAfterUpdate()` recalculates tax server-side and rewrites `fct_order_tax_rate` rows. The page then calls `fetch()` which reloads the order and refreshes `tax_summary`. No manual "Recalculate Tax" step is needed for normal saves.

**Vue reads:**
- `order.display_tax_lines`
- `order.display_shipping_tax_lines`
- `order.tax_summary`
- `order.is_reverse_charge_tax_order`
- `order.tax_behavior`

---

## `order.tax_summary` Shape (from `TaxSummaryHelper::computeTaxSummary()`)

| Key | Type | Notes |
|---|---|---|
| `shouldRender` | bool | `false` when there is nothing to display |
| `isReverseCharge` | bool | |
| `inclusiveTax` | int | cents — product inclusive tax only (fee portion stripped) |
| `exclusiveTax` | int | cents — product exclusive tax only (fee portion stripped) |
| `feeTaxLines` | array | Per-fee breakdown from `fct_order_meta[fee_tax_lines]`; shape: `[{label, tax_amount, inclusive}]`. Empty for fee-less orders. |
| `inclusiveFeeTax` | int | cents — sum of inclusive fee tax across all `feeTaxLines` |
| `shippingTax` | int | cents — aggregate from `fct_orders.shipping_tax` |
| `shippingTaxLines` | array | Per-rate breakdown from `Order::getDisplayShippingTaxLines()`; shape: `[{label, shipping_tax}]`. Empty on old orders — renderers fall back to aggregate row. |
| `payableTax` | int | `exclusiveTax + exclusiveFeeTax + (isShippingInclusive ? 0 : shippingTax)` |
| `totalOrderTax` | int | `inclusiveTax + inclusiveFeeTax + (isShippingInclusive ? shippingTax : 0) + payableTax` |
| `isShippingInclusive` | bool | Derived from `orderTaxRates` meta `shipping_inclusive` key; falls back to `meta.inclusive` on rows with `shipping_tax > 0`; falls back to `tax_behavior === 2` |
| `reversedTaxTotal` | int | Pre-zeroed total tax on RC orders; 0 on non-RC orders |
| `reversedShippingTax` | int | Pre-zeroed shipping tax on RC orders; 0 on non-RC orders |

---

## Order Model Helpers — Use These, Not Raw Queries

| Method | Returns |
|---|---|
| `Order::getBusinessInfo()` | `business_info` array from `fct_order_meta` |
| `Order::getCustomerTaxNumber()` | `business_info.tax_number` with legacy fallback |
| `Order::hasValidatedCustomerTaxNumber()` | `true` if VIES-validated |
| `Order::getCustomerTaxName()` | VIES-validated business name |
| `Order::isReverseChargeTaxOrder()` | `true` when validated VAT + zero tax totals |
| `Order::getDisplayTaxLines()` | Per-rate display lines from `fct_order_tax_rate` |
| `Order::getDisplayTaxLinesAttribute()` | Serialized (`display_tax_lines`) for API/Vue |
| `Order::getDisplayShippingTaxLines()` | Per-rate shipping tax lines; shape: `{label, shipping_tax}` only (`rate_id` stripped — SEC-002) |
| `Order::getDisplayShippingTaxLinesAttribute()` | Serialized (`display_shipping_tax_lines`) for API/Vue |

Never use `$order->orderTaxRates->first()` directly — use `$order->getPrimaryOrderTaxRate()`.

---

## Admin REST Routes

| Route | Controller | Notes |
|---|---|---|
| `POST /orders/calculate-tax` | `OrderController::calculateTax()` | Pure calc, no DB writes. Max 100 items. Available for third-party integrations. |
| `POST /orders` | `OrderResource::updatedPlaceOrder()` | Calls `applyAdminOrderTax()` after draft creation |
| `POST /orders/{id}` | `OrderResource::update()` → `reapplyTaxAfterUpdate()` | Auto-recalculates and persists tax on every admin order save |
| `GET/POST tax/classes` | `TaxRateController` | Max 6 classes |
| `DELETE tax/classes/{id}` | `TaxRateController` | Migrates all references to Standard before deleting |
| `POST tax/country-status/{country_code}` | `TaxRateController::updateCountryStatus()` | |
| `GET/POST/DELETE tax/product-overrides` | `TaxRateController` | |
| `POST tax/configuration/settings/eu-vat/reset-rates` | `TaxEUController` | Reset OSS rates to defaults |

---

## Admin Vue Components (Tax)

| Component | Purpose |
|---|---|
| `EUVatCrossBorderCard` | Shows current cross-border method with Edit/Stop dropdown |
| `EUVatCrossBorderModal` | 3-option wizard: OSS / Home / Specific |
| `EUVatHomeCountryRegistration` | Inline home-country VAT + per-class rate table |
| `EUVatOssRatesSection` | Collapsible OSS destination-country rates + Reset to default |
| `EUVatRegistrationCard` | Per-country registration list with flag icons |
| `EUVatRegistrationModal` | Add/Edit registration dialog with per-class rates |
| `EUVatTaxOverrideModal` | Add/Edit product or shipping override |
| `EUVatTaxOverridesCard` | Override list table (type, category, class, rate, location) |
| `TaxClassTabs` | Reusable tab bar with Standard-first ordering, add/delete |
| `VariationTaxClass.vue` | Per-variation tax class + inclusion override in product editor |

**`TaxRates.vue`** shows a flat searchable country list with:
- Enable/disable toggle per country (persisted via `fct_meta` mechanism)
- EU shown as a synthetic row linking to the EU VAT settings page
- "Show only collecting" filter toggle

**`TaxConfigurations.vue`** settings fields:

| Field | Setting key | Values |
|---|---|---|
| Tax breakdown display | `checkout_tax_breakdown_display` | `both` / `label` / `tooltip` |
| Price suffix (included) | `price_suffix_included` | string |
| Price suffix (excluded) | `price_suffix_excluded` | string |
