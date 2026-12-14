# Multi-Currency — Edge Cases

> See [README.md](README.md) for the full file map.

---

## Handled

| # | Case | Behaviour |
|---|---|---|
| 1 | Currency switched GBP → USD → GBP | same price: re-pricing always starts from `fx_base` |
| 2 | Rate changes while a shopper is checking out | the cart keeps its locked rate for the lock window; with no hold (0, the default) it takes the new rate and checkout refuses once |
| 3 | Lock expired before paying | checkout refuses once (`fx_prices_updated`), re-prices, reloads; the next attempt goes through |
| 4 | Currency switched in another tab while checkout is open | `fx_currency_changed`, page reloads in the new currency; no order is created |
| 4a | Rate or pricing rules refreshed in another tab, same currency | the page's `fct_shown_quote` no longer matches → `fx_prices_updated`, reload |
| 4b | Lock runs out while checkout's own hooks save the cart | the lock accepted on entry is held for the request (`holdForCheckout()`); if it changed anyway, refused before the order is built (`heldLockChanged()`) |
| 5 | Admin changes a pricing rule mid-checkout | the cart keeps its rules for the lock window, re-priced after; with no hold (0) re-priced at once |
| 6 | Logged-in shopper with no cart cookie | the cart is found by user (`requestCart()`), so page-view re-pricing reaches it |
| 7 | Currency picked by cookie / rate newly set, cart not saved since | the next storefront page view re-prices it (`syncRequestCart()`) |
| 8 | Re-paying an old unpaid order | cart pinned to the order's snapshot; never re-priced, never refused for currency — also after multi-currency is switched off |
| 9 | Renewal of a GBP subscription | GBP at the subscription's rate; no rate lookup, no network |
| 10 | Plan upgrade with a currency chosen | new order and subscription in that currency; credit converted from what was paid |
| 11 | Plan upgrade of an order with an unknown rate | stays in its own currency; if that currency has no rate today either, the path is listed as unavailable and a hand-built link is refused (409) |
| 11a | Upgrade after an unpaid or failed renewal | credited from the latest paid / partially refunded order (`upgradeSourceOrder()`) |
| 12 | Admin adds a product to a GBP order | priced at the order's frozen rate and rules, on screen and on save; the same picked result is never converted twice |
| 13 | Admin edit tries to change an order's currency or rate | ignored; the stored snapshot is kept |
| 14 | Transaction in a different currency than its order | logged and `transaction_mismatch` fires; not dropped |
| 15 | Old foreign-currency orders | `legacy_unknown`; left out of converted totals with a visible count; no rate is filled in later |
| 16 | A currency has no rate | never offered to shoppers or admins |
| 17 | Feed rate jumps more than 10% | not activated; old rate stays; merchant alerted |
| 18 | Feed stops updating | warning after 3 days; sells at the last good rate; never falls back to 1 |
| 19 | Zero-decimal currency (JPY) | whole-unit steps; charm skipped; amounts still ×100; admin coupon records, % line discounts, manual discounts and upgrade credits in whole yen |
| 20 | Three-decimal currency (KWD, BHD) | refused as an additional currency |
| 21 | Page cache | non-base visitors get no-cache + `Vary: Cookie` |
| 22 | Order bump in another currency | shown at the discounted price the cart charges (converted once, not price and discount separately) |
| 23 | Converted coupon copy | can never be saved |
| 24 | Base currency change with orders | refused while multi-currency is on |
| 25 | Emails for a GBP order sent from cron, or during a visitor's request in another currency | rendered in GBP (`CurrencyContext::withCurrencyOf()`) |
| 26 | Shop price filter "under £50" | the slider shows converted bounds; the range maps back to the exact base range whose **shown** prices fall inside it (`StorefrontPrice::rangeToBase()`) |
| 27 | Admin opens the app with a storefront `fct_currency` cookie | admin REST routes resolve to the base currency (`CurrencyContext::isBackOffice()`) |
| 28 | A completed cart is saved by a payment webhook | never re-priced; its order froze the rate |
| 29 | A retried checkout switches the order to another currency | the existing subscription moves to the new currency and snapshot |
| 30 | A rate typed with too many decimals (rounds to 0) or too large | refused (`invalid_rate`), the working rate stays |
| 31 | Admin applies a fixed coupon while editing a GBP order | converted at the order's frozen rate; the save-time re-check uses the same rate |
| 32 | Admin creates a GBP order with a fixed coupon | coupon checked on the base lines, then converted once |
| 33 | Early installment or reactivation of a GBP subscription by a visitor browsing in EUR | cart held to GBP (`CartCurrency::holdToSubscription()`); refused if GBP cannot be quoted |
| 34 | Subscription with no stored currency | its parent order's currency, else the base; never the visitor's |
| 35 | Stripe customer with a GBP subscription buys or upgrades to an EUR subscription | a separate Stripe customer for EUR |

## Known limits

| # | Limit | Notes |
|---|---|---|
| 1 | Shop **sorting** works on base prices | monotonic with global rules, so the order is preserved (the price filter is exact, see #26 above) |
| 2 | The admin add-product picker lists base prices | the line converts when added |
| 3 | A percentage bump discount is taken from the base price, then converted | shown and charged amounts still match |
| 4 | Accounting export: refund tax estimated; mixed inclusive/exclusive orders capped; scheme uses current settings; orders without item tax attribution use the fallback untaxed rule | see [11-accounting-export.md](11-accounting-export.md) |
| 5 | ECB does not publish every currency (e.g. BDT) | manual rates only for those; the export's ECB columns stay empty |
| 6 | Product schema (SEO) stays in the base currency | a URL-based currency strategy is on the roadmap |
| 7 | Admin Create Order with a **fixed** and a percentage coupon together | every coupon converts plainly (the scaling rule applies only when all coupons are plain percentage coupons) |
| 8 | `fluent_cart/currency/rounding_rule` cannot tell a price from a fee | its context has no kind flag |
| 9 | Charm endings are offered for zero-decimal currencies | they are skipped when pricing |
| 10 | The Create Order screen caps a manual discount at the subtotal, ignoring coupons; the Resource API has no server-side cap | the allocator records only what the lines can take |
| 11 | `legacy_base` orders keep rate 1 as trusted after a base-currency change | the base change is refused while multi-currency is on and orders exist |
| 12 | Subscription overview chart and cohorts | one currency at a time; no "All currencies" |
