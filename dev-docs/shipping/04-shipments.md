# Shipments

An admin records one or more shipments per physical order. The order's
`shipping_status` is derived from them, never set by hand on this path.

## REST (`app/Http/Routes/api.php`, `orders` group, `OrderPolicy`)

| Route | Handler | Permission |
|---|---|---|
| `GET /orders/{order_id}/shipments` | `ShipmentController::index` | `orders/view` |
| `POST /orders/{order_id}/shipments/quote` | `quote` | `orders/manage_statuses` |
| `POST /orders/{order_id}/shipments` | `store` | `orders/manage_statuses` |
| `PUT /orders/{order_id}/shipments/{shipment_id}` | `update` | `orders/manage_statuses` |
| `DELETE /orders/{order_id}/shipments/{shipment_id}` | `destroy` | `orders/manage_statuses` |
| `POST /orders/{order_id}/shipments/{shipment_id}/refresh-tracking` | `refreshTracking` | `orders/manage_statuses` |
| `GET /orders/{order_id}/shipments/{shipment_id}/label` | `label` | `orders/view` |
| `GET /shipping/carrier-options` | `CarrierController::dispatchOptions` | `orders/manage_statuses` |

Writes move `shipping_status`, which `PUT /orders/{order}/statuses` reserves for
`orders/manage_statuses`, so they share that gate. Quote and refresh write
nothing to the order but spend the store's carrier quota, so they share it too.
Every `{shipment_id}` route scopes the shipment to the order in the query; a
shipment of another order is a 404.

## Locking

Every write follows the same order:

1. `beginTransaction()`
2. `ShipmentService::lockOrderForShipping($orderId)` — `SELECT ... FOR UPDATE`
   on the order row. The manual shipping-status change and order item edits in
   `OrderResource` take the same lock.
3. Re-read the shipment with `lockForUpdate()` and run the guards on that row.
4. Write, then `deriveFulfillmentStatus($lockedOrder, $override)` (private),
   which returns `['old', 'new']` or `null`.
5. `commit()`, copy the locked row back onto the caller's model
   (`setRawAttributes`).
6. `dispatchFulfillmentTransition($order, $transition)` — `OrderStatusUpdated`,
   activity, emails, `fluent_cart/order_shipping_status_updated` — then the
   shipment hooks. Listeners never run under the lock.

## `createShipment(Order $order, array $data)`

1. Refuse a terminal order (`delivered`, `unshippable`).
2. `validateItems()` — the order's physical items, qty within what is unfulfilled.
3. Resolve the carrier: any **registered** carrier, enabled or not.
4. Carrier name: Manual keeps the admin's text; others use `meta()['name']`.
   `validateFieldLengths()` on the admin's values — before anything is bought.
5. `dispatchThroughCarrier()` **before the transaction**: applies
   `fluent_cart/before_carrier_dispatch`, calls
   `makeShipmentFromShipmentInstance()` in a `try/catch`.
   - `WP_Error` → returned; nothing written.
   - array → the carrier's tracking wins; `carrierResultMeta()` keeps the
     whitelisted keys.
   - `null` → the admin's tracking number is required;
     `resolveSelectedServiceName()` stores the picked rate's title.
6. Derive `tracking_url` from `getTrackingUrl()` when none was given;
   `validateFieldLengths()` on the carrier's values — too long voids the label.
7. Transaction: lock, re-check terminal under the lock, insert, guarded bump
   per item:
   ```sql
   UPDATE fct_order_items SET fulfilled_quantity = fulfilled_quantity + {qty}
   WHERE id = ? AND order_id = ? AND fulfillment_type = 'physical'
     AND (quantity - fulfilled_quantity) >= ?
   ```
   No row → `qty_exceeded`.
8. After commit: transition, then `fluent_cart/order_shipment_created`.

**Every rollback voids the label.** `order_not_found`, the terminal re-check,
`qty_exceeded` (also the losing side of a double submit) and the `catch` all
call `voidCarrierDispatch()` after `rollBack()`. It logs to the order activity
whether or not the carrier voided, so an unvoided label can be reconciled.

## `quoteShipment(Order $order, array $data)`

