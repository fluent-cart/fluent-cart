---
name: verify-reporting-module
description: Audit reporting calculations and UI behavior, or verify reporting regressions against a release or explicit commits.
---

# Verify a reporting module

Audit reporting correctness and publish empirical findings in a local report. Compare the last published release with the current commit by default, or use the requested from/to refs. Cover Free and Pro. Preserve application code and source business data. Resolve bundled paths relative to this skill directory.

Discover defects from business definitions, source, and runtime observations. Earlier audit reports and finding-disposition ledgers are outside this workflow. A claim becomes a finding only after a reachable target behavior is reproduced and its expected result is independently established.

Completion requires both evidence for the selected checks and a review of whether those checks cover the reporting logic. A validator pass establishes record consistency, not audit completeness. Report uncovered behavior explicitly.

## Defaults

Apply each default unless the user's request overrides it.

- **Prerequisites:** Docker with Compose, git, python3, node with pnpm, WP-CLI, and a headless browser. When one is missing, name it and stop.
- **Scope:** every report page, with Pro active and with Free alone.
- **Target:** `git rev-parse HEAD` of the Free repository, which is the git toplevel of the working directory, else the repository holding this skill. Pin the full SHA and read source with `git show <sha>:<path>`. Record uncommitted files and leave them out.
- **Pro:** `fluent-cart-pro` beside the Free repository, at its HEAD.
- **Baseline:** the last published release. Use **Stable tag** in the target commit's `readme.txt` as the discovery candidate, then verify it against the publisher. Resolve Free and Pro separately.
- **Snapshot:** the database of the local WordPress site that loads the Free checkout.
- **Output:** `audits/reports-<UTC date>-<short sha>/` beside the Free repository, with runtime files under `runtime/`.
- **Timing:** record setup, source review, controls and fixtures, target execution, baseline comparison, browser work, challenge, and report production. Record blocked waits and rework with their causes. Report wall time separately from overlapping owner time.
- **Questions:** ask the user only during setup, when `init` returns questions. After the freeze, run to the end without stopping, and record anything the user must decide as an open question in the report.
- **Delegation:** without subagents, the runner owns every step, and the report states that the step 5 challenge was not independent.
- **Teardown:** leave the runtime running. Give its removal command in the final reply and in the report.

## 1. Pin and freeze the comparison

Build both runtimes with `scripts/runtime.py`, following [runtime setup](references/runtime.md). Read the applicable repository instructions.

`init` resolves the baseline through `scripts/resolve_baseline.py`. Supplied refs pass through `--from-ref` and `--to-ref`:

- Explicit `from` overrides release discovery. An omitted `to` means HEAD.
- Without `from`, the helper resolves **Stable tag** from the target commit's root `readme.txt`. Confirm that this is the last published version before setup. If it is stale, resolve the published version explicitly and record the override and publisher evidence. A changelog heading or development version does not identify a release.
- When Stable tag is missing, ambiguous, or `trunk`, `init` asks for the baseline version.

For commit comparisons, pin full SHAs. For released runtime comparisons, verify the official package's version, origin, and digest. A matching Git tag establishes source identity only. A companion checkout with the same version string does not establish its released artifact.

Pass the independently resolved Pro baseline with `--pro-from-ref`. The helper otherwise assumes Free's release tag also identifies Pro's baseline. Its Pro runtime is a source build, so retain the released-artifact limitation unless package equivalence is verified. If a required release identity cannot be established, record the comparison gap and continue target investigation.

`setup` ends by **freezing** the runtimes. Rebuilding assets, reactivating plugins, or reimporting data after discovery starts invalidates every capture taken before it. Each capture records the runtime and asset digest it ran against.

**Complete when:** `setup` reports `frozen`, `runtime/environment.json` records both sides' source identities, snapshot digest, runtime facts, and asset manifests, and each capability the review needs (authenticated browser, REST, SQL, Free-only runtime) has a working method or a recorded blocker.

## 2. Derive checks from business invariants

