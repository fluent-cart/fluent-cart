# Tax System — Data Storage Map

> See [index.md](README.md) for the full file map.

---

## Where Each Piece of Tax Data Lives

| Data | Table / Key | Written by | Read by |
|---|---|---|---|
| Order total tax | `fct_orders.tax_total` | `TaxModule::persistTaxRates()` | All order surfaces |
| Order shipping tax | `fct_orders.shipping_tax` | `TaxModule::persistTaxRates()` | All order surfaces |
| Tax behavior (excl/incl/mixed) | `fct_orders.tax_behavior` | `TaxModule::persistTaxRates()` | All order surfaces |
| Per-line tax amount | `fct_order_items.tax_amount` | `CheckoutApi::placeOrder()` | Item-level display |
| Per-line rate breakdown | `fct_order_items.line_meta.tax_config` | `TaxCalculator::getTaxedLines()` | Item pills on all surfaces |
| Per-rate tax totals | `fct_order_tax_rate` | `TaxModule::persistTaxRates()` | Tax summary box, receipts, emails |
| RC original shipping tax (post-order) | `fct_order_tax_rate.meta.reverse_charge_original_shipping_tax` | `TaxModule::prepareOtherData()` | `TaxSummaryHelper::computeTaxSummary()` → all post-order surfaces |
| RC original tax total (post-order) | `fct_order_tax_rate.meta.reverse_charge_original_tax_total` | `TaxModule::prepareOtherData()` | `TaxSummaryHelper::computeTaxSummary()` → all post-order surfaces |
| Business info (VAT ID, company) | `fct_order_meta[business_info]` | `TaxModule::storeBusinessInfoOnOrder()` | All order surfaces |
| Per-fee tax breakdown (post-order) | `fct_order_meta[fee_tax_lines]` | `CheckoutProcessor` (reads from cart `tax_data.fee_tax_lines`) | `TaxSummaryHelper::computeTaxSummary()` → all post-order surfaces |
| EU VAT registrations | `fct_meta[eu_vat_registration]` | `TaxManager::saveEuVatRegistration()` | `TaxCalculator::getRatesFromRegistrations()` |
| Country tax enable/disable | `fct_meta[tax]` | `TaxRateController::updateCountryStatus()` | `TaxManager::isTaxEnabledForCountry()` |
| Product-category overrides | `fct_meta[tax_override]` | `TaxRateController::saveProductOverride()` | `TaxCalculator::setupMaps()` |
| In-flight cart tax | `fc_carts.checkout_data.tax_data` | `TaxModule::maybeRecalculateTaxAmount()` | `CartSummaryRender`, `CartItemRenderer` |
| RC in-flight shipping tax (checkout) | `checkout_data.tax_data.reverse_charge_shipping_tax` | `TaxModule::calculateTax()` | `TaxModule::renderShippingTaxRow()`, `renderTaxSummaryBox()` |
| Subscription tax | `fct_subscriptions.recurring_tax_total` | Subscription checkout path | Subscription renewal, emails |
| Tax class config | `fct_tax_classes.meta` | `TaxRateController::createClass()` | `TaxCalculator::setupMaps()` |
| Tax rates | `fct_tax_rates` | `TaxRateController::createTaxRate()` | `TaxCalculator::getRatesByTaxClasses()` |

---

## In-Flight Cart Tax Data Shape (`checkout_data.tax_data`)

Written back to cart after every recalculation:

```json
{
  "tax_total":                       1900,
  "exclusive_tax_total":             1900,
  "tax_behavior":                    1,
  "store_tax_behavior":              1,
  "tax_country":                     "DE",
  "shipping_tax":                    380,
  "shipping_tax_lines": [
    { "rate_id": 1, "label": "VAT", "rate_percent": 19, "shipping_tax": 380 }
  ],
  "fee_tax":                         40,
  "fee_tax_lines": [
    { "label": "Processing Fee", "tax_amount": 40, "inclusive": false }
  ],
  "signup_fee_tax":                  190,
  "tax_lines": [
    { "rate_id": 1, "label": "VAT", "tax_amount": 1900, "is_compound": false }
  ],
  "valid":                           true,
  "vat_number":                      "FR12345678901",
  "country":                         "FR",
  "reverse_charge_shipping_tax":     380,
  "reverse_charge_tax_total":        1900
}
```

| Field | Notes |
|---|---|
| `tax_total` | Total tax including exclusive + inclusive portions |
| `exclusive_tax_total` | Tax from exclusively-priced items only — used by `estimated_total` filter to add only the exclusive portion to the cart subtotal |
| `tax_behavior` | `1` = exclusive, `2` = inclusive, `3` = mixed |
| `store_tax_behavior` | Always `1` or `2` (never `3`) — used for shipping/fee tax decisions |
| `shipping_tax_lines` | Per-rate breakdown from `TaxCalculator::getShippingTaxByRates()`. Absent on old carts (fallback renders aggregate row). Zeroed to `[]` on reverse charge. |
| `fee_tax` | Total fee tax in cents. Read by `CheckoutApi` and passed to `CheckoutProcessor`. |
| `fee_tax_lines` | Per-fee breakdown: `[{label, tax_amount, inclusive}]`. Stored in `fct_order_meta[fee_tax_lines]` for post-order display. |
| `signup_fee_tax` | Tax on subscription setup fees |
| `reverse_charge_shipping_tax` | Pre-zeroed shipping tax captured before RC zeroing. Only present on RC orders. Unset by the cleanup path when the customer removes their VAT number. |
| `reverse_charge_tax_total` | Pre-zeroed total tax on RC orders |
| `valid` / `vat_number` / `country` | EU VIES validation state — present only when a VAT number was validated |

---

## Reverse Charge Key Naming Pattern

Two keys track the same concept — checkout (transient) vs. post-order (persisted):

| Key | Lives in | Purpose |
|---|---|---|
| `reverse_charge_shipping_tax` | `checkout_data.tax_data` | Transient — checkout widget display only. Unset when customer removes their VAT number. |
| `reverse_charge_original_shipping_tax` | `fct_order_tax_rate.meta` | Persisted — read by `TaxSummaryHelper::computeTaxSummary()` for all post-order surfaces. |
| `reverse_charge_tax_total` | `checkout_data.tax_data` | Transient — checkout display only. |
| `reverse_charge_original_tax_total` | `fct_order_tax_rate.meta` | Persisted — read by all post-order surfaces. |
