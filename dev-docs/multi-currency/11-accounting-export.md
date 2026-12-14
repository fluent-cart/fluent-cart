# Multi-Currency — Accounting Export (page in core, data in Pro)

> See [README.md](README.md) for the full file map.

---

## What it is

OSS / accounting-ready rows for **one store**, as CSV or JSON, for an accounting or tax system to import. It is never presented as a complete OSS return: one business can run several stores but files one OSS return (the tax expert's advice). The page and the schema say so.

## Where

| Piece | Location |
|---|---|
| Page (core) | Reports → **Export** (route `reports_export`, permission `reports/export`) — `resources/admin/Modules/Reports/AccountingExport.vue`; controls are disabled while an export runs |
| Vite entry (core) | `resources/accounting-export/accounting-export.js` (adds the route through `fluent_cart_routes`); needs a production build to ship |
| Pro module | `fluent-cart-pro/app/Modules/AccountingExport/AccountingExport.php` — routes, enqueue on `fluent_cart/loading_app`, sidebar item via `fluent_cart/admin_app_data` |
| Service | `…/AccountingExport/Services/AccountingExportService.php` |
| Controller | `…/AccountingExport/Http/Controllers/AccountingExportController.php` |
| Policy | `fluent-cart-pro/app/Http/Policies/AccountingExportPolicy.php` (`hasRoutePermissions()`) |
| File writer (core) | shared `resources/admin/utils/export/useExport.js` + `BrowserExportWriter.js` (CSV with UTF-8 BOM, CRLF; JSON `{schema_version, entity, modules, records}`). `useExport` deep-copies the filters once when an export starts, so editing a filter mid-export cannot reach later batches (this also fixes the Orders / Customers / Subscriptions / Licenses exports), and it follows the cursor through empty batches until `has_more` is false |

## REST

| Method | Route | Permission | Body | Returns |
|---|---|---|---|---|
| GET | `data-export/accounting/schema` | `reports/export` | — | `export: {entity: 'accounting', schema_version, formats, csv_columns, json_modules: [], schemes, batching, base_currency, notice}` |
| POST | `data-export/accounting/batch` | `reports/export` | `format` (`csv`/`json`), `filters: {date_from, date_to, scheme, include_test}`, `cursor`, `max_records` (1–500, default 100) | `export: {records, total: 0, has_more, cursor, batch: {next_max}}`; 422 for an unknown format or a `scheme` that is neither `all` nor a listed scheme |

The cursor walks three phases by id: `sales:<id>` (paid charge transactions), `records:<id>` (paid orders with no paid charge), `refunds:<id>` (refund transactions); an empty cursor starts. At most `max_records` source rows are read per call; a finished sales walk runs on into the records phase in the same call. `total` is 0 because rows per transaction vary — the client finishes on `has_more`. The scheme filter is applied to the rows after they are built.

## Rows

Sales are dated by **payment**, not by order date.

| Rows from | Included | Date |
|---|---|---|
| Sales | `fct_order_transactions` charges with status `succeeded`, `completed`, `refunded` or `partially_refunded`, paid in the period | `meta.settled_at`, else the transaction's `created_at` |
| Inferred payments | orders with payment status paid, partially paid, partially refunded or refunded and **no** paid charge (imported or recorded by hand): one payment from the order record — `total_paid + total_refund`, capped at the order total (a paid / refunded order with neither set counts as paid in full) | `completed_at`, else `created_at` |
| Refunds | refund transactions with `status = refunded`, `created_at` in the period | `created_at` |

Live mode only unless `include_test = yes`. All dates UTC. One row per order tax line for each payment or refund; refund rows are negative.

## Columns

| Key | Meaning |
|---|---|
| `row_type` | `sale` / `refund` |
| `order_id`, `invoice_no`, `transaction_id` | identity; `transaction_id` is the charge or refund transaction (uuid, else id), empty for an inferred payment |
| `date_utc`, `period` | the payment / refund date (see above), e.g. `2026-02-10 10:00:00`, `2026-Q1` |
| `tax_country`, `tax_scheme`, `reverse_charge` | see schemes below |
| `customer_vat_number`, `store_vat_number` | from the tax line's meta |
| `tax_label`, `tax_rate_percent` | `Not taxed` / `0` for the untaxed remainder row |
| `currency` | the order's currency |
| `taxable_amount`, `tax` | this line's base and tax |
| `order_net`, `order_tax`, `order_gross` | the totals of this payment (or refund), repeated on each of its rows — the order's totals when it was paid at once |
| `tax_estimated` | `yes` on refund rows and inferred payments |
| `base_currency`, `sales_rate` | the base the order was sold against (from its snapshot — not today's base after a base-currency change) and its frozen rate; `sales_rate` empty when the rate was never known |
| `taxable_amount_base`, `tax_base`, `order_gross_base` | ÷ sales rate, converted cumulatively (everything up to this transaction, less everything before it, each rounded to the base currency's unit first, so whole yen for a JPY base) so the parts add up to the whole in base and a full refund nets to zero. When the tax lines' bases add up to the order net, each transaction's gross is converted once, each line's tax on its own, and the net (gross less tax) is spread over the lines closest to their own conversion, so the lines' base net + base tax is the base gross exactly; stacked bases are converted line by line. Empty when the rate is unknown |
| `ecb_eur_rate_on_date`, `ecb_eur_rate_period_end`, `ecb_period_end_date` | units of the order currency per 1 EUR from `fluent_cart/currency/historical_rate` (only an answer with source `ecb`); `1` for EUR; period-end columns empty until the quarter ends; empty when the ECB does not publish the currency. If the provider returns a `WP_Error`, the export stops asking for the rest of that request and leaves the cells empty |

## How rows are made

Each order has a **basis**: its tax lines, each with a base and a tax, plus a 0% line for any untaxed part. Every payment and refund row is a share of that basis.

| Case | Rule |
|---|---|
| Line base | recorded `taxable_amount` (net of inclusive tax, plus shipping implied by shipping tax) when it reproduces the line's tax within a cent; else tax ÷ rate; never above the order net |
| Stacked taxes (10% + 5% on the same $120) | each line shows the same base; bases are not scaled |
| Untaxed part (shipping, fees, exempt items) | a 0% `Not taxed` row (or added to an existing 0% line). How much is taxed comes from the per-item tax attribution core records at checkout (`line_meta.tax_config.rates[]`, older signup-fee items `line_meta.rates`): the net of every item at least one rate taxed, once however many rates are stacked, plus taxed shipping once — so stacked taxes cannot hide an exempt item. Orders without that attribution fall back to: disjoint bases that fit inside the order are summed, else the widest base counts |
| No tax data | one 0% row for the whole order |
| Placeholder `tax_rate_id = 0` row core writes for every order | skipped when real lines exist |
| Part payments | payments in id order (all of the order's, whatever period is exported). After each payment the cumulative share is *paid so far ÷ order total* of every line, rounded once; the payment takes that minus what earlier payments took. Tax never goes negative, net never goes negative, and the payment that completes the order lands exactly on the order's lines. A share depends only on the payments before it, so it is the same in any exported period |
| Refund | the same cumulative rule against what was **paid** (not the order total), so a refund of a part-paid order is not prorated twice; capped at what was paid; the refund that returns everything paid takes what is left. Negative, `tax_estimated = yes` — FluentCart stores a refund's total only. An order with no payment at all (older data) is taken as paid in full |
| Zero-decimal currency | every share in whole units, whether the order currency or the base currency is zero-decimal |
| Text cells starting with `= + - @`, tab or CR | prefixed with `'` by the service (CSV and JSON alike); amounts are numbers and are left alone. The CSV writer guards every cell the same way but keeps a plain number such as `-10.00` numeric |

For one order, the line taxes add up to `order_tax`, and `order_net + order_tax = order_gross`; the payments of a fully paid order add up to the order total (checked on 168 dev-store orders).

## Tax scheme (derived)

| Scheme | When |
|---|---|
| `reverse_charge` | `reverse_charge_applied` on the line |
| `no_tax` | no tax country |
| `domestic` | tax country = store country |
| `non_eu` | tax country outside the EU (`LocalizationManager::isEuTaxCountry()`) |
| `oss` | EU, cross-border, line's store VAT number = the OSS VAT number (or none and the current method is OSS) |
| `eu_other` | EU, cross-border, another registration |

## Known approximations

- Refund tax is estimated (see above); so are payments inferred from an order record.
- Orders mixing VAT-inclusive and exclusive items can record more tax than the rate allows on the net; their base is capped at the order net, so tax ≠ base × rate by a few cents.
- Orders without per-item tax attribution (older or imported) use the fallback rule for the untaxed part.
- The scheme uses the **current** EU VAT setting, not the setting at the time of the sale.
- ECB history is a multi-MB file, downloaded at most once per request; each pair's series is then cached for 12 h.
