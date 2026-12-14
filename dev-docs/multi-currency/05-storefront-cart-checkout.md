# Multi-Currency — Storefront, Cart and Checkout

> See [README.md](README.md) for the full file map.

---

## Choosing a currency

| Way | Detail |
|---|---|
| URL | `?currency=GBP` on any storefront URL — `MultiCurrencyModule::handleSwitch()` (init, p5) sets the cookie and saves the cart so it re-prices immediately (a pinned cart is left alone). For links a store shares; the switchers never add it |
| Cookie | `fct_currency`, 30 days, `SameSite=Lax`, readable by JS. A switcher writes it in the browser from `CurrencyContext::cookieTemplate()`, which has the server cookie's path and domain, so the browser replaces that cookie and keeps one |
| Shortcode | `[fluent_cart_currency_switcher]` — a `<select name="currency">` that writes the cookie and reloads the page without `?currency=` (an earlier one in the URL would win over the cookie). Without JavaScript its Change button sends the GET form with `?currency=`. The form keeps the page's own query (cart hash, `page_id`, shop filters) as hidden fields; each instance gets a unique id; renders nothing unless 2+ currencies are selectable. Its attributes reach `fluent_cart/currency_switcher/render` unchanged, so a plugin can replace the markup — Pro does, with a flag button that opens its dropdown and reads the options below |
| Block | `fluent-cart/currency-switcher` (`CurrencySwitcherBlockEditor`, editor source `resources/admin/BlockEditor/CurrencySwitcher/`) — renders `CurrencySwitcher::render()` inside the block wrapper (no wrapper when it renders nothing). Declares the shortcode's options as attributes and allowlists them before render. The editor preview comes from `fluent_cart/currency_switcher/editor_preview`: core's select by default, Pro's button when Pro takes it over; the sidebar options show only for the button, since core's select ignores them |
| Geo | `fluent_cart/currency/resolve_for_request` filter (no default geo logic) |

### Switcher options (shortcode attribute = block attribute)

Read by Pro's `CurrencyDropdownRenderer::renderButton()`. Core's `<select>` ignores them. Unknown values fall back to the default, in the block (`CurrencySwitcherBlockEditor::render()`) and in Pro. The button and the list take the same label values (`name_code`, `name`, `code`, `symbol`, `flag`) with different defaults; the block's sidebar offers the same choices in both sections.

| Attribute | Values (default first) | Effect |
|---|---|---|
| `display` | `''` (code with sign), `name_code`, `name`, `code`, `symbol`, `flag` | Button label. `flag` shows only the flag; the code stays as screen-reader text, and a currency with no flag shows its code |
| `symbol` | `''`, `yes`, `no` | Adds or drops the sign. `''` keeps the old rule (only the default display carries the sign), so `display="code"` stays `GBP`. Ignored for `symbol` and `flag` |
| `flag` | `yes`, `no` | Flag on the button. Ignored for `display="flag"` |
| `flag_position` | `left`, `right` | The renderer outputs the flag before or after the label (no CSS reorder) |
| `list_display` | `''` (name and code), `name_code`, `name`, `code`, `symbol`, `flag` | Row label. `flag` removes the label element and sets the link's `aria-label` to "Name (CODE)"; the row flag can't be removed then |
| `list_symbol` | `no`, `yes` | Adds the sign to each row. Ignored for `symbol` and `flag` |
| `list_flag` | `yes`, `no` | Row flags. Ignored for `list_display="flag"` |
| `list_flag_position` | `left`, `right` | Row flag before or after the label |

The dropdown panel is one per page (printed in `wp_footer`), so the `list_*` options ride on the button as `data-list-display`, `data-list-symbol`, `data-list-flag` and `data-list-flag-position`. `currency-dropdown.js` applies them each time that button opens the panel: it rewrites or removes row labels, and removes the row flag elements, moves them after the label, or puts them back where they were rendered. Nothing is hidden with CSS. A trigger without them (a nav menu item) gets the rows back as rendered, including `item_html` filter output.

## Display

Every storefront price read goes through `StorefrontPrice` so the shown price equals the price the cart will charge: `ProductRenderer`, `ProductCardRender`, `PricingTableRenderer`, `ProductFilterRender`, `ProductDetail` / `ProductVariation` formatted accessors, `CartItemRenderer` (promo original), pro `OrderBumpBoot`.

`fluent_cart/global_currency_setting` is filtered by `MultiCurrencyModule::presentCurrency()` so `CurrencySettings::get()` — full array **and** keyed reads — returns the visitor's currency, sign and zero-decimal flag. Gateways reading `CurrencySettings::get('currency')` therefore charge in the cart's currency.

**Caching:** for a non-base visitor `preventCaching()` defines `DONOTCACHEPAGE`, sends no-cache headers and `Vary: Cookie`. Base-currency visitors keep full page caching. Product schema stays in the base currency.

## The cart

A cart is priced in **one** currency at **one** locked quote (`checkout_data.fx`).

