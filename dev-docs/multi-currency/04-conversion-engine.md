# Multi-Currency — Conversion Engine

> See [README.md](README.md) for the full file map.

---

## Which currency a request is in — `CurrencyContext`

`CurrencyContext::current()` resolves once per request (memoised, keyed to the base currency; while it is resolving, a nested call gets the base):

| Order | Source | Notes |
|---|---|---|
| 0 | `withCurrency($code, $callback)` stack | rendering an order's email, smart codes, receipt or thank-you page in its own currency |
| 1 | base currency | `isBackOffice()`: admin pages (not admin-ajax), cron, WP-CLI, and FluentCart admin REST routes |
| 2 | held cart currency | a pinned (re-pay) or forced (upgrade) cart — `CartCurrency::heldCurrency(requestCart(…))`; applies **even when multi-currency is off** (the user fallback lookup only while it is on) |
| 3 | base currency | multi-currency off |
| 4 | `chosen()` | `?currency=` or the `fct_currency` cookie, if selectable |
| 5 | `fluent_cart/currency/resolve_for_request` | geo hint; default arg is the base, context `{country}` from `HTTP_CF_IPCOUNTRY` (`XX` / `T1` read as empty); used only if selectable |
| 6 | base currency | fallback |

**Admin REST:** the admin app talks over REST, where `is_admin()` is false. A `fluent-cart/v2/…` route counts as back office unless its first segment is `public`, `cart`, `checkout` or `customer-profile` — so a currency cookie the admin picked up on the storefront never reaches admin screens. Other plugins' routes are left alone.

A currency is **selectable** (`isSelectable()`) when it is the base, or is enabled in settings **and** has a rate. A currency without a rate is never offered.

`chosen()` returns only an explicit choice (param or cookie), and `null` in the back office or with multi-currency off — used by plan upgrades, which must not follow a geo hint.

## Quotes

