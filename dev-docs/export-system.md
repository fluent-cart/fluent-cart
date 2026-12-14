# FluentCart Data Export

## Scope

The browser-based export workflow supports Orders, Customers, Subscriptions, and
Licenses. Product export is not part of this system.

FluentCart Free owns the admin experience and file writing. FluentCart Pro owns
the PHP routes, authorization, schema definitions, filtering, database reads, and
record shaping.

## Architecture

```text
Orders / Customers / Subscriptions / Licenses page
        |
        v
ExportDialog.vue
  - range: page / selected / matching view / all
  - format: CSV / JSON
  - CSV column selection
  - JSON module selection
        |
        v
useExport.js
  GET  data-export/{entity}/schema
  POST data-export/{entity}/batch
        |
        +--> BrowserExportWriter.js
               - direct-to-disk stream when supported
               - 64 MiB-capped Blob fallback
               - streamed valid CSV or JSON document

FluentCart Pro
  app/Modules/DataExport
        |
        +--> ExportSchema: allow-listed columns/modules
        +--> DataExportController: request sanitization
        +--> ExportService: filters, cursor, bounded batches, shaping
```

## Free files

| File | Responsibility |
|---|---|
| `resources/admin/Bits/Components/ExportDialog.vue` | Export configuration, Pro upgrade state, progress, cancellation |
| `resources/admin/utils/export/useExport.js` | Schema loading, cursor loop, adaptive request target, state |
| `resources/admin/utils/export/BrowserExportWriter.js` | Incremental CSV/JSON encoding and file output |
| `resources/admin/Modules/Orders/AllOrders.vue` | Orders scope/filter/selection integration |
| `resources/admin/Modules/Customers/AllCustomers.vue` | Customers scope/filter/selection integration |
| `resources/admin/Modules/Subscriptions/AllSubscriptions.vue` | Subscriptions scope/filter integration |
| `resources/licensing/components/Licenses.vue` | Licenses scope/filter integration |
| `resources/styles/tailwind/export.scss` | Export dialog styling |

The Free plugin deliberately has no REST export controller or query implementation.
The four entity-specific export permission keys remain in Free so roles and Pro
route policies share the same permission contract.

## Pro files

| File | Responsibility |
|---|---|
| `app/Modules/DataExport/DataExport.php` | Registers module routes |
| `app/Modules/DataExport/Http/routes.php` | Entity schema and batch routes |
| `app/Modules/DataExport/Http/Controllers/DataExportController.php` | Validates and allow-lists the request |
| `app/Modules/DataExport/Services/ExportSchema.php` | CSV columns, JSON modules, batching capabilities |
| `app/Modules/DataExport/Services/ExportService.php` | Filtered cursor queries and response shaping |
| `app/Modules/DataExport/Exceptions/ExportRecordTooLargeException.php` | Non-truncating oversized-record/module response |

## REST contract

### Schema

```http
GET /wp-json/fluent-cart/v2/data-export/orders/schema
GET /wp-json/fluent-cart/v2/data-export/customers/schema
GET /wp-json/fluent-cart/v2/data-export/subscriptions/schema
GET /wp-json/fluent-cart/v2/data-export/licenses/schema
```

The response describes:

- supported formats;
- CSV columns and defaults;
- JSON modules, defaults, and required root module;
- browser batching bounds.

### Batch

```http
POST /wp-json/fluent-cart/v2/data-export/{entity}/batch
```

Example request:

```json
{
  "format": "json",
  "scope": "search_results",
  "ids": [],
  "columns": [],
  "modules": ["orders", "order_items", "order_addresses"],
  "filters": {
    "filter_type": "simple",
    "search": "example@example.com"
  },
  "cursor": 0,
  "max_records": 500
}
```

Example response shape:

```json
{
  "export": {
    "entity": "orders",
    "schema_version": 1,
    "records": [],
    "total": 5140,
    "cursor": 500,
    "has_more": true,
    "batch": {
      "records": 500,
      "elapsed_ms": 620,
      "estimated_bytes": 950000,
      "requested_max": 500,
      "next_max": 855
    }
  }
}
```

