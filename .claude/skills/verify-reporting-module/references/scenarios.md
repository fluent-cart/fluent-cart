# Applicability dimensions and scenarios

Derive checks from each report's business definitions and calculation path. Use these dimensions afterward to identify omissions. Each page records applicability, but shared implementation evidence can support multiple pages when the code and preconditions match. Check counts are bookkeeping, not a measure of investigative depth.

## Derive a numerical counterexample

For each metric family, record the population, grain, time basis, units, and qualifying events. For rates, define the numerator and denominator separately. Then choose inputs that make a plausible wrong implementation disagree with the business rule.

For example, a grouping check can compare periods with different numbers of calendar buckets. Establish both totals from raw events, then inspect the transformed chart, table, and export. Testing the headline alone leaves the transformation untested.

A lifecycle check can follow an entity through payment and a later full refund. Establish whether its historical membership changes separately from its net value. Build the control from the original population, including records the report drops.

A scope check can select one variant while sibling variants and unrelated failing subscriptions exist. Reconcile each displayed metric against its own selected population. Correct sales do not establish correctly scoped risk.

These examples describe reasoning methods. Derive equivalent counterexamples for the report under review rather than replaying an earlier audit.

## `scope-filter-transitions`

- A product filter restricts every metric that claims the selected scope. Parent products and variants have distinct semantics.
- Selecting all members explicitly agrees with the equivalent unfiltered population. Overlapping memberships preserve distinct-entity counts.
- Changing, clearing, navigating, reloading, and sharing filters preserve the documented scope. Hidden filters remain visible or discoverable.
- A drill-through carries the clicked card's date range, currency, and product scope.
- Identical display names keep distinct entity identities in legends, tables, exports, and selection controls.

## `aggregation`

- Changing grouping preserves totals. Unequal calendar buckets, missing days, and empty buckets remain represented.
- Chart, headline, table, drilldown, and export reconcile under the same definitions and filters.
- Empty populations, zero denominators, free paid orders, refunds, and negative adjustments have explicit meanings.
- Joins preserve intended cardinality. Multi-item orders, multiple refunds, overlapping products, and same-timestamp events expose multiplication or omission.
- Currency conversion and rounding occur at the intended stage. Source minor units and displayed major units stay consistent.

## `comparisons`

- Comparison periods align by intended relative position rather than literal date keys or array positions.
- Previous-only entities stay represented. Deltas use the right base and handle a zero base.
- Changing the comparison mode or range updates every dependent metric and label.

## `historical-lifecycle`

- Historical metrics use effective historical prices, statuses, and membership. A later replacement, refund, upgrade, or cancellation does not rewrite earlier facts without an explicit business rule.
- Status transitions in the period (paid then refunded, active then canceled, renewal then failure) land in the intended buckets.

## `date-boundaries`

- Invalid, reversed, absent, and boundary dates are distinct inputs. Invalid bounds keep their constraints.
- Timezone conversion, inclusive end dates, daylight-saving changes, and month and year boundaries retain the intended records.

## `exports`

- Exports preserve the on-screen filters, totals, and column meanings across batch sizes. A visible search has an explicit export scope.

## `failure-handling`

- Rejections, cancellations, timeouts, and empty successful responses produce distinguishable states with useful recovery.
- Query plans and measured timings cover representative narrow and broad ranges.

## `concurrency`

- Slow older responses cannot replace newer selected results. Loading indicators correspond to the active request.
- Scenario edits survive unrelated controls until an explicit reset.

## `accessibility`

- Navigation, drawers, overlays, sticky controls, and chart selectors are keyboard reachable. Focus and labels identify the active task.
- Chart selectors describe the data actually plotted after global filters change.

## `dark-mode`

- Dark mode preserves contrast and readable values in charts, tables, tooltips, and filter controls.

## `responsive`

- Narrow screens, dense tables, and long labels keep values readable. Filter controls fit their containers and expose selected values.

## `rest-contract`

- Request examples reproduce the UI scope. Errors identify invalid parameters rather than returning misleading success.
- Field names, units, grouping keys, and zero-value conventions match their consumers.
- Permission checks apply to reporting endpoints and exports. Restrict security checks to the authorized module and data.

## `free-only`

- With the companion plugin inactive, the page is absent, degrades to a defined state, or computes without companion filters. Companion-only filters stop applying visibly rather than silently.
