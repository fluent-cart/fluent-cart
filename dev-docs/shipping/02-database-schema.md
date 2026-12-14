# Database & Storage

## `fct_shipments`

Created by `database/Migrations/ShipmentsMigrator.php` (also run from the
version-gated path in `DBMigrator`, so in-place updates get the table).

| Column | Type | Notes |
|---|---|---|
| `id` | BIGINT UNSIGNED PK | |
| `order_id` | BIGINT UNSIGNED, indexed | `Shipment::order()` |
| `carrier_slug` | VARCHAR(50), default `manual` | A registered carrier (`CarrierManager::carrier()`) |
| `carrier_name` | VARCHAR(100) | Manual: the admin's free text. Any other carrier: its `meta()['name']`, never the request |
| `tracking_number` | VARCHAR(255) | Carrier-assigned when it bought a label, else admin-entered and required |
| `tracking_url` | VARCHAR(500) | http(s) only. Derived from `getTrackingUrl()` when not supplied |
| `items` | LONGTEXT (array cast) | `[{order_item_id, qty, item_name}]`; `item_name` is a snapshot |
| `status` | VARCHAR(20), default `dispatched` | `Shipment::getStatuses()` |
| `notes` | TEXT NULL | Shown to the customer |
| `notify_customer` | TINYINT(1) (bool cast) | Gates the shipment email |
| `meta` | LONGTEXT NULL (array cast) | See below |
| `shipped_at` | DATETIME NULL | GMT |

`ShipmentService::validateFieldLengths()` rejects values longer than the
`carrier_name` / `tracking_number` / `tracking_url` columns instead of letting
MySQL truncate them. Admin values are checked before dispatch; carrier-returned
tracking after dispatch, voiding the label when it does not fit.

`order_id`, `status` and `meta` are not in `$fillable`; the service sets them.

### Statuses

`Shipment::getStatuses()` (filter `fluent_cart/shipment_statuses`) is the
source of truth: `dispatched`, `in_transit`, `delivered`, `returned`, `failed`.
`Shipment::terminalStatuses()` is `[delivered, returned]` — tracking can never
move a shipment out of them; an admin can. `ShipmentUpdateRequest`,
`applyTrackingUpdate()` and the admin (`appVars.shipment_statuses` from
`MenuHandler`) all read the map. The JS fallback is `SHIPMENT_STATUSES` in
`resources/admin/utils/orderConstants.js`.

### `meta` keys

| Key | Written by | Notes |
|---|---|---|
| `cost`, `cost_currency` | create | No label bought: the admin's cost (`Helper::toCent()`) and a known currency code (the form sends the order's). Label carrier: the label cost in **the carrier's own currency** (`Helper::roundCent()`), merchant cost, never the order's |
| `order_currency`, `order_currency_rate`, `order_currency_rate_source`, `order_currency_estimate` | create | Only when `cost_currency` is not the order's and a rate converts it. The display estimate in the order's currency, frozen at create: the rate as order-currency units per one `cost_currency` unit (12-decimal string), its source (`order_snapshot` = the order's frozen rate, `store_rate` = a store rate current at create) and the estimate in cents. Read paths return it as `order_currency_estimate`; shipments without it are estimated on every read |
| `service_name` | create | Label carrier: from its dispatch result. Otherwise: the picked rate's title, re-resolved from the carrier's own quote (`resolveSelectedServiceName()`) |
| `label_url` | dispatch | Carrier-hosted label, http(s) |
| `transaction_id` | dispatch | The carrier's label handle, used to void it and to fetch the label again |
| `tracking_status`, `tracking_status_date`, `tracking_status_details` | tracking | Raw carrier status, the event time (ordering guard), free-text detail |
| `tracking_eta`, `tracking_substatus` | tracking | The carrier's expected delivery time (ISO string, `''` when it sends none) and its substatus code in lowercase, for example `out_for_delivery`. Each update sets both, so a missing value clears the old one. The customer portal receives the date in GMT and shows "Expected …" and "Out for delivery" |

`Shipment::toArray()` adds `has_label` (the carrier can provide the label, `AbstractShippingCarrier::hasLabel()`; no PDF is stored). `index()` also
appends `can_refresh_tracking`.

## `fct_order_items`

- `fulfilled_quantity` — changed only by `ShipmentService` with guarded atomic
  SQL. Drives `fct_orders.shipping_status`.
- `other_info` package snapshot, written by `CheckoutProcessor` from the
  product's package preset: `package_slug`, `package_name`, `package_type`,
  `package_length` / `_width` / `_height`, `package_dimension_unit`,
  `package_weight` (box tare), `package_weight_unit`, `package_max_weight`
  (contents capacity, `0` = unlimited). Read by `ShipmentInstance::getPackages()`.

## `fct_orders`

- `shipping_status` — `unshipped` / `partially_shipped` / `shipped` /
  `delivered` / `unshippable`. On the shipments path only
  `ShipmentService::deriveFulfillmentStatus()` writes it.
- `config.shipping_method_id` — numeric zone id or carrier token; do not cast.
- `config.shipping_method_title`, `config.shipping_carrier` (slug).
- `config.shipping_quote` — non-Manual rates only:
  `{carrier, rate_id, source_cost, source_currency}`, what the carrier quoted
  before conversion.

## Package presets

`shipping_packages` option (`fct_meta`), saved by
`ShippingClassController::savePackages()`: `slug`, `name`, `type`, `length`,
`width`, `height`, `dimension_unit`, `weight` (empty box), `weight_unit`,
`max_weight` (contents capacity, clamped to ≥ 0, default 0), `is_default`.

## Carrier settings

`BaseCarrierSettings` stores each carrier in `fct_meta`
(`fluent_cart_carrier_settings_{slug}`), bulk-loaded once per request on first
access. `save()` merges into current settings, so masked secrets the UI never
sends back keep their value. Undeclared keys (webhook secrets, tokens) are
never returned or accepted by the settings API.
