# Multi-Currency — Reports

> See [README.md](README.md) for the full file map.

---

## Two modes

| Mode | Picker value | Rule |
|---|---|---|
| One currency (default) | a currency code | `WHERE currency = ?` — exact, no conversion. Old orders appear under their own currency. |
| All currencies (in base) | `__all__` (`ReportCurrency::ALL`) | every amount divided by its own frozen rate: `SUM(ROUND(amount / rate))`. Offered only when 2+ currencies have orders **and** the report supports it (below). Untrusted rates (`unknown`, `legacy_unknown`) are left out and counted. |

The picker lists every currency with orders in the range and defaults to the one with the **most orders** (not blindly the store currency).

## Which reports offer "All currencies"

Opt-in on the server: `ReportHelper::processParams($params, $additional, bool $allowConverted = false)`. Only a caller that passes `true` (and reads `ReportCurrency::ordersTable()` / `subscriptionsTable()`) gets `__all__`; for every other report `ReportCurrency::resolve()` reads `__all__` as the base currency.

| Opted in | Endpoints |
|---|---|
| Yes | `OrderReportController`, `RevenueReportController`, `RefundReportController`, `ProductReportController`, `SourceReportController`, `DefaultReportController` (sales report, top products / variants), `ReportingController::getSalesGrowthChart()`; subscriptions: `getRetentionChart()`, `getDailySignups()`, `getFutureRenewals()`, `getRetentionData()` |
| No (one currency) | `SubscriptionReportController::getSubscriptionChart()` and `getCohortData()` (they read plain `fct_orders` and future installments), `CustomerReportController` |

The client mirrors the list: `CONVERTED_CURRENCY_ROUTES` in `resources/admin/Models/Reports/ReportFilterModel.js` (`reports_sales`, `reports_orders`, `reports_revenue`, `reports_refunds`, `reports_products`, `reports_sources`, `subscriptions-retention`, `future_renewals`). On any other route the picker hides "All currencies" and a stored `__all__` becomes the base currency (or, without base orders in range, the currency with the most orders).

## Building blocks

| Method | Role |
|---|---|
| `ReportCurrency::resolve($requested, $allowConverted)` | validated currency for a report request (`__all__` only where converted totals are supported) |
| `ReportCurrency::orderCurrencies($start, $end)` | currencies with orders in range + counts |
| `ReportCurrency::isConverted($filters)` | is this an "All currencies" request |
| `ReportCurrency::ordersTable` / `fromOrders` / `joinOrderItems` / `joinTransactions` | scope a query to one currency, or swap money columns for their base equivalents through a derived table |
| `ReportCurrency::subscriptionsTable` / `fromSubscriptions` | same for subscriptions (MRR, churn, signups, future renewals) |
| `ReportCurrency::excludedOrderCount($start, $end)` | orders left out of converted totals |
| `ReportCurrency::whereCurrencyColumn($query, $column, $currency)` | case-insensitive currency match (transactions can store `usd`) |
| `BaseAmountSql::trustedRate($alias)` / `toBase($amountSql, $alias)` | SQL fragments: 1/0 trusted flag, and `ROUND(amount / rate)` that is 0 for untrusted rows |

Money columns converted in "All currencies": orders `ReportCurrency::ORDER_MONEY_COLUMNS`, items `ITEM_MONEY_COLUMNS`, transactions `total`, subscriptions `SUBSCRIPTION_MONEY_COLUMNS`.

## Report meta

`GET reports/fetch-report-meta` (`ReportingController::getReportMeta()`) adds:

| Key | Meaning |
|---|---|
| `currencies` | currencies with orders (with sign), plus `__all__` when 2+ |
| `currency_order_counts` | `{code: count}` |
| `default_currency` | the currency with the most orders |
| `base_currency` | the store base |
| `converted_excluded_orders` | count for the "N orders excluded — no exchange rate" note |

## Other surfaces

- Retention snapshots are per currency (`fct_retention_snapshots.currency`).
- MRR / churn / signups group by `fct_subscriptions.currency`; the subscription overview chart and cohorts stay per currency.
- Refunds are booked in the period they happen, at the original order's rate.
- Customer LTV is in base (see [06-orders-subscriptions.md](06-orders-subscriptions.md)).
- The accounting export (Pro) is separate from reports: [11-accounting-export.md](11-accounting-export.md).
