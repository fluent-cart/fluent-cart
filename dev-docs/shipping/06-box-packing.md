# Box Packing

`app/Services/Shipments/BoxPacker.php` turns cart or shipment lines into
parcels for a live-rate carrier. Weight-based: the product carries a weight,
the box (package preset) carries the dimensions. No volume packing — products
have no dimensions of their own.

Core does not call it. Carriers do (Shippo, in the Shipping For FluentCart
add-on), at checkout and at dispatch.

## Box capacity

Package presets have `max_weight`: the most **contents** the box holds, in the
preset's `weight_unit`; `0` = unlimited. `weight` stays the empty box (tare).

- Saved by `ShippingClassController::savePackages()` (`max(0, floatval(...))`).
- Edited in `PackageDialog.vue` (the "Max weight (contents)" field under the
  box weight); `AllShippingPackages.vue` shows "Holds up to N unit".
- Snapshotted at checkout by `CheckoutProcessor` as the order item's
  `other_info.package_max_weight`, and returned by
  `ShipmentInstance::getPackages()` as `max_weight`, so dispatch never reads
  the live preset. Items ordered before this field existed read `0`.

## `BoxPacker::pack(array $lines, int $maxParcels = 0): array`

Each line: `content_weight` (per unit, without tare), `qty`, and `box`
(`key`, `length`, `width`, `height`, `dimension_unit`, `tare`, `max_weight`).
Convert every weight to one unit first; parcels come back in that unit.

1. Group lines by `box.key`; sum contents.
2. Per group: `ceil(total / max_weight)` boxes when over capacity, else one.
   Contents are split evenly; each parcel weighs `tare + share`.
3. `$maxParcels > 0` is a hard ceiling (checkout passes one, because cart
   quantity is customer-controlled):
   - fewer groups than the cap: one box per group, the remaining budget shared
     by each group's excess, floored, so the total never exceeds the cap;
   - more groups than the cap: everything merges into one parcel, weight kept
     (tare per original box included), dimensions of the largest box.
4. Returns `[{length, width, height, dimension_unit, weight}]`. Missing or
   non-positive dimensions become 10. Empty when nothing has weight — send one
   nominal parcel then, carriers reject an empty list.

Capping keeps total weight but can put more than `max_weight` in a box.

## Limits

- No dimensional packing.
- A cart split into several parcels only gets a rate from carriers that accept
  multi-piece shipments.