`total` is returned on the first cursor request. Subsequent batches return `null`
for it, avoiding repeated count work and relying on `cursor` plus `has_more`.

## CSV behavior

- One row per root Order, Customer, Subscription, or License.
- The server returns only selected, allow-listed fields.
- The browser writes the selected headers in schema order.
- Amounts are exported as decimal currency values.
- UTF-8 BOM is written for spreadsheet compatibility.
- Commas, quotes, and line breaks are escaped.
- Formula-like values beginning with `=`, `+`, `-`, or `@` are prefixed before
  spreadsheet software can interpret them as formulas, including when control
  whitespace precedes the marker.

## JSON behavior

JSON preserves direct database-model rows. Each exported record has a stable
`record_id`, its required root module, and only the selected related modules.
Every module has an explicit output-field allow-list. Authentication hashes are
excluded, and nested credential keys such as payment tokens and secrets are
replaced with `[REDACTED]`.

Order modules:

- `orders` (required)
- `customers`
- `order_items`
- `order_addresses`
- `order_transactions`
- `order_tax_rates`
- `order_meta`

Customer modules:

- `customers` (required)
- `customer_addresses`
- `customer_meta`

Subscription modules:

- `subscriptions` (required)
- `customers`
- `parent_orders`
- `subscription_transactions`
- `subscription_meta`
- `licenses`

License modules:

- `licenses` (required)
- `customers`
- `orders`
- `subscriptions`
- `license_activations`
- `license_sites`
- `license_meta`

The browser writes one valid JSON envelope with an incrementally emitted `records`
array. It never builds a full JavaScript array of the store's records.

## Batching and memory

- Root queries use stable ascending IDs; offset pagination is not used.
- A Pro request performs root queries in internal chunks of at most 100 for CSV.
  JSON chunks are adaptive: they start at 10 roots, grow toward 50 while budget
  allows, and shrink to what the remaining payload budget can still return, so
  related modules are not loaded for roots the response cannot emit.
- The browser starts by asking for up to 500 root records.
- The adaptive request range is 100–1,000 records.
- Pro stops a response when it reaches the requested maximum, approximately
  1.25 seconds of export work (charged after the one-off count), or
  approximately 2 MiB of estimated JSON. The runtime budget is checked between
  related-module queries and between shaped records, not only after a whole
  chunk has been built.
- The next browser request begins after the last written root ID.
- Chromium-family browsers with the File System Access API write each batch
  directly to disk.
- Other browsers retain encoded parts until creating the final Blob, with a hard
  64 MiB cap. This compatibility fallback is disclosed in the dialog.
- Related JSON queries are capped at 2,000 rows per module/internal chunk and
  5,000 related rows per response, and each one selects only the fields its
  module emits. When either budget is spent mid-chunk the working root set is
  halved — never below one root, so the cursor always advances — and the
  remaining modules load only for the roots this response will emit. An
  oversized single record/module returns HTTP 413 rather than truncating data.
- The next request target uses actual record count, response size, and elapsed time.

## Permissions

- Order routes require `orders/export` through `OrderPolicy`.
- Customer routes require `customers/export` through `CustomerPolicy`.
- Subscription routes require `subscriptions/export` through `OrderPolicy`.
- License routes require `licenses/export` through the Pro `LicensePolicy`.
- License routes and subscription license modules are available only while the
  existing licensing module activation helper reports active.
- Anonymous REST requests are rejected.
- Entity, format, scope, IDs, filters, columns, modules, cursor, and requested
  batch size are sanitized or allow-listed in Pro.

## Extending the system

Add a new entity only in Pro first:

1. Add its schema, CSV mapping, module allow-list, and root query service.
2. Add routes with an explicit policy and permission.
3. Add the Free listing-page integration using `useExport`.
4. Verify the direct writer and Blob fallback.
