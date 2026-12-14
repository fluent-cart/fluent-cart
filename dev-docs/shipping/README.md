# Shipping — Developer Reference (free)

The shipping stack in the free plugin: zone methods, the carrier framework, live
rates and their multi-currency conversion, split shipments, label dispatch and
void, tracking webhooks and refresh, box packing, and the shipment smartcodes.

> **Shippo ships as the free Shipping For FluentCart add-on
> (`shipping-for-fluent-cart`, documented in its own `dev-docs/shippo.md`);
> ShipStation lives in the pro plugin.** This set documents the framework a
> carrier plugs into, including the shared helpers in `Carriers/Concerns/`
> ([03-carrier-framework.md](03-carrier-framework.md#shared-helpers-carriersconcerns)).

## File map

| File | What it covers |
|---|---|
| [01-architecture.md](01-architecture.md) | Layers, file map, boot order, and the flows: checkout rates, quote, dispatch, delete, tracking |
| [02-database-schema.md](02-database-schema.md) | `fct_shipments`, statuses, `meta` keys, order-item package data, order `config`, carrier settings |
| [03-carrier-framework.md](03-carrier-framework.md) | `CarrierContract`, `AbstractShippingCarrier`, `CarrierManager`, settings pipeline, `ManualCarrier`, **writing a carrier** |
| [04-shipments.md](04-shipments.md) | `ShipmentService`: create / quote / status / delete / tracking, locking, REST endpoints, the label download, admin Vue |
| [05-live-rates.md](05-live-rates.md) | How rates reach checkout, `collectCarrierRates()` + `convertRateToQuote()` currency conversion, the admin quote currency |
| [06-box-packing.md](06-box-packing.md) | `BoxPacker` and the package preset `max_weight` |
| [07-emails-and-smartcodes.md](07-emails-and-smartcodes.md) | The shipment email, `{{shipment.*}}`, `{{order.shipments}}` |
| [08-hooks.md](08-hooks.md) | Every shipping hook and its payload |

## Five things that will bite you

1. **Rate ids are not all numeric.** A zone method's id is numeric; a carrier
   rate's is a token. `collectCarrierRates()` drops a non-Manual rate with a
   numeric id, and nothing may `(int)`-cast `config.shipping_method_id`.
2. **`null` from a carrier is not an error.** `makeShipmentFromShipmentInstance()`
   returning `null` means "I don't dispatch". A `WP_Error` aborts the create and,
   because dispatch runs **before** the transaction, leaves nothing behind.
3. **Every shipment write takes the order row lock first.**
   `ShipmentService::lockOrderForShipping()` inside the transaction, then the
   shipment row with `lockForUpdate()`. Hooks and emails fire after commit.
4. **A bought label is an external charge.** Every path that fails after a
   label was bought calls `voidCarrierDispatch()`; deleting a shipment calls
   `voidCarrierLabel()` after commit. Neither blocks the outcome.
5. **Rates are converted once.** `collectCarrierRates()` converts each carrier
   rate into the checkout currency and drops a rate it cannot convert. Never
   convert again downstream, and never format a label cost (merchant cost, the
   carrier's currency) with the order's currency.

## Tests

| Area | Tests |
|---|---|
| Dispatch, rollback, void | `tests/codeception/Integration/Services/ShipmentServiceTest.php`, `ShipmentDispatchRollbackTest.php` |
| Packages | `Integration/Services/ShipmentInstanceTest.php`, `Unit/Services/Shipments/BoxPackerTest.php`, `Functional/Rest/Shipping/PackagePresetsCest.php` |
| REST | `Functional/Rest/Shipping/ShipmentQuoteCest.php`, `DeleteShipmentCest.php`, `RefreshTrackingCest.php`, `LabelDownloadCest.php`, `Functional/Permissions/ShipmentsPermissionsCest.php` |
| Carriers, webhook listener | `Integration/Modules/Shipping/CarrierManagerTest.php`, `CarrierWebhookListenerTest.php`, `CarrierWebhookLogTest.php`, `ManualCarrierTest.php`, `ManualCarrierQuoteTest.php` |
| Smartcodes | `Integration/Services/ShipmentSmartcodeTest.php` |
| Fake carrier | `tests/codeception/Support/Shipping/StubShippingCarrier.php` |
