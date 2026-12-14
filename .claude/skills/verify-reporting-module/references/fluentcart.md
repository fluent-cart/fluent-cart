# FluentCart reporting context

Free and Pro can own different parts of a reporting capability. A baseline lacking the relevant Pro implementation leaves that capability's comparison incomplete.

Pro ships its own reports module (`app/Modules/Reports`, `resources/reports`) and report filters (`app/Modules/AdvancedFilters/Reports`). Trace each page through both repositories.

The `free-only` dimension runs on the same clone with Pro filtered out. See [Free-only mode](runtime.md#free-only-mode).

## Data facts

The database uses installation-specific WordPress table prefixes and MySQL or MariaDB query semantics. SQLite does not reproduce its behavior.

Orders, order items, transactions, subscriptions, and reporting snapshots can have different grains. Scoping matching orders can still include unselected sibling items. Subscription replacement dates can differ from the dates that preserve subscriber continuity.

Payments, order status, refunds, subscription status, and positive gross sales are distinct facts. The metric's business definition determines which facts qualify a record.

WordPress activation can run migrations. A shared business-data snapshot does not establish equal schema state across plugin versions.

## REST access

Report endpoints live under `/wp-json/fluent-cart/v2/`. An authenticated admin page exposes the REST nonce in its localized app data. Send it as `X-WP-Nonce` with the session cookies. To seed an edge and call endpoints in one process, use the [rollback runner](runtime.md#data-access).
