# Tax System — Developer Reference Index

> **Last updated:** 2026-06-18
> **Implementation status:** Stages 1–2 done. Stages 3–4 (refund tax, subscription renewal tax) are TODO.

---

## File Map

| File | What it covers |
|---|---|
| [01-architecture.md](01-architecture.md) | Overview, single calculator, key files, high-level entry points |
| [02-database-schema.md](02-database-schema.md) | All FC tax tables: `fct_tax_classes`, `fct_tax_rates`, `fct_order_tax_rate`, `fct_orders`, `fct_order_items`, `fct_order_meta`, `fct_meta`, `fct_subscriptions` |
| [03-data-storage-map.md](03-data-storage-map.md) | Where every piece of tax data lives, who writes it, who reads it; in-flight cart `tax_data` shape |
| [04-calculation-engine.md](04-calculation-engine.md) | Rate resolution, calculation formula, rounding modes, compound tax, shipping tax, `persistTaxRates()` |
| [05-checkout-display.md](05-checkout-display.md) | Customer checkout: VAT/tax field, B2B section, item badges, item tooltips, tax summary box, breakdown display modes |
| [06-admin-display.md](06-admin-display.md) | Admin order view: per-item tax pills, tax summary, auto-recalculation, admin REST routes, Vue components |
| [07-post-order-display.md](07-post-order-display.md) | Thank-you page, receipt/PDF, transactional emails, customer account order, shortcode/invoice PDF |
| [08-eu-vat.md](08-eu-vat.md) | EU VAT modes (OSS/home/specific), reverse charge logic, VIES validation, registration API, backward compat |
| [09-configuration.md](09-configuration.md) | Global settings (`wp_options`), per-variation tax settings, price suffix, jurisdiction resolution |
| [10-hooks.md](10-hooks.md) | All registered hooks table, hook payloads, third-party extension filters |
| [11-edge-cases.md](11-edge-cases.md) | 33 acknowledged + handled edge cases; 11 known gaps not yet implemented |

---

## Quick Reference

### Key Classes

| Class | Path | Role |
|---|---|---|
| `TaxCalculator` | `app/Modules/Tax/TaxCalculator.php` | Authoritative calculator |
| `TaxModule` | `app/Modules/Tax/TaxModule.php` | Hook orchestration + checkout renderers |
| `TaxManager` | `app/Services/Tax/TaxManager.php` | Config singleton, EU lookups |
| `AdminOrderTaxService` | `app/Services/Tax/AdminOrderTaxService.php` | Admin order wrapper (no live cart) |
| `TaxSummaryHelper` | `app/Services/Renderer/Receipt/TaxSummaryHelper.php` | Shared display computation |

### Key Methods

| Method | What it does |
|---|---|
| `TaxModule::persistTaxRates()` | Writes `fct_order_tax_rate` rows for an order (static, called from checkout + admin) |
| `TaxSummaryHelper::computeTaxSummary(Order)` | Returns the structured `tax_summary` object used by all PHP surfaces |
| `Order::getCustomerTaxNumber()` | Returns VAT ID from `business_info` with legacy `vat_tax_id` fallback |
| `Order::isReverseChargeTaxOrder()` | `true` when VIES-validated VAT + zero tax totals |
| `Order::getDisplayTaxLines()` | Per-rate display lines from `fct_order_tax_rate` |
| `AdminOrderTaxService::calculate()` | Runs TaxCalculator for admin-created orders (no cart session) |

### Common Pitfalls

- **Never write `country_registrations` to wp_options directly** — use `TaxManager::saveEuVatRegistration()`
- **Never use `$order->orderTaxRates->first()`** — use `$order->getPrimaryOrderTaxRate()`
- **Never gate "Bill To" on `fulfillment_type === 'physical'`** — hides reverse-charge declaration for digital orders
- **Never label the VAT field "EU VAT"** — it's globally collected, label is `VAT/Tax ID`
- **Prorate credit is NOT `discount_total`** — it is post-tax; see edge case #32 in [11-edge-cases.md](11-edge-cases.md)
- **`app/Services/Tax/TaxCalculator.php` was deleted** in the 1.3.28 upgrade — use `app/Modules/Tax/TaxCalculator.php`
