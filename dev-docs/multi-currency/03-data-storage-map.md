# Multi-Currency — Data Storage Map

> See [README.md](README.md) for the full file map.

---

## Where each piece lives

| Data | Where | Written by | Read by |
|---|---|---|---|
| Settings | option `multi_currency_settings` (`fct_meta` via `fluent_cart_update_option`) | `MultiCurrencySettings::save()` | `MultiCurrencySettings::get()` |
| Exchange rates | `fct_currency_rates` (FluentCart Pro) | Pro `RateStore::record()` (manual, providers) | Pro `RateStore::activeRow()`, answering core's `ExchangeRateService::current()` through `fluent_cart/currency/exchange_rate` |
| Visitor's chosen currency | cookie `fct_currency` (30 days), or `?currency=` | `CurrencyContext::choose()` | `CurrencyContext::chosen()` / `current()` |
| Cart rate lock | `fct_carts.checkout_data.fx` | `CartCurrency::reconcile()`, `pin()`, `force()` | `CartCurrency::lock()`, `targetQuote()`, `checkoutSnapshot()`, `quoteRevision()` |
| Lock accepted by a checkout in progress | memory, for the request (`CartCurrency::holdForCheckout()`) | `CheckoutApi::placeOrder()` | `targetQuote()`, `heldLockChanged()` |
| Item base price | cart item `other_info.fx_base` | `CartCurrency::stampBase()` | `CartCurrency::priceItem()`, `baseUnitPrice()` |
| Item priced-at | cart item `other_info.fx` | `CartCurrency::priceItem()` | `CartCurrency::isItemPricedAt()` |
| Order rate | `fct_orders.rate` | `CurrencySnapshot::applyToNewOrder()` | reports, LTV, export |
| Order snapshot | `fct_orders.config.fx` | `CurrencySnapshot::applyToNewOrder()` (from the checkout / admin snapshot) | `CurrencySnapshot::fromOrder()` |
| Transaction rate | `fct_order_transactions.rate` | `CurrencySnapshot::applyToNewTransaction()` | reports |
| Subscription currency | `fct_subscriptions.currency` + `config.fx` | `CurrencySnapshot::applyToNewSubscription()` | renewals, MRR, upgrades |
| Customer stats | `fct_customers.purchase_value`, `ltv`, `aov` | `Customer::recountStat()` | customer screens, FluentCRM LTV |
| Stripe customer for a subscription currency | customer meta `stripe_customer_id_{currency}` (lowercase) | `StripeHelper::createOrGetStripeCustomer()` | `StripeHelper::createOrGetStripeCustomer()` |
| Page's shown currency and quote (checkout) | JS `fluentcart_checkout_vars.currency` / `.quote_revision` → POST `fct_shown_currency` / `fct_shown_quote` | `AssetLoader` / `FluentCartCheckoutHandler.js` | `CheckoutApi::placeOrder()` → `CartCurrency::checkoutSnapshot()` |

## Order snapshot — `fct_orders.config.fx`

```json
{
  "currency":      "GBP",
  "base_currency": "USD",
  "rate":          "0.790000000000",
  "rate_id":       42,
  "source":        "manual",
  "captured_at":   "2026-09-27 06:00:00",
  "margin":        "0",
  "rounding":      "up_1",
  "charm":         "minus_0_01",
  "adjustment":    "5",
  "decimals":      2
}
```

| `source` | Meaning | In converted reports |
|---|---|---|
| `base` | Base-currency order, rate 1 | yes |
| `manual` | Merchant-entered rate | yes |
| `ecb` / provider slug | Provider rate | yes |
| `external` | A real rate with no named source | yes |
| `legacy_base` | Pre-feature order in the base currency | yes |
| `legacy_unknown` | Pre-feature order in another currency; rate never known | **no** (counted as excluded) |
| `unknown` | Foreign order created without a rate (a signal) | **no** |

`CurrencySnapshot::hasTrustedRate()` is false only for `unknown` and `legacy_unknown`.

## Cart lock — `fct_carts.checkout_data.fx`

```json
{
  "currency":   "GBP",
  "rate":       "0.790000000000",
  "rate_id":    42,
  "source":     "manual",
  "margin":     "0",
  "rounding":   "up_1",
  "charm":      "minus_0_01",
  "adjustment": "5",
  "locked_at":  "2026-10-03 06:00:00"
}
```

A completed cart is never re-priced (its order froze the rate); neither is a cart saved from the back office.

| Flag | Set by | Meaning |
|---|---|---|
| none | `reconcile()` | normal cart: re-priced once the lock is older than the rate-lock window (with no hold: once its rate or rules are no longer current), or when the visitor's currency or the pricing rules change |
| `"pinned": true` | `pin()` (CustomCheckout re-pay / renewal invoice) | the order's rate forever; never re-priced, never expires, kept when multi-currency is switched off |
| `"forced": true` | `force()` (Pro plan upgrade) | held to that currency, also when multi-currency is switched off; an expired lock re-quotes in the same currency |

## Cart item keys

```json
"other_info": {
  "fx_base": { "unit_price": 4980, "signup_fee": 0 },
  "fx":      { "currency": "GBP", "rate": "0.790000000000", "rules": "up_1|minus_0_01|5" }
}
```

`rules` is `PriceConverter::rulesKey()` — rounding | charm | adjustment. An item without `rules` counts as priced under the defaults (`none|none|0`), so carts from before pricing rules are not re-priced. A line rebuilt from its base price keeps `fx_base` and is marked base-priced (`CartCurrency::asBasePriced()`), so the next save converts it again.

## Settings option — `multi_currency_settings`

```json
{
  "enabled":           "yes",
  "currencies": [
    { "code": "GBP", "rounding": "up_1", "charm": "minus_0_01", "adjustment": "5" },
    { "code": "BDT", "rounding": "none", "charm": "none",       "adjustment": "0" }
  ],
  "rate_lock_minutes": 0,
  "rate_provider":     "manual",
  "rate_margin":       0
}
```
