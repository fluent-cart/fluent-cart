# Shipment Email & Smartcodes

## The shipment email

Notification `order_shipment_created_customer` (event `order_shipment_created`,
template `emails/order/shipment/customer.php`). `EmailNotificationMailer`
listens on `fluent_cart/order_shipment_created` and sends only when the
shipment's `notify_customer` is true, with `['order' => Order, 'shipment' => Shipment]`.

The generic "order shipped" email is suppressed while a shipment's status
transition dispatches (`dispatchFulfillmentTransition()`), so the customer gets
one mail per shipment, not two.

The template renders the tracking block, then the shared
`emails/parts/shipment_items.php` table, notes, addresses and a View Order
button. Without a shipment in the payload (preview, test send) every shipment
block is skipped. Shipment parts use logical padding (`padding-inline-*`,
`text-align: start|end`) so they mirror in RTL.

## `{{shipment.*}}`

`ShortCodeParser/Parsers/ShipmentParser.php`, registered as `shipment` in
`config/shortcode.php` and listed in the editor by
`EditorShortCodeHelper::getShipmentShortCodes()`. Reads `shipment` from the
payload (the model, or its array form); every code is `''` without one.

| Code | Output |
|---|---|
| `{{shipment.id}}` | id |
| `{{shipment.carrier_name}}` | escaped |
| `{{shipment.service_name}}` | `meta.service_name`, escaped |
| `{{shipment.tracking_number}}` | escaped |
| `{{shipment.tracking_url}}` | `esc_url()`; a non-http(s) URL becomes `''` |
| `{{shipment.tracking_link}}` | `<a>` with the number as text; the bare number when there is no safe URL |
| `{{shipment.status}}` | label from `Shipment::getStatuses()` |
| `{{shipment.shipped_at}}` | `DateFormatter::format($shippedAt, false, $order)` — store date format, order timezone |
| `{{shipment.notes}}` | escaped, `nl2br` |
| `{{shipment.item_count}}` | number of shipment lines |
| `{{shipment.items}}` | the `emails.parts.shipment_items` table |

Any other accessor returns `''`; the parser never reads arbitrary attributes.

## `{{order.shipments}}`

`OrderParser` HTML code (listed under Order in the editor). Renders
`emails/parts/shipments.php` for every shipment of the order, oldest first:
carrier, service, status, tracking (linked when there is a URL), shipped date
(DateFormatter), then each shipment's items. Empty when the order has none.
