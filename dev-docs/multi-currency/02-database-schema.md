# Multi-Currency — Database Schema

> See [README.md](README.md) for the full file map.

---

## DB versions and the currency schema

| Version | Branch | Change |
|---|---|---|
| 1.0.55 | mc-03 | `fct_orders.rate` and `fct_order_transactions.rate` widened; order snapshots |
| 1.0.56 | mc-04 | `fct_subscriptions.currency`, retention currency dimension, currency indexes |
| 1.0.57 | mc-05 | `fct_currency_rates` (moved to FluentCart Pro, see below) |

Versions 1.0.53–1.0.54 were skipped (a local install was already at 1.0.54); versions are only compared. `FLUENTCART_DB_VERSION` is `1.0.57`.

The currency DDL does **not** depend on the DB version. `DBMigrator::maybeMigrateDBChanges()` writes the DB version before its steps run, so a widen cut off on a large table would never run again and later rates would be rounded into the narrow column without an error. Instead the currency steps run in `DBMigrator::maybeMigrateCurrencySchema()` and record their own completion:

| Rule | Detail |
|---|---|
| Version | option `_fluent_cart_currency_schema_version`, compared with `DBMigrator::CURRENCY_SCHEMA_VERSION` (`'4'`) — bump it when a step is added |
| When | every admin page load (`manage_options` users) or WP-CLI, until done; never on a storefront request |
| Concurrency | the same MySQL advisory lock as the DB migration; the loser skips, the option is re-read under the lock |
| Steps | `OrdersMigrator::widenRateColumn()`, `OrderTransactionsMigrator::widenRateColumn()`, `SubscriptionsMigrator::addCurrencyColumn()`, `RetentionSnapshotsMigrator::addCurrencyDimension()`, `CartMigrator::addUserCartIndex()` |
| Done | the option is written only when every check passes (`hasWideRateColumn()` ×2, `hasCurrencyColumn()`, `hasCurrencyDimension()`, `hasUserCartIndex()`); a failed ALTER leaves it pending for the next admin load. The rates table is not a step: core neither creates nor checks it |

Fresh installs get the same columns and indexes from each migrator's schema.

## Tables and columns

| Table · column | Before | Now | Migrator |
|---|---|---|---|
| `fct_orders.rate` | `DECIMAL(12,4)`, always 1 | `DECIMAL(24,12) NOT NULL DEFAULT '1.000000000000'` — base → order rate, frozen at creation | `OrdersMigrator::widenRateColumn()` |
| `fct_orders` index | — | `(currency, created_at)` | `OrdersMigrator::addCurrencyCreatedIndex()` |
| `fct_orders.config.fx` | — | currency snapshot (JSON in the existing `config` column) | — |
| `fct_order_transactions.rate` | `BIGINT` default 1 | `DECIMAL(24,12) NOT NULL DEFAULT '1.000000000000'`, copied from the order | `OrderTransactionsMigrator::widenRateColumn()` |
| `fct_order_transactions` index | — | `currency` | `OrderTransactionsMigrator::migrated()` |
| `fct_subscriptions.currency` | only in `config` JSON | `VARCHAR(10) NOT NULL DEFAULT ''` + index | `SubscriptionsMigrator::addCurrencyColumn()` |
| `fct_subscriptions.config.fx` | — | snapshot copied from the parent order | — |
| `fct_retention_snapshots.currency` | — | new column; unique key `(cohort, period, product_id, currency)` — the old `(cohort, period, product_id)` key is dropped only once the new one exists | `RetentionSnapshotsMigrator::addCurrencyDimension()` |
| `fct_currency_rates` | — | new table (below), created by FluentCart Pro | Pro `CurrencyRatesMigrator` |
| `fct_carts` index | — | `fct_carts_user_group_updated_idx` `(user_id, cart_group, updated_at)` — finds a logged-in shopper's cart (`CartCurrency::requestCart()`) | `CartMigrator::addUserCartIndex()` |
| `fct_customers.purchase_value` | JSON, filled by importers only | per-currency net totals, rebuilt by `Customer::recountStat()` | — |
| `fct_customers.ltv` / `aov` | raw sum across currencies | base currency: each order's net ÷ its rate; untrusted rates left out | — |

Nothing is stored for pricing rules, plan upgrades or the accounting export beyond the snapshot keys in [03-data-storage-map.md](03-data-storage-map.md). No table exists for per-product currency prices (built and dropped).

## `fct_currency_rates` (FluentCart Pro)

Append-only history: editing a rate inserts a row. The active rate for a pair is the newest row with `effective_at <= now`.

Owned by FluentCart Pro; core never creates or queries it and reads rates only through the `fluent_cart/currency/exchange_rate` filter ([08-exchange-rates.md](08-exchange-rates.md)). A store that never had Pro has no such table.

| Rule | Detail |
|---|---|
| Created | `fluent-cart-pro/app/Modules/MultiCurrency/Database/CurrencyRatesMigrator.php`, from `ProDBMigrator::migrate()` (Pro activation, core's `fluent_cart/after_migrate`) and `ProDBMigrator::maybeMigrateDBChanges()` (admin load by a `manage_options` user, WP-CLI) |
| Done | option `_fluentcart_pro_currency_rates_version` = `'1'` (autoloaded), written only after `isInstalled()` passes, outside the Pro DB version gate; until then each admin load retries |
| Before it is done | `RateStore` reads no rows (no rates, so only the base currency is offered) and `record()` returns `rates_unavailable`; no request queries a missing table |
| Existing tables | a table created by a pre-release core build is kept as it is (create-if-not-exists); nothing drops it, and core's `migrateDown()` no longer does |

| Column | Type | Notes |
|---|---|---|
| `id` | BIGINT UNSIGNED PK | |
| `base` | VARCHAR(10) | base currency at the time |
| `quote` | VARCHAR(10) | presentment currency |
| `rate` | DECIMAL(24,12) | units of `quote` per 1 `base`; positive, at most 12 integer digits (`CurrencySnapshot::storableRate()`) |
| `source` | VARCHAR(50) | `manual`, `ecb`, … |
| `effective_at` | DATETIME | UTC |
| `created_by` | BIGINT UNSIGNED NULL | user id for manual rates, null for providers |
| `created_at`, `updated_at` | DATETIME | |

Index: `{prefix}fct_cr__pair_effective_idx` `(base, quote, effective_at, id)`. Model: Pro `FluentCartPro\App\Modules\MultiCurrency\Models\CurrencyRate`.

## Data backfills

Registered in `database/DataBackfills.php`, run in keyset chunks from the admin (`data-backfills/run`). No amount is rewritten.

| Slug | Title | What it does |
|---|---|---|
| `order_currency_snapshot` | Order Currency Snapshot | Adds `config.fx` to old orders: `legacy_base` when the currency is the base, else `legacy_unknown` (rate unknown, left out of converted reports and never filled in later) |
| `subscription_currency` | Subscription Currency | Fills `fct_subscriptions.currency` from the parent order (fallback `config.currency`) and copies the snapshot |
| `customer_currency_stats` | Customer Currency Stats | Rebuilds `purchase_value` per currency and `ltv` in base |
