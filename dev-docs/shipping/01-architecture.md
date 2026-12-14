# Architecture

## Two subsystems, one path

1. **Zone shipping** — `fct_shipping_zones` / `fct_shipping_methods` / shipping
   classes, managed under Settings → Shipping. Priced by
   `CartHelper::calculateShippingMethodCharge()`.
2. **The carrier framework** — carrier classes that provide settings, rates,
   tracking URLs, quotes, label purchase and void, tracking sync and webhooks.
   Modeled on `AbstractPaymentGateway` / `GatewayManager`.

Zone methods reach checkout **through** the framework: `ManualCarrier::getRates()`
reads the zone tables and returns rate arrays in the same shape a live carrier
returns. Core asks every enabled carrier and merges.

## Files

```
app/Modules/Shipping/
├── ShippingModule.php                  # init on fluentcart_loaded; registers carriers; cart re-pricing; webhook listener
├── Http/shipping-api.php               # /shipping/* routes (zones, methods, classes, packages, carriers, carrier-options)
├── Http/Controllers/                   # ShippingZone / ShippingMethod / ShippingClass (packages) / Frontend
├── Carriers/Contracts/CarrierContract.php
├── Carriers/Core/{AbstractShippingCarrier, BaseCarrierSettings, CarrierManager}.php
├── Carriers/Manual/{ManualCarrier, ManualCarrierSettings}.php
├── Carriers/Http/Controllers/CarrierController.php
└── Services/CarrierSettingsService.php  # settings save pipeline

app/Services/ShipmentService.php            # every shipment write
app/Services/Shipments/ShipmentInstance.php # the unit of work handed to a carrier
app/Services/Shipments/BoxPacker.php        # weight-based packing for carriers
app/Http/Controllers/ShipmentController.php # /orders/{order_id}/shipments/*
app/Models/Shipment.php                     # fct_shipments + status map
app/Helpers/AddressHelper.php               # collectCarrierRates / convertRateToQuote / getShippingMethods / resolveSelectedRate
app/Helpers/CartHelper.php                  # calculateShippingMethodCharge / itemizeSelectedRate
app/Services/ShortCodeParser/Parsers/ShipmentParser.php
database/Migrations/ShipmentsMigrator.php
```

Admin Vue: `resources/admin/Modules/Shipping/` (`Carriers.vue`, `SingleCarrier.vue`,
`CarrierZonesPanel.vue`, `useCarriers.js`, `AllShippingPackages.vue`,
`Components/PackageDialog.vue`) and `resources/admin/Modules/Orders/Components/`
(`Shipments.vue`, `ShipmentForm.vue`, `ShipmentRecord.vue`, `shipmentCost.js`).

## Boot

1. A carrier plugin adds its `fluent_cart/shipping/carrier_providers` listener at
   plugin load. The filter is applied inside `ShippingModule::init()`, which runs
   on `fluentcart_loaded`, so registering from a `fluentcart_loaded` callback is
   too late.
2. `ShippingModule::init()` registers `ManualCarrier`, then the filtered
   carriers, skipping anything that is not a `CarrierContract`.
3. `CarrierManager::register()` calls `$carrier->boot()` exactly once.

## Checkout (rates)

1. `AddressHelper::getShippingMethods($country, $state, null, $items, $destination)`
   → `collectCarrierRates()`: every enabled carrier's `getRates()`, each rate
   converted into the checkout currency (see [05-live-rates.md](05-live-rates.md)),
   then the shared state filter.
2. The charge: `CheckoutApi` resolves `fc_selected_shipping_method` with
   `AddressHelper::resolveSelectedRate()` against the same address-scoped list
   and charges that rate's own `cost`.
