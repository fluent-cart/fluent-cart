# Carrier Framework

A carrier is one carrier class plus one settings class, registered under a
slug. Every carrier, Manual or live, answers the same questions in the same
shapes.

## Write a carrier: extend `AbstractShippingCarrier`

`CarrierContract` keeps growing (this stack added `supportsTrackingSync()`,
`syncTrackingFromShipmentInstance()`, and the dispatch / void / quote trio).
**A class that implements the interface directly breaks every time a method is
added.** Extend `AbstractShippingCarrier`, which gives every method a safe
default, and override what you support.

| Method | Abstract default | Contract |
|---|---|---|
| `meta(): array` | — (required) | `slug`, `name`, `description`, `supports` (`rates`, `labels`, `tracking`), optional `webhook_hint` (where the merchant pastes the webhook URL) |
| `fields(): array` | — (required) | Settings form: `key`, `type` (`toggle`/`password`/`select`/`text`/`mode`), `label`, `hint`, `options`; `is_secret => true` masks a non-password field. See [Mode field](#mode-field-fields) |
| `isEnabled(): bool` | `is_active === 'yes'` | What checkout may offer |
| `getSettings(): BaseCarrierSettings` | the injected settings | |
| `validateSettings(array)` | returns input | `array` (normalized) or `WP_Error` → 422 |
| `boot(): void` | no-op | Called once by `CarrierManager::register()` |
| `getRates(array $args): array` | `[]` | Rate arrays for `{country, state, postcode, city, items}`; `[]` on any error, never throw |
| `getTrackingUrl(string): string` | `''` | |
| `getTrackingInfo(string): array` | `[]` | |
| `createLabel(array)` | `WP_Error` | Legacy; dispatch uses `makeShipmentFromShipmentInstance()` |
| `getShipmentQuote(ShipmentInstance)` | `null` | Admin quote; `null` = does not quote |
| `makeShipmentFromShipmentInstance(ShipmentInstance)` | `null` | Buy the label: array, `WP_Error` (abort), `null` (does not dispatch) |
| `cancelShipmentFromShipmentInstance(ShipmentInstance)` | `null` | Void: `true`, `WP_Error` (refused), `null` (nothing to void) |
| `supportsTrackingSync(): bool` | `false` | Enables the admin Refresh tracking button, for shipments with a `meta.transaction_id` |
| `syncTrackingFromShipmentInstance(ShipmentInstance)` | `null` | Pull status and apply via `applyTrackingUpdate()`: `true` applied, `false` nothing new, `WP_Error`, `null` cannot sync |
| `getWebhookUrl(): string` | `''` | URL to register with the carrier, secret included |
| `handleWebhook(): void` | no-op | Authenticate, parse, write via `applyTrackingUpdate()`, respond |
| `getSetupNotices(): array` | `[]` | What the merchant must fix before the carrier works. See [Setup notices](#setup-notices-getsetupnotices). Not on `CarrierContract` |

### Mode field (`fields`)

A `mode` field renders its options as radio cards. Each option carries its own
fields, shown only while that option is selected (test vs live credentials).
The stored value under `key` is the chosen option's `value`.

```php
[
  'key'     => 'sandbox_mode',
  'type'    => 'mode',
  'label'   => __('Connection Mode', 'my-carrier'),
  'hint'    => '',                 // optional
  'options' => [
    ['value' => 'no',  'label' => __('Live', 'my-carrier'), 'hint' => '', 'fields' => [
      ['key' => 'live_token', 'type' => 'password', 'label' => __('Live token', 'my-carrier')],
    ]],
    ['value' => 'yes', 'label' => __('Test', 'my-carrier'), 'hint' => '', 'fields' => [
      ['key' => 'test_token', 'type' => 'password', 'label' => __('Test token', 'my-carrier')],
    ]],
  ],
]
```

- One level only: an option's fields are ordinary fields, never `mode`.
- Nested keys share the settings namespace with top-level keys, so keep them unique.
- Nested fields get every top-level guarantee (`CarrierManager::flattenFields()`):
  declared-only save, secrets masked as `''` and empty = unchanged, toggles as `yes`/`no`.
- A value that is not one of the options' `value`s is dropped on save; the stored mode is kept.
- All options' fields are saved together, so switching mode never loses the other mode's credentials.

### Rate array (`getRates`)

```php
[
  'id'               => 'acme:express',  // non-numeric for any carrier but Manual
  'title'            => 'Acme Express',
  'cost'             => 1299,            // cents, in 'currency'
  'currency'         => 'EUR',           // any ISO code; see canQuoteInCurrency()
  'states'           => [],              // [] = whole country
  'description'      => '',
  'estimated_days'   => 2,
  'provider_rate_id' => 'rate_abc',      // optional, kept on the order's shipping_quote
]
```

Core sets `carrier`. `collectCarrierRates()` drops a non-Manual rate with a
numeric id (it would collide with a zone method id) and a rate with no
currency or no exchange rate. Override `canQuoteInCurrency(string $currency): ?bool`
to say which currencies you can quote; core then asks in `$args['currency']`
and shows only rates in a currency it accepts — see
[05-live-rates.md](05-live-rates.md#carrier-currency-policy). Cache your own API responses: checkout resolves
rates several times per order (core memoizes per request only).

### Quote (`getShipmentQuote`)

```php
['rate_object_id' => 'preselected id', 'rates' => [[
    'rate_object_id' => string, 'service_name' => string,
    'cost_cents' => int, 'currency' => 'ISO', 'estimated_days' => int,
]]]
```

`quoteShipment()` passes only these keys to the browser. Quote in your own
currency for a label (it is the merchant's cost). Preselect the service the
customer paid for at checkout (`$instance->order->config`), not the cheapest.

### Dispatch result (`makeShipmentFromShipmentInstance`)

Called before the shipment row exists and outside any transaction. Keys core
keeps (`carrierResultMeta()`): `tracking_number`, `tracking_url`,
`service_name`, `label_url`, `transaction_id`, `cost` (int cents) and
`currency` (the label cost's own code). Your tracking overrides the admin's.
Anything else is discarded. Never re-buy after a timeout or 5xx: you cannot know
whether the first purchase succeeded.

### Labels (`hasLabel`, `getLabelDownloadUrl`)

Core stores no label PDF. When the admin prints a label, the label route asks
the carrier for a current link and streams the PDF. Override both methods on
`AbstractShippingCarrier` (they are not on `CarrierContract`):

- `hasLabel(Shipment $shipment): bool`: whether you bought a label for the
  shipment, usually a `transaction_id` in its meta. It feeds `has_label` on every
  shipment list, so it must not call your API.
- `getLabelDownloadUrl(Shipment $shipment)`: an `https` link to the label PDF,
  fetched now (carrier links expire), `''` when there is no label, or a
  `WP_Error` when your API fails. Use the credentials of the mode the label was
  bought in.

### Void (`cancelShipmentFromShipmentInstance`)

The label handle is always `$instance->data['transaction_id']`. On delete,
`$instance->shipment` is the deleted row as last stored; on a failed create
there is no row. Never throw — core catches it, but the result is a warning.

### Setup notices (`getSetupNotices`)

Tell the merchant what stops the carrier from working, such as a missing
store address that leaves checkout without live rates. The carrier settings
page shows each notice at the top of the card; the Carriers list flags a
carrier that has a `warning` or `error` notice.

```php
public function getSetupNotices(): array
{
    return [
        [
            'type'    => 'warning', // 'warning' | 'error' | 'info'
            'message' => __('Add your store address to get live rates.', 'acme'),
            'action'  => [
                'label' => __('Store settings', 'acme'),
                'route' => 'settings/store-settings', // admin SPA hash route
            ],
        ],
    ];
}
```

- `message` and `label` are plain translated text. Vue renders them as text, so
  do not escape them and do not put HTML in them.
- `action` is optional (`null` or omitted). A `route` the admin router cannot
  resolve renders the notice without a link.
- `describeCarrier()` drops a notice with an unknown `type` or an empty
  `message`, turns a malformed `action` into `null`, and returns `[]` if the
  method throws.
- It runs on every carrier settings load: read stored settings only, never call
  the carrier's API.
- The method is not on `CarrierContract`, so a class that implements the
  interface directly keeps working; core calls it only when it exists.

### Tracking writes

Both `handleWebhook()` and `syncTrackingFromShipmentInstance()` write through
`ShipmentService::applyTrackingUpdate($shipment, $status, $meta)` with a status
from `Shipment::getStatuses()` and `tracking_status`, `tracking_status_date`,
`tracking_status_details`. Also send `tracking_eta` (the expected delivery
time, `''` when the carrier gives none) and `tracking_substatus` (a lowercase
code such as `out_for_delivery`, `''` when none) on every update, so a value the
carrier drops is cleared. Report its return value to the sender: `false`
means an out-of-order, duplicate or terminal-locked event was ignored.

The webhook delivery log reads the response: answer with a real HTTP status
and `{"applied": bool}` or `{"ignored": "<reason>"}`, and 401 for a bad token.
Never echo the token or the payload back. See
[01-architecture.md](01-architecture.md#webhook-delivery-log).

## Registration

```php
// At plugin load, not inside a fluentcart_loaded callback.
add_filter('fluent_cart/shipping/carrier_providers', function (array $carriers) {
    $carriers['acme'] = new AcmeCarrier(new AcmeCarrierSettings());
    return $carriers;
});
```

Settings class: extend `BaseCarrierSettings`, set `protected string $metaKey`,
implement `getDefaults()`.

Carriers ship as their own plugins. Shippo is the free Shipping For FluentCart
add-on (`shipping-for-fluent-cart`): it adds this filter on `plugins_loaded`
priority 9, after checking that FluentCart and the `Concerns` traits below exist.

## Shared helpers (`Carriers/Concerns`)

Traits in `app/Modules/Shipping/Carriers/Concerns/` that a live-rate carrier can use:

| Trait | Role |
|---|---|
| `ProvidesLiveRates` | Shared `getRates()` for live carriers: gating, input guards, cache, backoff, per-visitor budget ([05-live-rates.md](05-live-rates.md)) |
| `ProvidesSetupNotices` | Shared `getSetupNotices()` building blocks: incomplete store address, plain notice |
| `WebhookOutcomes` | One webhook response shape for every carrier (below) |

### Webhook outcomes

`processWebhook()` returns `[int $httpStatus, array $body]`. With `WebhookOutcomes`,
`outcome` and `reason` are always present. `applied`/`unchanged` use the reasons
`status_updated`/`no_change`; the others take the carrier's own reason (Shippo's are
listed in the add-on's `dev-docs/shippo.md`).

| outcome | Helper | HTTP | extra keys |
|---|---|---|---|
| `applied` / `unchanged` | `webhookApplied()` | 200 | `applied`, `shipment_id`, `status` |
| `ignored` | `webhookIgnored()` | 200 | `ignored` (= reason), `shipment_id` when known, `details` when given |
| `rejected` | `webhookRejected()` | the 4xx you pass | `message` |
| `error` | `webhookFailed()` | the 5xx you pass | `message`, `shipment_id` when known |

## `CarrierManager`

- `register()` sanitizes the slug, refuses empty or duplicate slugs, calls `boot()`.
- `carrier($slug)` (static) / `get()` / `all()` / `enabled()`.
- `getAllMeta()` / `describeCarrier($slug)` — `GET /shipping/carriers`
  (`StoreSensitivePolicy`): meta, fields, `is_enabled`, masked settings,
  `webhook_url`, `notices`. `PUT /shipping/carriers/{slug}/settings` returns the rebuilt
  `carrier` so select options built from stored data refresh without a reload.
- `getDispatchOptions()` — `GET /shipping/carrier-options`
  (`orders/manage_statuses`, same gate as creating a shipment): `slug`, `name`,
  `is_enabled`, `supports_labels`, `supports_rates`. Includes disabled carriers
  so a shipment can still be recorded against one.

| Flag | True when | Form effect |
|---|---|---|
| `supports_rates` | enabled, declares `rates`; a label carrier also needs `enable_labels === 'yes'` | Rate picker |
| `supports_labels` | enabled, declares `labels`, `enable_labels === 'yes'` | Locks tracking and cost, "Buy label" behind a confirm |

## Settings save (`CarrierSettingsService::save()`)

1. Keep only declared `fields()` keys.
2. Drop empty secrets ("unchanged" — GET masks them as `''`).
3. Sanitize, holding secrets out so `sanitize_text_field()` cannot corrupt them.
4. `CarrierManager::normalizeToggles()` to `'yes'`/`'no'`.
5. `validateSettings()` — `WP_Error` → 422.
6. `BaseCarrierSettings::save()` merges into current settings.

`validateSettings()` sees only submitted keys: validate what is present and
read the rest from `$this->settings`. Never treat an absent token as missing.

## `ManualCarrier`

Slug `manual`, `supports: ['rates']`.

- Settings: `is_active`. The tracking URL pattern lives on each zone method
  (`meta.tracking_url_pattern`, http(s) with a `{tracking_number}` placeholder;
  the number is `rawurlencode`d into it). `getTrackingUrl()` uses the picked
  method's pattern; with none there is no URL.
- `getRates()` — the zone methods for the destination, priced for the cart.
- `getShipmentQuote()` — the same methods priced for the items being dispatched
  (money fields pro-rated), in the **order's** currency at the order's frozen
  rate: `CartCurrency::withQuote(CouponCurrency::orderQuote($order), ...)`.
  Preselects the order's own `shipping_method_id`. It does not pass postcode or
  city.
- Records only: no label, no void, no tracking sync. The admin's free-text
  carrier name is kept.
