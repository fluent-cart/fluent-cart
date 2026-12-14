# Multi-Currency — Developer Reference Index

> **Last updated:** 2026-10-12 — checked against the code at `c5f2c34bba` (stack PRs #2985–#3019, fixes #3022, #3056, #3057; Pro #433–#435, #438).
> **Integration branch:** `feat/multi-currency-implementation` in both fluent-cart and fluent-cart-pro; each stack PR merges into it.
> **Status:** Built and tested. Open: three tax questions for the expert, paid rate feed, currency in the URL.
> **Authoritative:** files 01–12 describe the code as it is.

---

## File Map

| File | What it covers |
|---|---|
| [01-architecture.md](01-architecture.md) | The model (base vs presentment currency, convert once), key classes, module boot, entry points |
| [02-database-schema.md](02-database-schema.md) | Tables and columns added or changed, migrations, DB versions, data backfills |
| [03-data-storage-map.md](03-data-storage-map.md) | Where every piece of currency data lives, who writes it, who reads it; JSON shapes |
| [04-conversion-engine.md](04-conversion-engine.md) | `PriceConverter`, `RoundingRules`, quotes, pricing rules, `CurrencyContext` resolution |
| [05-storefront-cart-checkout.md](05-storefront-cart-checkout.md) | Display, switcher, cart rate lock, page-view re-price, checkout snapshot and refusals, gateways |
| [06-orders-subscriptions.md](06-orders-subscriptions.md) | Snapshots, admin create / edit, renewals, re-pay, plan upgrades, Stripe customer per currency, refunds, emails and invoices |
| [07-reports.md](07-reports.md) | Per-currency reports, "All currencies (in base)", customer LTV, retention |
| [08-exchange-rates.md](08-exchange-rates.md) | Rate storage and validation, manual rates, ECB provider (Pro), margin, sanity band, staleness, legacy orders, ECB history |
| [09-configuration.md](09-configuration.md) | The settings option, the admin screen, REST endpoints |
| [10-hooks.md](10-hooks.md) | Every hook with payload and location |
| [11-accounting-export.md](11-accounting-export.md) | Reports → Export (page in core, data in Pro): rows, columns, REST, rules |
| [12-edge-cases.md](12-edge-cases.md) | Handled edge cases and known limits |

---

## Quick Reference

### The one rule

**Convert once, then freeze.** An amount is converted from the base currency only when it is first written onto an order (or shown / priced in a cart). The order stores the rate; its transactions, subscription, renewals and refunds copy it. Reports divide by the stored rate; they never look a rate up.

### Key Classes

All in `app/Modules/MultiCurrency/` unless noted.

| Class | Role |
|---|---|
| `MultiCurrencyModule` | Boot: hooks, shortcode, switch handler, no-cache headers |
| `Services\BaseCurrency` | The store's base currency (never the visitor's) |
| `Services\CurrencyContext` | The presentment currency for this request (base for the back office) |
| `Services\MultiCurrencySettings` | Settings option, enabled currencies, pricing rules |
| `Services\ExchangeRateService` | Resolves a rate through `fluent_cart/currency/exchange_rate` and applies the margin; storage is Pro's `RateStore` |
| `Services\PriceConverter` | Base ↔ presentment amounts at a quote |
| `Services\RoundingRules` | Rounding steps and charm endings |
| `Services\StorefrontPrice` | Catalogue prices and fees in the visitor's currency |
| `Services\CartCurrency` | Cart lock, re-pricing, checkout snapshot, upgrade quote, subscription hold |
| `Services\CurrencySnapshot` | The `config.fx` snapshot on orders, transactions, subscriptions; rate validation (`storableRate()`) |
| `Services\CouponCurrency` | Converted (never saved) coupon copies; an order's coupon quote for admin edits |
| `Services\ReportCurrency` / `Services\BaseAmountSql` | Report scoping and base-currency SQL |
| `Services\CurrencySwitcher` | `[fluent_cart_currency_switcher]` |
| `Services\MultiCurrencyAdmin` | Currencies offered in admin create-order |
| Pro `app/Modules/MultiCurrency/EcbRateProvider.php` | ECB daily rates and history |
| Pro `app/Modules/AccountingExport/*` | Reports → Export data (service, REST, sidebar item) |

Outside the module: `PlanUpgradeService` (upgrade quotes), `ReportHelper::processParams()` (report currency opt-in), `DBMigrator::maybeMigrateCurrencySchema()` (schema).

### Common Pitfalls

- **Never call `CurrencySettings::get('currency')` and assume it is the base.** On storefront requests it returns the visitor's currency. Use `BaseCurrency::get()` for the base.
- **Never convert a product price with `PriceConverter::toQuote()`.** Prices use `toPrice()` (rate + adjustment + rounding + charm); `toQuote()` is for shipping, coupons and thresholds.
- **Never re-convert a stored amount.** Order, transaction, subscription and renewal amounts are already in their currency.
- **Never guess a rate.** An order without a known rate is `legacy_unknown` and is left out of converted totals.
- **Never use a cart item's `unit_price` as a base price.** Use `CartCurrency::baseUnitPrice($item)` (`other_info.fx_base`).
- **The amounts are ×100 for every currency**, zero-decimal ones (JPY) included. A converted amount is always in whole units of its currency: `RoundingRules::unit()` / `PriceConverter::unit()` is 100 for a zero-decimal currency.
- **Never pass `true` to `ReportHelper::processParams()` unless the report reads `ReportCurrency::ordersTable()` / `subscriptionsTable()`.** Without it, an "All currencies" request is read as the base currency.
- **Never convert an amount from an untrusted rate.** `PriceConverter::between()` returns `null` for it; keep the amount in its own currency or refuse.