3. The order stores `config.shipping_method_id` (numeric zone id or carrier
   token), `shipping_method_title`, `shipping_carrier`, and for a non-Manual rate
   `shipping_quote` (`CheckoutApi::shippingQuoteSnapshot()`: carrier, the
   carrier's rate id, `source_cost`, `source_currency`).

## Admin quote and dispatch

1. `ShipmentForm.vue` reads `GET /shipping/carrier-options`
   (`CarrierManager::getDispatchOptions()`, `orders/manage_statuses`).
2. `supports_rates` shows the rate picker: `POST /orders/{order_id}/shipments/quote`
   → `ShipmentService::quoteShipment()` → `$carrier->getShipmentQuote()`. Writes
   nothing.
3. `POST /orders/{order_id}/shipments` → `ShipmentService::createShipment()`.
   The carrier buys the label **before** the transaction; a failure after that
   voids it. See [04-shipments.md](04-shipments.md).

## Tracking

- **Webhook.** `?fluent-cart=fct_shipping_listener_webhook&carrier={slug}` —
  `WebRoutes` fires `fluent_cart_action_fct_shipping_listener_webhook`,
  `ShippingModule::handleCarrierWebhook()` routes to the carrier's
  `handleWebhook()`, which authenticates the request itself and writes through
  `ShipmentService::applyTrackingUpdate()`. Unknown carrier → bare 404 (the
  endpoint never confirms which slugs exist); a throw → 500 so the carrier
  retries. Every delivery to a known carrier is logged; see
  [Webhook delivery log](#webhook-delivery-log).
- **Refresh.** `POST /orders/{order_id}/shipments/{shipment_id}/refresh-tracking`
  calls `syncTrackingFromShipmentInstance()` on carriers whose
  `supportsTrackingSync()` is true, with a 15 second per-shipment cooldown.
  Same writer.

### Webhook delivery log

`ShippingModule::routeCarrierWebhook()` buffers the carrier's response and reads
it back once the carrier is done: after `handleWebhook()` returns, or on
`shutdown` priority 0 when the carrier exits through `wp_send_json()` (before
WordPress flushes the buffers at priority 1). It writes to the activity table,
so rows show on **Logs**, and on the order when one is linked.

Logged: carrier name and slug, HTTP status, outcome, the event type, and the
shipment and order when the delivery changed or matched one. Never logged: the token or
query string, the request body, headers, the response text, API keys. The
event type is the only value read from the body (top-level `event`,
`resource_type`, `event_type` or `type`, through `sanitize_key()`), and only
when the carrier accepted the request.

| Outcome | From | Row |
|---|---|---|
| `applied` | a `fluent_cart/shipment_tracking_updated` during the request, or `{"applied": true}` | One order activity per changed shipment: "Tracking updated via {Carrier} webhook: {old} → {new}", status `success` |
| `error` | HTTP 5xx, or the carrier threw | Every delivery, status `error` |
| `rejected:invalid_token` / `rejected:http_{code}` | HTTP 401 / other 4xx | Throttled, status `warning` |
| `unknown_shipment`, `mode_mismatch`, `ignored:{reason}` | `{"ignored": "..."}` | Throttled, status `info` |
| `ignored:no_change` | `{"applied": false}` | Throttled |
| `received` | 2xx with no recognised body | Throttled |

**Order link.** When the carrier's response names a `shipment_id` (the
`WebhookOutcomes` trait adds it to `unchanged`, `ignored` and `error` bodies for a
matched shipment) and that shipment still exists, the row is written with
`module_name` `order` and the shipment's `order_id`, plus a `Shipment #{id}`
line, so it shows in that order's activity. Otherwise it is a `shipping` row with
`module_id` 0. A 4xx (rejected) delivery never links: it is unauthenticated.

Example row (Logs page):

```
Title:   Shippo webhook: unknown_shipment
Content: Carrier: Shippo (shippo) | HTTP 200 | Outcome: unknown_shipment | Event: track_updated
         | Tracking number: 9400111899223 | Tracking carrier: usps | Mode: Live
         | Repeats of this outcome are logged at most once an hour.
```

**Details.** A carrier may add `details` (`tracking_number`, `carrier`, `mode`
test|live) to an accepted response; each is logged as its own line, sanitized
and capped at 64 characters. Never read from a 4xx response. Throttling stays
per outcome, not per tracking number, so the row shows the first delivery of
the window.

**Throttling.** Applied and error rows always log. Every other outcome logs at
most once an hour per carrier and outcome; all rejections share one bucket per
carrier, so spam at the public URL adds at most one row an hour. An
order-linked row is throttled per shipment instead
(`..._{bucket}_s{shipment_id}`): a shipment's repeated `no_change` deliveries
add at most one row an hour to its order, and never suppress another
shipment's row or the carrier-wide one. Per shipment rather than per order, so
two shipments on one order each keep their own row. State lives in the
transient `fct_carrier_webhook_log_{carrier}_{bucket}` (`until`, `suppressed`,
kept a day), and the next row in that bucket says how many deliveries were not
logged. Unknown carrier slugs (404) are not logged at all.

`fluent_cart/shipping/log_carrier_webhooks` (default `true`) switches delivery
rows off, order-linked ones included. The applied order activity is order
history and is still written.

## Delete

`DELETE /orders/{order_id}/shipments/{shipment_id}` → `ShipmentService::deleteShipment()`
reverses `fulfilled_quantity`, re-derives the order status, commits, then voids
the label with the carrier. The delete stands if the void fails; the controller
returns `void_warning`.