| Method | Returns |
|---|---|
| `CartCurrency::freshQuote($currency)` | today's active rate + the currency's pricing rules + `locked_at` now; `null` when there is no rate |
| `CartCurrency::quoteFor($currency, $snapshot = null)` | fresh quote, else the snapshot's trusted rate for the same currency, else the base quote |
| `CartCurrency::targetQuote($cart)` | what a cart should be priced at now: pinned lock / the lock a checkout in progress accepted (`holdForCheckout()`) / forced lock (re-quoted in the same currency when expired) / current lock if same currency and not expired / fresh quote / base quote |
| `CartCurrency::currentQuote()` | the quote catalogue prices are shown at for this request (the request cart's target, else fresh) |
| `CartCurrency::upgradeQuote($order)` | plan upgrade quote: the shopper's chosen currency, else the order's; `null` when the order's currency cannot be quoted — see [06-orders-subscriptions.md](06-orders-subscriptions.md) |
| `PlanUpgradeService::orderCurrencyQuote($order)` | a quote in the order's own currency, or `null` (no rate today and no trusted snapshot) |
| `PriceConverter::baseQuote()` | rate 1 in the base currency |

## Converting — `PriceConverter`

| Method | Use for | Formula |
|---|---|---|
| `toPrice($baseCents, $quote)` | **product prices and signup fees** | `base × rate × (1 + adjustment/100)` → `RoundingRules::price()` (step up + charm) |
| `toQuote($baseCents, $quote)` | shipping, coupon amounts, thresholds, discounts | `base × rate` → `RoundingRules::apply()` (smallest unit) |
| `toQuoteUnit($cents, $quote)` | an amount already in the quote's currency (a share of a converted line) | rounded to the currency's smallest unit, as `toQuote()` rounds |
| `unit($quote)` | spreading amounts in whole units | 100 for a zero-decimal currency, else 1 (1 for the base quote) |
| `between($cents, $from, $to)` | moving an amount already in one currency to another (prorate credit) | same currency: `toQuoteUnit()`; else back to base at `$from`'s rate, then `toQuote()` at `$to`. Returns `?int`: **`null`** when either side is a foreign currency without a trusted rate (`unknown`, `legacy_unknown`) — never a 1:1 guess |
| `toBase($cents, $quote)` | approximate inverse (seed for the bound search) | `cents ÷ (rate × (1 + adjustment/100))` |
| `priceBoundToBase($cents, $quote, $upper)` | a shopper's price-filter bound | binary search over `toPrice()`: the highest (upper) / lowest (lower) base price whose **shown** price is inside the bound — exact, never charged money |
| `rulesKey($quote)` | comparing pricing rules | `"rounding|charm|adjustment"` |
| `isBaseQuote($quote)` | | currency is the base, or rate invalid |
| `baseQuote()` | | rate 1 in the base currency, no rules |

`StorefrontPrice` wraps these for the visitor's current quote (`CartCurrency::currentQuote()`):

| Method | Converts with |
|---|---|
| `amount($baseCents)` | `toPrice` — product prices (renderers, `ProductDetail` / `ProductVariation` accessors, the shop price-filter slider bounds, Pro order bump) |
| `fee($baseCents)` | `toQuote` — shipping in `CartHelper` |
| `format($baseCents)` | `amount()` formatted in the current currency |
| `rangeToBase($from, $to)` | `priceBoundToBase()` for both ends — the shop price filter (`ShopResource`) |

## Pricing rules — `RoundingRules`

Set per currency in settings (see [09-configuration.md](09-configuration.md)). Applied by `toPrice()` only.

| Rule key | Step (cents) | Label |
|---|---|---|
| `none` | smallest unit | Round to the smallest unit of the currency |
| `up_0_05` … `up_0_50` | 5, 10, 25, 50 | Round up to 0.05 / 0.10 / 0.25 / 0.50 |
| `up_1`, `up_5`, `up_10`, `up_50`, `up_100` | 100 … 10000 | Round up to 1 / 5 / 10 / 50 / 100 |

| Charm key | Effect |
|---|---|
| `none` | — |
| `minus_0_01` | take off 0.01 (end in .99) |
| `minus_0_05` | take off 0.05 (end in .95) |

- Steps round **up** (`ceil`, with an epsilon so an exact multiple does not move).
- A zero-decimal currency's smallest step is one whole unit (100 stored units, `RoundingRules::unit()`); charm is skipped for it (the settings still offer charm endings for it).
- A charm never takes a price to zero or below; a zero price stays zero.
- The adjustment is `-50` … `100` percent, stored as a short string (`"5"`, `"-2.5"`) by `MultiCurrencySettings::formatAdjustment()`.
- `toQuote()` amounts are rounded to the smallest unit only — the step and charm never apply to them.
- Both results pass through `fluent_cart/currency/rounding_rule` (its context has no price / fee flag; `charm` is `none` for `apply()`); options through `fluent_cart/currency/rounding_rules`.

Worked example, $49.80 at GBP 0.79: none → £39.34 · up_0_50 → £39.50 · up_1 + minus_0_01 → £39.99 · +5% + up_1 + minus_0_01 → £41.99.

The admin JS mirror is `resources/admin/utils/support/CurrencyPricing.js` (`toPrice`, `orderQuote`, `shopperRate` — the rate after the store margin, as `ExchangeRateService::current()` applies it), used by the settings preview and the order-edit modal; `tests/js/currency-pricing.test.js` keeps it equal to the PHP.

## The quote fingerprint

`CartCurrency::quoteRevision($cart)` is the first 12 hex characters of an md5 of `CURRENCY|rate`, plus `|rules` when the rules are not the defaults (so a page rendered before rules existed keeps its fingerprint). The checkout page carries it as `fluentcart_checkout_vars.quote_revision`; see [05-storefront-cart-checkout.md](05-storefront-cart-checkout.md).
