# Tax System — Architecture Overview

> **Last updated:** 2026-06-18
> See [index.md](README.md) for the full file map.

---

## What the Tax System Does

FluentCart calculates, persists, and displays transaction taxes across: checkout, order confirmation (thank-you page), receipt/PDF, transactional emails, the admin single-order page, and the customer-account order page.

Tax is calculated at three moments:
1. **Live** — during checkout as the customer types their address (debounced 400ms)
2. **On placement** — server-side recalc at order placement (writes to DB)
3. **Admin** — when an admin creates or edits an order

---

## Single Calculator

FluentCart uses one authoritative tax calculator:

| Calculator | Path | Used by |
|---|---|---|
| **Main** | `app/Modules/Tax/TaxCalculator.php` | Checkout, admin order create/edit, all tax paths |

`app/Services/Tax/AdminOrderTaxService.php` is a thin static wrapper around this same calculator for admin-created orders that have no live cart session.

---

## Key Files

| File | Role |
|---|---|
| `app/Modules/Tax/TaxCalculator.php` | Authoritative calculator — rate resolution, formula, rounding |
| `app/Modules/Tax/TaxModule.php` | Hook orchestration, persistence (`persistTaxRates()`), all checkout renderers |
| `app/Services/Tax/TaxManager.php` | Config singleton, EU rate lookup, country toggle |
| `app/Services/Tax/AdminOrderTaxService.php` | Admin order wrapper (no live cart needed) |
| `app/Services/Tax/tax.php` | Entry point for hardcoded country/EU VAT rate presets |
| `app/Services/Tax/rates/europe.php` | EU + EEA rate presets |
| `app/Services/Tax/rates/americas.php` | US (all 50 states + territories), Canada, Latin America |
| `app/Services/Tax/rates/asia.php` | ~50 Asian countries |
| `app/Services/Tax/rates/africa.php` | ~50 African countries |
| `app/Services/Tax/rates/oceania.php` | Australia, NZ, Pacific |
| `app/Models/Order.php` | Normalized tax display helpers, accessors |
| `app/Models/TaxRate.php` | `fct_tax_rates` ORM |
| `app/Models/TaxClass.php` | `fct_tax_classes` ORM |
| `app/Models/OrderTaxRate.php` | `fct_order_tax_rate` ORM |
| `app/Services/Renderer/VatFieldRenderer.php` | VAT number input field (all countries) |
| `app/Services/Renderer/CartItemRenderer.php` | Line-item badge/tooltip render hooks |
| `app/Services/Renderer/Receipt/ThankYouRender.php` | Thank-you page |
| `app/Services/Renderer/Receipt/ReceiptRenderer.php` | Receipt / PDF |
| `app/Services/Renderer/Receipt/TaxSummaryHelper.php` | Shared tax summary computation (all PHP surfaces) |
| `app/Views/emails/parts/items_table.php` | Email order items + tax rows |
| `app/Services/ShortCodeParser/Parsers/OrderParser.php` | Shortcode invoice / PDF tax summary |
| `app/Views/emails/parts/subscription_item.php` | Subscription email tax |
| `resources/admin/Modules/Orders/SingleOrder.vue` | Admin order page tax display |
| `resources/public/customer-profile/Vue/SingleOrder.vue` | Customer account order tax display |
| `resources/public/checkout/TaxService.js` | VAT validation UI |
| `resources/public/checkout/DataWatcher.js` | Address field watcher |

---

## Entry Points (high-level)

```
1. Address field change (checkout)
   DataWatcher.js (debounce 400ms) → AJAX save_checkout_data
   → TaxModule::maybeRecalculateTaxAmount()

2. Cart item change
   Cart::addItem() / removeItem() / updateItem()
   → action: fluent_cart/cart/cart_data_items_updated
   → TaxModule::recalculateTax()

3. Order placement
   CheckoutApi::placeOrder()
   → action: fluent_cart/checkout/prepare_other_data
   → TaxModule::prepareOtherData() ← WRITES fct_order_tax_rate

4. Admin order create / edit
   OrderResource::updatedPlaceOrder() / update()
   → AdminOrderTaxService::calculate() → TaxCalculator → persistTaxRates()
```

Full entry-point detail is in [04-calculation-engine.md](04-calculation-engine.md).
