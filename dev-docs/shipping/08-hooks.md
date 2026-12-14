# Shipping Hooks

Actions take one array payload. Filters take the value plus an optional
read-only context array (listen with `10, 2`).

## Actions

| Hook | Payload | Fired |
|---|---|---|
| `fluent_cart/order_shipment_created` | `shipment`, `order` | `createShipment()`, after commit. `EmailNotificationMailer` sends the shipment email |
| `fluent_cart/order_shipment_deleted` | `shipment` (the in-memory model; the row is gone), `order` | `deleteShipment()`, after commit and the label void |
| `fluent_cart/order_shipment_status_changed_to_{status}` | `shipment`, `order`, `old_status`, `new_status` | Real status change, by an admin (`updateShipmentStatus()`) **or** by tracking (`applyTrackingUpdate()`) |
| `fluent_cart/order_shipment_status_changed` | same | Right after the per-status hook, same two sources |
| `fluent_cart/shipment_tracking_updated` | same | Tracking only (webhook or refresh), real status change only, fired before the pair above |
| `fluent_cart/order_shipping_status_updated` | `order`, `old_status`, `new_status` | `dispatchFulfillmentTransition()`, when the order's derived status moves |
| `fluent_cart_action_fct_shipping_listener_webhook` | — | `WebRoutes`, from `?fluent-cart=fct_shipping_listener_webhook`. `ShippingModule::handleCarrierWebhook()` routes to the `carrier` query var's carrier |
| `fluent_cart/views/checkout_page_shipping_method_list` | `shipping_methods` (rate arrays) | Checkout method list; output-buffered |

To react to every status change, listen to `order_shipment_status_changed`. To
tell a carrier update from an admin one, listen to `shipment_tracking_updated`.
Payload `order` is the locked, refreshed order.

## Filters

| Hook | Value | Context | Purpose |
|---|---|---|---|
| `fluent_cart/shipping/carrier_providers` | `array` slug ⇒ `CarrierContract` | — | Register carriers. Add at plugin load, before `fluentcart_loaded` |
| `fluent_cart/shipment_statuses` | `array` slug ⇒ label | `[]` | The shipment lifecycle; read by validation, tracking and the admin |
| `fluent_cart/before_carrier_dispatch` | `ShipmentInstance` | `['carrier_slug']` | Adjust the instance before a label is bought; return anything else to skip carrier dispatch and record by hand |
| `fluent_cart/shipping/auto_select_single_method` | `bool` | `['cart', 'method', 'rate']` | Auto-select the only method. `method` is the `ShippingMethod` model for a zone rate, else the rate cast to an object; `rate` is the rate array |
| `fluent_cart/shipping/carrier_rates_allow_conversion` | `bool`, default `false` | `['carrier', 'checkout_currency', 'base_currency']` | Show a declared carrier's base-currency rates, converted at the store's rate, at a checkout in a currency it cannot quote. See [05-live-rates.md](05-live-rates.md#carrier-currency-policy) |
| `fluent_cart/shipping/carrier_rate_cache_minutes` | `int` minutes, default `10` (or the carrier's `defaultRateCacheMinutes()`) | `['carrier', 'carrier_instance']` | How long a carrier's quoted rates may be reused, at checkout and at Place Order. Read through `AbstractShippingCarrier::getRateCacheMinutes()`; clamped to 1–1440. See [05-live-rates.md](05-live-rates.md#rules-for-a-live-rate-carrier) |
| `fluent_cart/cart/shipping_total` | `int` cents | `['cart']` | The cart's shipping total |
| `fluent_cart/shipping/log_carrier_webhooks` | `bool`, default `true` | `['carrier', 'outcome', 'status']` | Return `false` to stop logging carrier webhook deliveries. Applied tracking changes still reach the order activity. See [01-architecture.md](01-architecture.md#webhook-delivery-log) |
| `fluent_cart/should_send_email_notification` | `bool` | `['event', 'mail_name', 'order']` | Temporarily used by `dispatchFulfillmentTransition()` to skip the generic shipped email; removed in `finally` |

## Order-level shipping status (different family)

| Hook | Notes |
|---|---|
| `fluent_cart/shipping_statuses` (filter) | Order-level statuses; applied in `Status.php` and `Helper.php` |
| `fluent_cart/shipping_status_changed_to_{status}` | Order-level transition (`OrderStatusUpdated`). Mailer listens for `shipped` and `delivered` |
| `fluent_cart/shipping_status_changed` | `StockManagement::manageStockOnShippingStatusChanged()` moves stock across `delivered` — reachable from shipments, since `delivered` is derived from them |

## Not hooks

Rates, quotes, dispatch, void, tracking sync and webhooks are `CarrierContract`
methods. See [03-carrier-framework.md](03-carrier-framework.md).

## Rules

- Never reorder or remove these hooks; listener arg counts must match.
- Hooks documented as "real change only" must stay that way, or a carrier
  replaying an event re-notifies the customer.
- New hooks: `fluent_cart/` prefix, one array payload, documented here in the
  same commit.
