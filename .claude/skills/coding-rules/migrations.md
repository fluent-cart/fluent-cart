---
name: coding-rules-migrations
description: Active when editing database/Migrations/**, Migrator classes, getSqlSchema, migrated(), maybeMigrateDBChanges, dbDelta, Schema::hasColumn, addColumn, addIndex, addIndexIfNotExists, renameColumnIfExists, ALTER TABLE, or any DDL/schema change
---

# Migration & Schema Rules

## ALWAYS
Migration must run on BOTH activation AND existing-active boot
Gate behind `get_option` version check, NEVER `SHOW TABLES` per request
After `dbDelta`/`migrate()`, verify table exists BEFORE bumping version flag
Put new ALTER TABLE in `Migrator::migrated()` (runs every activation), NEVER `maybeMigrateDBChanges()`
`addIndexIfNotExists` index name in `migrated()` must match `getSqlSchema()` exactly
Renamed columns: add `renameColumnIfExists()` in `migrated()` so schema-drifted installs self-heal
`Schema::hasColumn($table, $column)` — `$table` first, `$column` second
`addIndexIfNotExists($indexName, $columns, $unique = false)` — explicit index name first; `$columns` is a string or array of column names; helper wraps backticks internally and uses `static::$tableName` for the table
Defaults for NOT NULL columns: use schema default (e.g. `0`), NEVER write `NULL`
New NOT NULL columns must have a `DEFAULT` value, otherwise fails on existing rows
Backfill queries: chunk with `LIMIT` or use `SubscriptionsMigrator::backfillEmptyUuids()` pattern
One-shot data repairs/backfills go in `database/DataBackfills.php`, NEVER in a Migrator (Migrators are schema-only) and NEVER on init/visitor requests. Delivery is admin-triggered: register the slug in `DataBackfills::getRegistry()` (title used for logging) and wire its runner in `runBackfill()`; when pending, `has_data_migrations` app var makes the admin app silently POST `data-backfills/run` (AdminPolicy = manage_options) until the server returns completed. Completion is tracked per slug under the `_db_migrations` option in fct_meta (`fluent_cart_get_option`/`fluent_cart_update_option` — NOT wp_options), marked only after the runner's FINAL chunk. Follow the class-header convention; `repairInstallmentBillTimes()` is the reference implementation: dated registry entry + removal target, BOUNDED chunks per request with a persisted keyset cursor (a timeout must never restart from id 0; the frontend re-calls while status is 'running'), BATCHED per-chunk lookups via `whereIn` matched in PHP (per-row queries only for rows actually being repaired — never N+1 over candidates), idempotent row logic, the class advisory lock, id-keyed report merge for partial runs
A backfill writes each row at most once. The chunk query selects only rows that still need the fix, and a fixed row no longer matches it (`JSON_EXTRACT(config, '$.fx') IS NULL`, `currency = ''`, `status = 'completed' AND next_billing_date IS NOT NULL`). It never walks every row by id. The write re-checks the same condition (`UPDATE ... WHERE <condition>`, `IF(currency = '', %s, currency)`, compare-and-set under the row lock). A failed or waiting chunk keeps its cursor, so its rows are read again, and the guard skips the ones already written. A store with nothing to fix then gets one empty chunk, and the backfill is marked done. Counter-example, do not copy: `customer_currency_stats` recounts every customer (shipped in 2.0.0, left as is)
Base schema includes every newly required meta field
Provide data migration path for existing records when storage format changes

## NEVER
New ALTER in `maybeMigrateDBChanges()` — schema change must use `migrated()`
BIGINT (cents) → DECIMAL conversion on price/total/shipping columns
Drop a column without removing it from `$fillable` and `$casts` in the Model
Add UUID NOT NULL column without `DEFAULT`
Cleanup query without `LIMIT` in SQL (PHP loop cap is not enough)

## PATTERNS

✓ Schema check (correct arg order):
```php
if (!Schema::hasColumn('fct_orders', 'tax_id')) { ... }
```

✓ Index helper (single column):
```php
static::addIndexIfNotExists('idx_customer', 'customer_id');
```

✓ Index helper (composite + unique):
```php
static::addIndexIfNotExists('uniq_order_tax_rate', ['order_id', 'tax_rate_id'], true);
```

✗ Index helper with backticked column:
```php
static::addIndexIfNotExists('idx_customer', '`customer_id`'); // double-wraps — helper adds backticks itself
```

✓ Version-gated migration (real option key is `_fluent_cart_db_version` with leading underscore; matches `database/DBMigrator.php`):
```php
if (version_compare(get_option('_fluent_cart_db_version', '0'), '1.0.34', '<')) {
    $this->migrated(); // self-healing DDL
    update_option('_fluent_cart_db_version', '1.0.34', 'no');
}
```

