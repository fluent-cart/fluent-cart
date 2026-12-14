# Report timezones

Reports, the Dashboard and the store digest email count days in the WordPress site timezone (`wp_timezone()`), and the screens say so
("In store time: <zone>").

- `ReportHelper::processParams()` reads the picked calendar day in the site timezone and converts the bounds to UTC
  once. Order dates are stored in GMT, and the query builder binds a DateTime without its zone.
- Date grouping uses `ReportHelper::storeTimeSql()`, which applies a per-date offset that PHP builds, daylight saving
  included. MySQL timezone tables are often not loaded.
- Date presets ("Last 7 days") are saved as keys, and the server resolves them from today.

## Known exceptions

- **Stored cohort snapshots** keep the months they were built with. Snapshots built before the switch to store time
  use UTC months until the next "Generate Snapshots" run. This is deliberate: no notice, no automatic rebuild.
- **`GET reports/quick-order-stats` stays in UTC.** No admin screen calls it.
- **Installments "as of" today** (the schedule months and the overdue cut-off) still uses the UTC day
  (`ReportHelper::asOfDate()`). The "started between" filter and the started bars use store days.

## TODO: MCP tools

The MCP report tools (`app/Modules/MCP/Tools/ReportTools.php`, `TransactionTools.php`, `ProductFinancialsTools.php`)
still resolve ranges ("today", "last 7 days", "this month") on the UTC calendar, and they group with
`DATE_FORMAT(created_at)` in UTC. `ReportTools::resolveRange()` even documents store time.

Move them to the site timezone with the same helpers, and test them on a non-UTC store. Planned for later.
