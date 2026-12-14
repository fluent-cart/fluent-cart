# Multi-Currency — Orders, Subscriptions, Refunds

> See [README.md](README.md) for the full file map.

---

## The snapshot on new records

| Record | On `creating` | Source of the snapshot |
|---|---|---|
| Order | `CurrencySnapshot::applyToNewOrder()` | the `config.fx` passed in when its currency matches the order (checkout and admin pass it; `RenewalService` / `SubscriptionService` pass `CurrencySnapshot::fromSubscription()`), else `make($order->currency, $order->rate)` → `base`, `external` or `unknown`. `orders.rate` is set from the snapshot |
| Transaction | `CurrencySnapshot::applyToNewTransaction()` | copies the order's rate; a different currency is logged and fires `fluent_cart/currency/transaction_mismatch` (never silently dropped) |
| Subscription | `CurrencySnapshot::applyToNewSubscription()` | `currency` column + `config.fx` from the parent order — only when the parent's snapshot is in the subscription's currency (`parentSnapshot()`); otherwise a fresh `make()` (no borrowed rate) |

An order's currency and rate are **immutable**: `OrderResource::update()` strips `currency`, `rate` and `config.fx` from an admin edit and keeps the stored snapshot.

## Which currency each payment uses

| Payment | Currency | Rate & rules |
|---|---|---|
| Checkout | the cart's | the cart lock |
| Admin create order | the currency picked in Create order (`MultiCurrencyAdmin::orderCurrencies()` lists the base + currencies with a rate; anything else is refused with `invalid_currency`) | today's; admin enters base prices, item prices and signup fees use `toPrice()`, discounts and shipping `toQuote()` — see below |
| Admin edit — product added | locked to the order's | the order's own frozen rate and rules (`OrderItemResource` prices a new catalogue line from the variation's stored base price when the order has a trusted foreign rate; the add-product modal shows the same number before saving via `CurrencyPricing.js`) |
| Admin edit — coupon applied / re-applied | the order's | `CouponResource` passes `CouponCurrency::orderQuote($order)` to `CouponServiceAdmin::withCurrencyQuote()`: saved coupons' fixed amounts and thresholds convert at the order's frozen rate; none for base orders or untrusted rates. The save-time re-check (`validateOrderCoupons()`) takes the same quote |
| Re-pay unpaid order / renewal invoice | the order's | `CustomCheckout` pins the instant cart (`CartCurrency::pin()`); never re-priced |
| Automatic renewal (cron, Stripe / PayPal webhooks) | the subscription's | copied (`CurrencySnapshot::fromSubscription()`); no rate lookup |
| Early installment / reactivation (Pro) | the subscription's | `CartCurrency::holdToSubscription()`: subscription amounts pinned at its rate; a catalogue-price reactivation converted at today's rate, else the subscription's trusted rate. No quote → refused, never a base-currency cart |
| Refund | the original | the original order's rate |
| **Plan upgrade / downgrade** | the shopper's **chosen** currency, else the paid order's | today's rate and rules — a new order and a new subscription |

## Admin Create Order in another currency

`OrderResource::updatedPlaceOrder()` converts what the admin entered (base amounts) at today's quote for the picked currency:

| Piece | Rule |
|---|---|
| Item prices, signup fees | `toPrice()` (pricing rules apply, as on the storefront) |
| Shipping, manual discount, fixed / mixed coupon line discounts | `toQuote()`; a line's coupon discount is capped at the converted line |
| Percentage coupons only (no fixed coupon, no `max_discount_amount` cap) | each line's coupon discount is scaled with the line (`converted price ÷ base price`), in whole units (`toQuoteUnit()`), so it follows the rounded price |
| Coupon records (`applied_coupons`) | `convertAdminAppliedCoupons()` converts each record, then — when the base records match the base line discounts — reconciles them to the order's converted coupon total exactly: a shortfall goes on the largest coupon, a surplus is taken from the largest first, none below 0 |
| Manual discount | `distributeManualDiscount()` spreads it by subtotal share in whole units of the currency (`PriceConverter::unit()`); each line takes at most its subtotal less its coupon discount; the remainder goes out in equal whole-unit rounds (bounded by the line count), and anything over the lines' capacity is not recorded on the lines |
| Coupon re-check | `CouponResource::validateOrderCoupons()` runs on the base lines the admin entered, before conversion |
| Snapshot | `CurrencySnapshot::make()` from the quote (source, rate_id, margin, rules) |

Zero-decimal currencies (JPY) get whole units everywhere above.

## Plan upgrades

An upgrade goes through a full checkout: a new order and subscription; the old subscription is cancelled at the gateway (pro `UpgradeHandler::handleUpgradePlanCompleted()`).

| Piece | Rule |
|---|---|
| Order credited from | `PlanUpgradeService::upgradeSourceOrder($order)`: the subscription's latest **paid or partially refunded** renewal, else the order itself (an unpaid / failed renewal never counts). The portal and Pro's upgrade link use the same rule |
| Currency | `CartCurrency::upgradeQuote($sourceOrder)`: `CurrencyContext::chosen()` if set, different, and the order's rate is trusted (or it is a base order); else the order's own currency |
| Order with unknown rate | stays in its own currency (its credit cannot be converted) |
| No usable quote | `upgradeQuote()` is `null` when the order's currency has no rate today and no trusted snapshot. The portal lists each path as unavailable — `is_available: false`, `unavailable_reason` (message), amounts `null`, no `upgrade_url`; priced paths carry `is_available: true`, `unavailable_reason: ''`. Pro's `UpgradeHandler` refuses a hand-built upgrade link with an HTTP 409 page |
| Plan price, signup fee | `toPrice()` at the upgrade quote |
| Path discount (base amount) | `toQuote()` at the upgrade quote |
| Prorate credit | what was paid, converted with `PriceConverter::between($credit, $paidSnapshot, $upgradeQuote)` in whole units; a `null` result (untrusted rate) makes the path unavailable / the upgrade refused — never 1:1 |
| Cart | Pro calls `CartCurrency::force()` to the upgrade's currency: its credits are amounts in it, so a mid-checkout currency switch cannot apply |
| Portal display | `PlanUpgradeService::getUpgardePathsFromVariation()` uses the same quote and shows its currency |

Pro calls `upgradeSourceOrder()`, `orderCurrencyQuote()`, `upgradeQuote()` and `between()` behind `method_exists`, so it still works with an older core.

Stripe bills subscriptions in one currency per Stripe customer. `StripeHelper::createOrGetStripeCustomer($customer, $currency)` gives a subscription in another currency its own Stripe customer, stored in `stripe_customer_id_{currency}` customer meta (lowercase, e.g. `stripe_customer_id_eur`). The `stripe_customer_id` customer is kept while its Stripe `currency` is empty or matches. One-time payments and saved cards always use `stripe_customer_id`.

Example: £20.00 credit paid at 0.79 → $25.32 of value → €23.29 at 0.92.

## Stripe customer per currency

Stripe bills subscriptions in one currency per Stripe customer. `StripeHelper::createOrGetStripeCustomer($customer, $currency)` uses the `stripe_customer_id_{currency}` customer meta (lowercase, e.g. `stripe_customer_id_eur`) if set, else `stripe_customer_id` while its Stripe `currency` is empty or matches. Otherwise it creates a customer and stores it under `stripe_customer_id_{currency}`. Only the onsite and hosted subscription paths pass a currency; one-time payments, setup intents and saved cards use `stripe_customer_id`.

## Display of existing orders

Emails, smart codes, receipts, PDF invoices and the thank-you page render in the **order's** currency, even from a background job. `ReceiptRenderer::render()` and `ThankYouRender::render()` wrap rendering in `CurrencyContext::withCurrency($order->currency, …)`; `SmartCodeParser::parseTemplate()`, `EmailNotifications::formatNotification()` and `EmailNotificationMailer::parseEmailContent()` use `CurrencyContext::withCurrencyOf($data, …)` (the order's currency, else the subscription's). Tax labels (`Order::getDisplayTaxLines()`) format their base amount in the order's currency.

## Legacy subscriptions

A subscription with no `currency` column or `config.currency` reads its parent order's currency, else `BaseCurrency::get()` (`Subscription::getCurrencyAttribute()`), never the visitor's.

## Refunds

A refund is an `OrderTransaction` (`transaction_type = refund`) in the order's currency; it copies the order's rate. Reports value it at that rate, so a full refund nets the order to exactly zero in base. There is **no** refund-date-rate setting (decided); the accounting export carries the refund-date ECB rate.

## Customer stats

`Customer::recountStat()` groups paid orders by currency:

- `purchase_value` = `{ "USD": 12000, "GBP": 3995 }` — exact net per currency.
- `ltv` = Σ net ÷ order rate, in base (`BaseAmountSql::toBase()`), orders with an untrusted rate left out.
- `aov` = `ltv` ÷ number of orders with a trusted rate.