Keeps only the order's physical lines, once each, qty ≥ 1, wraps
`getShipmentQuote()` in `try/catch`, and returns
`['rate_object_id', 'rates' => [...]]` with only the documented keys
(`cost_cents` through `Helper::roundCent()`). Manual / Other rates also carry
`tracking_url_pattern` (`''` when the method has none) so the drawer can prefill
the tracking URL. Each rate is in the currency its
carrier priced it in — see [05-live-rates.md](05-live-rates.md#admin-quotes).

## `updateShipmentStatus(Shipment $shipment, $status)`

Admin status change, any direction. Validates against `Shipment::getStatuses()`,
writes only on a real change, derives with the terminal override (so the last
delivered shipment moves the order into `delivered`, and moving one back moves
it out). Quantities are untouched. Fires
`fluent_cart/order_shipment_status_changed_to_{status}` and
`fluent_cart/order_shipment_status_changed` on a real change. Returns the `Order`.

## `applyTrackingUpdate(Shipment $shipment, $newStatus, array $meta)`

The only writer for carrier tracking (webhook and refresh). Inside the lock:

- unknown status → `false`
- `isTrackingEventNewer()`: with dates on both sides, `strtotime()` must be
  strictly newer; without, `statusOrdinal()` rejects only a move to an earlier
  stage (`dispatched` 1, `in_transit` 2, `failed` 3, `delivered`/`returned` 4;
  a filter-registered status skips the check)
- terminal shipment: status kept, newer detail still stored
- nothing changed → `false`, no hooks

On a status change it derives with the override, commits, and fires
`fluent_cart/shipment_tracking_updated` **and** the same
`order_shipment_status_changed[_to_{status}]` pair as an admin change. Returns
`true`, `false`, or `WP_Error` on a DB failure.

## `deleteShipment(Shipment $shipment, &$voidWarning = null)`

Returns the `Order` (or `WP_Error`). Under the lock it re-reads the shipment
(a concurrent delete finds it gone and reverses nothing), reverses each item
with `GREATEST(fulfilled_quantity - qty, 0)`, deletes, derives with the
override. After commit: transition, then `voidCarrierLabel()` with the locked
row's carrier slug and `meta.transaction_id`. A refused void sets
`$voidWarning` (the controller returns `void_warning: true` and uses it as the
message) and logs to the order activity; the delete stands. Then
`fluent_cart/order_shipment_deleted`.

## Refresh tracking

`ShipmentController::refreshTracking()` — 422 unless the carrier
`supportsTrackingSync()`; 429 within 15 seconds of the last refresh of that
shipment (transient, not atomic); calls `syncTrackingFromShipmentInstance()`
in a `try/catch`. `ShipmentService::canRefreshTracking()` (carrier syncs,
`meta.transaction_id` present, tracking number present, status not terminal)
feeds `can_refresh_tracking`. A carrier shipment recorded by hand has no
`transaction_id`, so the button is hidden: carriers pull tracking by the label
they bought, the same handle the delete-time void uses.

## Label download

`GET /orders/{order_id}/shipments/{shipment_id}/label` (`orders/view`).
`ShipmentService::getLabelPdf()` asks the shipment's carrier for a current link
(`getLabelDownloadUrl()`) and downloads the PDF with `wp_safe_remote_get()`:
`https` only, at most 5 MB, and the body must start with `%PDF`. Nothing is
stored. No label → 404; a carrier error or a failed download → 502 with the
message. The controller returns a `WP_REST_Response`
with the PDF bytes and `Content-Type: application/pdf`,
`Content-Disposition: attachment; filename="label-{id}.pdf"`,
`X-Content-Type-Options: nosniff`, `Cache-Control: private, no-store`, and adds
a one-shot `rest_pre_serve_request` filter that writes the bytes instead of
JSON. A carrier-hosted `meta.label_url` is linked directly instead.

`ShipmentRecord.vue` shows **Download label** when `has_label` (fetches the
route with the `X-WP-Nonce` header and saves the blob) or when `meta.label_url`
is set (plain link).

## `ShipmentInstance`

What a carrier sees: `order`, `items` (`[{order_item_id, qty}]` going out now),
`data` (validated form data: `carrier_slug`, `selected_rate_id`, and
`transaction_id` on a void), `shipment` (`null` until the row exists).
`getCarrierSlug()`; `getPackages()` re-reads the items scoped to the order and
returns one package per line (`weight`, `weight_unit`, `length`, `width`,
`height`, `dimension_unit`, `max_weight`, `qty`), or one nominal 1 kg
10×10×10 cm parcel when nothing resolves.

## Admin Vue (`resources/admin/Modules/Orders/Components/`)

- `Shipments.vue` — the order page card; total cost via `formatShipmentCost()`
  (`shipmentCost.js`), suppressed when currencies differ.
- `ShipmentForm.vue` — inline create form. Carriers from `fetchDispatchCarriers()`
  (`useCarriers.js`). `supports_rates` → rate picker; `supports_labels` → locks
  tracking and cost and puts "Buy label" behind a popconfirm with the formatted
  cost. Any quantity change drops the quote.
- `ShipmentRecord.vue` — one shipment: status `Badge` with a dropdown
  (`orders/manage_statuses`), carrier · service · tracking, items, latest
  tracking detail, cost, notes, Download label, Refresh tracking and Delete
  (`IconButton`s). A delete with `void_warning` keeps the warning on screen.
