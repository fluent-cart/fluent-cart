# Live Rates & Currency

Core asks every enabled carrier for its rates and merges them, the way
`GatewayManager` orchestrates payments. There is no filter that injects
virtual shipping methods.

## How rates reach checkout

`AddressHelper::getShippingMethods($country, $state, $timezone, $items, $destination)`
calls `collectCarrierRates()`, then applies the state rule across the merged
list (a rate with `states` serves only those states). It returns `WP_Error`
for `no_country`, `require_state` or `no_shipping_methods`.

`collectCarrierRates($country, $state, $items, $destination)` (protected):

1. `$items === null` → the current cart's lines. Live carriers always price the
   real parcel, on every path.
2. `$destination` empty → the cart's shipping address when its country matches.
   Args passed to every carrier: `country`, `state`, `postcode`, `city`, `items`,
   `currency` (the currency to quote in, see the currency policy below) and
   `base_currency` (the store's).
3. Carriers: `CarrierManager::enabled()`, with a bare `ManualCarrier` prepended
   when the framework has not booted, so zone methods keep working.
4. Per carrier, `getRates()` in a `try/catch` — a failing live carrier yields
   `[]`; a Manual failure rethrows.
5. Each rate: drop non-arrays, drop a non-Manual rate whose id is numeric, set
   `carrier`, drop a rate in a currency the carrier's currency plan does not
   accept, then `convertRateToQuote()`; a `null` drops it.
6. Live carriers' converted rates are memoized for the request, keyed by
   carrier, args and the quote revision, so the rate validated is the rate
   charged even if the carrier would answer differently a second time. Manual
   is read fresh. `AddressHelper::resetRateCache()` clears it.

At checkout, `ShippingModule::maybeRecalculateShippingCharges()` re-quotes on
each `save_checkout_data` patch that changes the destination's country, state,
postcode or city, the chosen method, or the ship-to-different toggle. Billing
fields reach `shipping_*` through `mergeBillingWithShipping()` unless the
shopper ships elsewhere. The chosen method is kept while still offered,
otherwise the first rate is used.

Every save posts the whole form, so any save can re-quote, whatever field
triggered it (autofill can carry a new postcode in a name save). The storefront
holds the place-order button while a save is in flight whenever the posted
destination (country, state, postcode, city, saved address of billing or
shipping per ship-to-different, plus the toggle) differs from the last one the
server confirmed, or the saved key is itself a destination field. It drops
fragments from a response older than ones already rendered
(`resources/public/checkout/shippingDestination.js`).

A country or state pick in the nice select saves once, from its `onChange`;
the native change events it fires are skipped by `savedByPick()`
(`selectPickSave.js`). Each save can spend a live-rate call.

`AddressHelper::resolveSelectedRate($country, $state, $items, $selectedId, $destination)`
finds the chosen id in that same list by exact string compare; anything else
is `null`. `CheckoutApi` charges the resolved rate's own `cost`, and
`CartHelper::itemizeSelectedRate()` itemizes a Manual rate with a numeric id
through the zone calculator and anything else as flat shipping.

## Multi-currency: `convertRateToQuote(array $rate, array $quote)`

`$quote` is `CartCurrency::currentQuote()` — the checkout currency and its rate.
Each rate is converted **once**, here:

| Rate currency | Conversion |
|---|---|
| missing, negative/non-numeric `cost`, or empty `id` | dropped |
| same as the checkout currency | `PriceConverter::toQuoteUnit()` (rounding only) |
| the store base currency | `PriceConverter::toQuote()` |
| any other | `CartCurrency::freshQuote($currency)` then `PriceConverter::between()`; no rate → dropped |

The returned rate carries `cost`/`currency` in the checkout currency and the
carrier's own amount as `source_cost` (`Helper::roundCent()`) and
`source_currency`. Rendering, validation, the charge and the tax/shipping
modules all read the converted `cost`; never convert it again. A non-Manual
order keeps the source amount in `config.shipping_quote`.

"No rate" beats a wrong amount: a currency without an exchange rate is dropped,
never relabeled.

## Carrier currency policy

A carrier opts in by declaring `AbstractShippingCarrier::canQuoteInCurrency(string $currency): ?bool`
(default `null` = undeclared; not on `CarrierContract`). Before calling a
declared carrier, `carrierCurrencyPlan()` decides which currency to ask it in
(`$args['currency']`) and which rate currencies may show:

| Quotes the checkout currency? | Quotes the base currency? | Result |
|---|---|---|
| yes | — | asked in the checkout currency; its rates show unconverted |
| no | yes | **hidden**, and the carrier is not called. With the filter below returning `true`, it is asked in the base currency and its rates convert at the store's rate (`PriceConverter::toQuote()`) |
| no | no | never shown, whatever the filter says; not called |

Only rates whose `currency` is an accepted one show: a declared carrier that
was asked for pounds and answered in dollars is treated as a base-currency
rate (hidden unless the filter allows it), and a third currency is dropped.
With a single currency (checkout = base) a carrier that cannot quote the base
currency shows nothing.

`fluent_cart/shipping/carrier_rates_allow_conversion` — `bool`, default `false`;
context `['carrier' => slug, 'checkout_currency' => ISO, 'base_currency' => ISO]`.
Applied once per carrier per rate lookup, only when checkout ≠ base and the
carrier quotes the base currency.

An undeclared carrier (third-party carriers written before the policy, the
Manual carrier) keeps the conversion table above: any currency core has a
rate for converts. Manual zone rates are already in the checkout currency.

The policy is checkout-only. Admin quotes call `getShipmentQuote()`, never
`collectCarrierRates()`, so they keep the carrier's own currency.

## Admin quotes

`ShipmentService::quoteShipment()` returns each rate in the currency its
carrier priced it in, untouched:

- **Manual** prices customer-facing zone methods, so `ManualCarrier::getShipmentQuote()`
  runs inside `CartCurrency::withQuote(CouponCurrency::orderQuote($order), ...)`:
  the **order's** currency at the order's frozen rate, never today's.
- **A label carrier** quotes what the store will pay. That is merchant cost, in
  the carrier's own currency. It is stored on the shipment as
  `meta.cost` + `meta.cost_currency` and displayed with that currency — never
  formatted with the order's sign and never written into `shipping_total`.
  On an order in another currency each quoted rate carries
  `order_currency_estimate`, and the shipment freezes the same figure in its
  meta when it is created (`ShipmentService::orderCurrencyRate()`).

## Rules for a live-rate carrier

- The rate endpoint is public. Validate the country and normalize the state
  before any outbound call, or varied states mint unbounded cache entries and
  API calls against the store's account.
- Cache per destination, cart and `$args['currency']`. Ask the provider for
  `$args['currency']` and return rates in the currency it actually priced
  them in; declare `canQuoteInCurrency()` so core applies the currency policy.
- Keep a full answer for `getRateCacheMinutes()` minutes (default 10, filter
  `fluent_cart/shipping/carrier_rate_cache_minutes`, keyed by carrier slug).
- Place Order sends `$args['reuse_quote'] = true` (set by
  `AddressHelper::reuseCarrierQuotes()`). Answer from the last rates quoted for
  the same args while they are within the cache time, and quote live only when
  none are left, so the customer does not wait on the carrier. The price still
  comes from your own server-side cache, never from the request.
- Return `[]` on any error. Never throw from `getRates()`.
- Non-numeric, stable ids. Put the provider's own id in `provider_rate_id`.

The core `Carriers/Concerns/ProvidesLiveRates` trait implements these. Shippo
(the Shipping For FluentCart add-on) and ShipStation (pro) use it; see
[03-carrier-framework.md](03-carrier-framework.md#shared-helpers-carriersconcerns).