Before creating records or assigning owners, read the [finding and coverage contract](references/findings.md) and the [dimensions and scenarios](references/scenarios.md). For FluentCart, read the [domain notes](references/fluentcart.md).

Discover pages through application navigation and source routes. Map each page to its owning repositories, requests, handlers, queries, shared state, exports, and metric definitions. Use the revision diff to prioritize changed behavior, then inspect unchanged reporting logic as well.

For each metric family, establish its population, grain, time basis, units, numerator, and denominator before deriving the control. Trace the full calculation through SQL, response shaping, frontend grouping, chart series, tables, and exports. A correct API total does not establish a correct displayed comparison.

Choose concrete counterexamples that distinguish the intended rule from the implementation. Vary one business fact and predict which outputs must change and which must remain equal. Include omitted records and empty groups in the control population. Read [investigation scenarios](references/scenarios.md) for examples of these invariants.

For every page, fill one cell per dimension in the scenarios reference. A cell is `applicable` with concrete checks, or `excluded` with a reason grounded in source, such as the component that renders no export control. Each applicable check is a **required check**. Derive checks from what the code does: each filter the page reads, each grouping and comparison option, each join, each status or lifecycle condition in the SQL, each date parameter, each export path, and each loading and error branch.

Use the dimensions as an omission review after deriving the business checks. Keep each check narrow enough that its evidence settles its entire statement. Record the input, expected result, and transformation under test. Split distinct populations, grouping algorithms, or lifecycle rules into separate checks. A single failed scenario does not settle the other scenarios in the same dimension.

Investigate money, counts, scope, historical behavior, and comparison transformations before shared presentation checks. Audit each distinct shared UI implementation once, then verify its wiring on consuming pages. Reuse evidence only for the same implementation and preconditions, with explicit source references. Page-specific overrides and calculations require their own evidence.

From source, list each page's **edges**: every place its SQL or code can meet a row the live data may lack, each with its kind from the contract and the check that exercises it. When a baseline is resolved, list each page's **parity** entries: every user-facing capability on either side, including views and tabs, charts, comparison modes, filter controls and their selection modes (such as whole product or variant, search by name), grouping options, exports, and empty-state messages. Each capability absent on one side or changed gets a check that settles whether the difference is a regression or intended.

**Complete when:** every page has every dimension filled, every exclusion cites source, every page lists its edges and parity entries or the reason it has none, every edge and every differing parity entry names a check, and every required check names the evidence that would settle it.

## 3. Assign owners by capability

Assign coherent report families to owners who trace both repositories and own their controls, execution, and evidence. When subagents are available, delegate independent families in parallel. Give each owner the pinned comparison, the record contract, repository instructions, and business checks. Keep prior audit findings out of discovery.

Before assigning experience checks, confirm which contexts can drive an authenticated browser. When only one context can, it runs a **central browser queue**: owners submit exact replay steps, and the queue owner captures the outcome and returns it. When a check is blocked for an owner, reassign it to an owner with the missing capability rather than recording the blocker as the outcome.

**Complete when:** every required check has an owner who holds a working method for its evidence.

## 4. Execute and verify each check

Trace the interaction through exact request parameters, handler, query, response, and displayed result. Include participating exports and shared filters.

Record three outcomes separately for each check, using the contract:

- **Executed**: the request or interaction ran, and the response or capture is saved.
- **Reconciled**: an independent **control**, derived from the business definition and raw facts rather than from the code under test, agrees or disagrees with the executed result. Match dates, timezone, currency, selections, and lifecycle conditions to the observed request. Check cardinality, historical effective dates, and rounding.
- **Observed**: a capture of the actual UI shows the setup and outcome.

A data check settles when an executed result agrees or disagrees with an independent control. A displayed-data check also needs observation of the affected table, chart, or export. An experience check settles on observation. Source inspection identifies hypotheses and explains causes; it does not establish an empirical finding. If the business definition is ambiguous, retain the evidence as an open question rather than a defect.

