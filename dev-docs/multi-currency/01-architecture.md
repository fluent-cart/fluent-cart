# Multi-Currency — Architecture

> See [README.md](README.md) for the full file map.

---

## The model

| Term | Meaning | Where |
|---|---|---|
| **Base currency** | The store currency. Product prices are stored in it. Locked once orders exist while multi-currency is on. | `BaseCurrency::get()` (store settings, never filtered per visitor) |
| **Presentment currency** | The currency a shopper sees and pays in. Always the base for the back office (admin pages, admin REST, cron, WP-CLI). | `CurrencyContext::current()` |
| **Rate** | Units of presentment currency per **1** base unit (`1 USD = 0.79 GBP`). `DECIMAL(24,12)`; only rates `CurrencySnapshot::storableRate()` accepts are written. | `fct_currency_rates` (Pro), frozen on `fct_orders.rate` |
| **Quote** | Everything needed to price in a currency: currency, rate, rate_id, source, margin, rounding, charm, adjustment, locked_at. | built by `CartCurrency::freshQuote()` / `quoteFor()` |
| **Snapshot** | The quote frozen on an order / subscription (`config.fx`). | `CurrencySnapshot::make()` |

Amounts are stored as integers ×100 for **every** currency (JPY included), as before.

## Where conversion happens

| Event | Converts? | Rate |
|---|---|---|
| Storefront display | yes | the cart's locked quote, else today's |
| Cart priced | yes | locked on the cart for the rate-lock window (default 0: no hold, follows the current rate) |
| Checkout creates the order | yes | the cart's lock → `orders.rate` + `config.fx` |
| Admin creates an order | yes | today's rate and rules for the chosen currency; coupon records converted with the lines |
| Admin edit adds a product or applies a coupon | yes | the **order's** frozen rate (and rules, for a product) |
| Plan upgrade | yes | today's rate in the shopper's chosen currency, else the paid order's currency; refused when that currency has no usable rate |
| Transaction / refund | no | copied from the order |
| Subscription | no | copied from the parent order |
| Renewal / re-pay | no | copied from the subscription / order |
| Reports | no | divide by the stored rate |

## Boot

`MultiCurrencyModule::register()` is called from `app/Hooks/actions.php` and hooks `init()` onto `fluentcart_loaded`. `init()` adds:

| Hook | Handler | When |
|---|---|---|
| shortcode `fluent_cart_currency_switcher` | `CurrencySwitcher::render` | always |
| `fluent_cart/global_currency_setting` | `presentCurrency` | always — swaps currency / sign / zero-decimal for a presentment visitor |
| `fluent_cart/coupon/resolve_coupons` (p99) | `CouponCurrency::convert` | always |
| `init` (p5) | `handleSwitch` | multi-currency enabled — `?currency=` sets the cookie and re-prices the cart (not a pinned cart, not in the back office) |
| `template_redirect` (p0) | `CartCurrency::syncRequestCart` | enabled — re-prices an out-of-date cart before the page renders |
| `template_redirect` (p1) | `preventCaching` | enabled — no-cache + `Vary: Cookie` for non-base visitors |

Model lifecycle hooks (not filters — model events):

| Model | Event | Call |
|---|---|---|
| `Order` | creating | `CurrencySnapshot::applyToNewOrder()` |
| `OrderTransaction` | creating | `CurrencySnapshot::applyToNewTransaction()` (copies the order's rate; logs a currency mismatch) |
| `Subscription` | creating | `CurrencySnapshot::applyToNewSubscription()` (currency column + snapshot from the parent order) |
| `Cart` | saving / saved | `CartCurrency::reconcile()` / `afterSave()` (coupons re-applied, then `fluent_cart/cart/cart_data_items_updated` with scope `currency_repriced`) |
| `Coupon` | saving | refuses to save a converted copy (`CouponCurrency::isConvertedCopy()`) |

## Pro

| Piece | What it adds |
|---|---|
| `EcbRateProvider` | ECB as a rate provider (opt-in), its note, daily refresh at 16:00 UTC (unscheduled when Pro is deactivated), ECB history for the accounting export |
| `OrderBumpBoot` | Bump offer shown at the price the cart charges |
| `UpgradeHandler` | Upgrade checkout in the shopper's chosen currency, credit conversion; refuses (HTTP 409 page) an upgrade that cannot be priced |
| `AccountingExport` | Reports → Export data, REST and sidebar item; the page itself ships in core (see [11-accounting-export.md](11-accounting-export.md)) |

Pro reaches the free side only through core classes (`CartCurrency`, `PriceConverter`, `StorefrontPrice`) and hooks, guarded with `class_exists` / `method_exists` so an older core still works.