| Step | Method |
|---|---|
| Item added | `stampBase()` records `other_info.fx_base` (the base price) |
| Cart saved | `reconcile()` (Cart `saving`): computes `targetQuote()`; re-prices every item not already priced at it (`isItemPricedAt()`: currency, rate and rules) with `priceItem()`; refreshes the lock. Skipped for back-office saves, pinned carts and completed carts |
| After a re-price | `afterSave()` (Cart `saved`) re-applies coupons in the new currency, then fires `fluent_cart/cart/cart_data_items_updated` with scope `currency_repriced` so tax and shipping are recalculated (with or without coupons) |
| Storefront page view | `syncRequestCart()` (`template_redirect` p0): re-prices an out-of-date cart before the page renders, so the cart drawer matches the page |

`priceItem()` always starts from `fx_base`, so GBP → USD → GBP returns the same price. It also drops reverse-charge originals kept from the old currency (`line_meta.original_unit_price`, `reverse_charge_adjustment`, `other_info.original_signup_fee`) so reverse charge is worked out again. `syncRequestCart()` and the currency resolution find the cart the way core does (`requestCart()`): the instant-checkout `fct_cart_hash` param, the cart cookie (`Cookie::getCartHash()`), else a logged-in shopper's latest non-completed `global` cart (index `fct_carts_user_group_updated_idx`). A completed cart is never returned. It never creates a cart.

**Rate lock:** `rate_lock_minutes` (default 0, filter `fluent_cart/currency/rate_lock_ttl`). Inside the window a cart keeps its rate and rules even if the admin changes them; after it, the next save or page view re-prices. With 0 there is no hold: a lock stands only while it still matches the current rate and rules, so a new rate shows at once and checkout refuses once if it changed after the page was shown. A lock whose currency has no current rate (an upgrade held to its subscription's rate) stands. When the hold is above 0, saving a rate tells the admin that carts keep the old rate for up to that many minutes.

Coupons: fixed amounts, `min_purchase_amount`, `max_discount_amount` and `max_purchase_amount` are base amounts; `CouponCurrency::convert()` (filter `fluent_cart/coupon/resolve_coupons`, p99) converts them with `toQuote()` at the cart's lock, on a copy registered so it can never be saved (`Coupon` saving refuses it).

Shipping: `CartHelper` converts flat / per-class / tiered shipping with `StorefrontPrice::fee()` (plain conversion, no pricing rules).

## Checkout

`CheckoutApi::placeOrder()` checks the currency on the cart **as submitted**, before coupon revalidation, tax, shipping and fee hooks run (each of those saves the cart, and a save re-prices an expired lock):

1. `CartCurrency::checkoutSnapshot($cart, $shownCurrency, $shownQuote)` — the page posts `fct_shown_currency` and `fct_shown_quote` (from `fluentcart_checkout_vars.currency` / `.quote_revision`, set in `AssetLoader`).
2. Accepted: `CartCurrency::holdForCheckout($cart)` holds that lock for the rest of the request — `targetQuote()` returns it, so every stage prices at the same rate even if the lock runs out mid-checkout.
3. Just before the order is built: `CartCurrency::heldLockChanged($cart)` refuses (`fx_prices_updated`) if the cart's lock is no longer the held one (currency, rate or rules).

| Situation | Result |
|---|---|
| Base-currency cart, base visitor | base snapshot |
| Cart without a lock / base-priced, visitor in another currency | cart saved (re-priced) → `fx_prices_updated` |
| Lock expired, or lock currency ≠ request currency | cart saved → `fx_prices_updated` ("Prices were updated to today's exchange rate…") |
| Page showed another currency than the cart is in (switched in another tab) | cart saved → `fx_currency_changed` ("Your currency changed to %s…") |
| Same currency, but the page's `fct_shown_quote` ≠ `quoteRevision()` (another tab refreshed the rate or rules) | `fx_prices_updated` |
| Pinned cart | the order's snapshot, never refused for currency |
| Otherwise | `CurrencySnapshot::make()` from the lock (rate, source, rate_id, margin, rounding, charm, adjustment, captured_at = locked_at) |

A refusal (`CheckoutApi::refuseForCurrency()`) releases the hold, stores the message in `checkout_data.__checkout_error_notices`, saves the cart and answers HTTP 423 with `reload: true`; `FluentCartCheckoutHandler.js` reloads the page (dropping `?currency=`) so the total and payment form match what will be charged, then shows the notice. A refresh of the lock at the same rate and rules keeps the fingerprint and forces no reload.

The snapshot is passed to `CheckoutProcessor` as `currency_snapshot`, and `CurrencySnapshot::applyToNewOrder()` writes it on the order. A retried checkout of the same order in another currency moves its existing subscription to the new currency and snapshot.

## Gateways

Stripe and PayPal send the cart currency. Mollie, Authorize.Net and Paddle read `CurrencySettings::get('currency')`, which resolves to the cart currency on storefront requests. Gateway webhooks / IPNs compare the paid currency case-insensitively (`currency_mismatch` errors in `StripeGateway/Confirmations.php`, `PayPalGateway/Processor.php`).