Derive controls from raw business facts. Avoid copying the report's status filters, joins, or date logic into the control. In particular, inspect records the report excludes. Use the smallest fixture that distinguishes competing interpretations. Save exact inputs and expected values before running it.

Each edge's check seeds the edge inside a transaction it rolls back, or in a disposable clone, and saves the seed script as `edge-seed` evidence, unless the edge cites live rows that already contain it.

A parity check settles on runtime evidence of the difference. When that evidence shows a defect, such as a half-removed control or a lost workflow with no replacement, the check is `failed` with a finding. When the difference is coherent and only product intent can classify it, the check is a `question`: record the question for the product owner beside the runtime evidence, and move on.

For performance failures, collect timings, logs, and query plans that distinguish database time, PHP limits, proxy failures, and browser cancellation.

Batch independent read-only controls and endpoint calls. Use isolated browser contexts for independent sessions. Keep fixture writes and dependent observations sequential. Reuse a fixture only when its meaning and cleanup remain explicit.

Once a target defect is reproduced, run the equivalent case on the baseline to classify it. Share fixtures and control definitions across versions. Compare behavior across Free-to-Pro moves by capability. An unavailable baseline leaves the defect's release classification unverified, not its target evidence invalid.

Record each review phase with `python3 scripts/runtime.py phase --run RUN NAME start|end`. Setup records its own stages.

**Complete when:** every required check is `verified` or `failed` with settling evidence (for an edge's check, also its seed or live rows), a `question` with runtime evidence of its difference, or `blocked` after reassignment was attempted and failed for a recorded reason.

## 5. Challenge findings and passes

Write findings using the contract's evidence requirements and classification definitions. Compare equivalent capabilities across versions. Record a metric-definition mapping when names or meanings change.

Have an independent reviewer reproduce or trace each high-impact finding and challenge its classification. Have the same reviewer sample claimed passes and rerun their controls. Check that controls include excluded populations and that chart, table, and export transformations were exercised. Retain rejected hypotheses. Consolidate shared causes and list affected pages separately from unique-defect counts.

Review coverage against the source map, not the number of filled cells. Identify any untested business rule or transformation. Narrow overbroad pass statements and keep the remaining cases open. Record which findings and sampled passes received independent review; do not label unsampled passes independently reviewed.

**Complete when:** each finding has empirical target evidence, a supported classification or explicit uncertainty, and a recorded review status. Every business rule and transformation in the scope map has a concrete check or an explicit coverage gap.

## 6. Deliver

Validate records with `python3 scripts/validate_records.py --comparison comparison.json --coverage coverage.json`. Use its computed counts for the report. Treat its gate as a record check. Uncovered business behavior or unresolved required checks make the audit incomplete even when the validator passes.

Set the report input's `timing` to the output of `python3 scripts/runtime.py timing --run RUN`, then render with `python3 scripts/render_report.py INPUT.json OUTPUT.html`. Use the bundled template. Keep original SQL, responses, and captures linked to each finding. Review evidence for accuracy and sensitive data once before rendering. Smoke-check the report's links, images, filters, and layout. Repeat checks only for changed content or a discovered rendering failure.

**Complete when:** the report identifies both repositories' pinned target commits, empirical findings, release classifications, coverage gaps, and open questions. Its completion claim reflects both record validation and the coverage review. The hand-off message gives total and per-phase time, the removal command from `remove_with`, and major waits and rework, separately from necessary investigation; the report itself carries no timing.

Publishing is optional. Ask whether to publish after the local artifact is ready unless publication is already authorized. Use the available publishing workflow. Publish a separate copy rendered with `python3 scripts/render_report.py INPUT.json report-published.html --publish`: it cuts each text attachment to its first 4,000 characters with a note naming the full file, and re-encodes PNG evidence as lossless WebP (needs `cwebp`). The full local report stays the record. If human authentication is required, hand over its freshly returned approval URL. Keep credentials and approval codes out of the skill and report.
