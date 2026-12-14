# Finding and coverage contract

The review has three records: comparison metadata, coverage, and findings. Raw evidence stays separate from public report content.

## Comparison metadata

Each repository record includes its path, requested refs, resolved full commits, dirty state, and target assets. A release baseline also includes the readme path and commit, declared Stable tag, package origin, package digest, and verified package version.

Runtime records include database snapshot identity, schema differences, active companion plugins, timezone, currency, PHP and database versions, and unavailable dependencies. A missing baseline does not invalidate an independently confirmed target defect.

## Coverage

The coverage record holds the applicability matrix and the outcome of every required check. Each page record contains its owning repositories, routes and endpoints, metric definitions, one cell per dimension, its `edges`, its `parity` entries, and its checks.

A cell is `applicable` and lists the IDs of its checks, or `excluded` with a reason that cites source.

Each edge has a `kind`, a pinned source `ref`, and the `check` on this page that exercises it. Kinds:

- `missing-partner`: a join or relation whose partner row can be missing.
- `tie`: equal timestamps or IDs where a dedupe, ordering, or first/previous rule decides the result.
- `later-transition`: a status or lifecycle change after the reported period.
- `no-match`: a filter or search that can match nothing.

When an edge's check is `verified` or `failed`, the check carries `edge-seed` evidence, or the edge carries `live_rows`: a reference to a saved query result showing live rows that already contain the edge.

Each parity entry is `{capability, baseline, target, changed, check}`. `baseline` and `target` are pinned source locations, or null on the side that lacks the capability. An entry with a null side or `changed: true` names the `check` on this page that settles whether the difference is a regression or intended. Only such a check can take the `question` status.

An empty `edges` or `parity` list needs a sibling `edges_reason` or `parity_reason`, such as an unresolved baseline.

Each check has one `track`: `data` or `experience`. Link separate data and experience checks when both are needed. Each statement names a concrete behavior, its inputs, and the expected result. Split independent claims so evidence settles the full statement. Each check records its owner, its status, and three separate outcomes:

- `executed`: evidence that the request or interaction ran, such as a saved response or a capture.
- `reconciled`: an independent control's `result` (`agree` or `disagree`) and its evidence.
- `observed`: a capture of the actual UI.

Each evidence item identifies its kind as `ui-observation`, `runtime-response`, `source-trace`, `independent-db-control`, or `edge-seed` (a script that creates an edge inside a rolled-back transaction or disposable clone). Source reasoning and illustrative arithmetic do not imply a query was executed.

Status rules:

| Status | `data` track requires | `experience` track requires |
| --- | --- | --- |
| `verified` | `executed` evidence, and `reconciled.result` is `agree` with `independent-db-control` evidence | `observed` with `ui-observation` evidence |
| `failed` | `executed` evidence, `reconciled.result` is `disagree` with `independent-db-control` evidence, and a `finding` ID | `observed` with `ui-observation` evidence, and a `finding` ID |
| `question` | a `question` for the product owner, and `ui-observation` or `runtime-response` evidence of the difference | same |
| `blocked` | a `reason` and at least one `reassignment` attempt naming the owner tried and why it failed | same |
| `untested` | a `reason` | same |

A `source-trace` can settle a source-inventory check. The legacy `settles_on: "source-trace"` field records that distinction. Such a check cannot establish an empirical finding or substitute for execution of a claimed reporting behavior, so a `failed` check cannot settle on source.

Data verification requires the executed result as well as the independent control. For frontend calculations, retain a linked observation of the actual displayed result. The control must start from raw business facts and include records the implementation might exclude. Repeating the implementation's WHERE clauses is not an independent definition of the population.

Evidence reused across pages names the shared implementation, matching preconditions, and consumer wiring that justify reuse. Keep page-specific behavior in separate checks. A shared filter defect does not settle that page's unrelated metric calculations.

Each evidence `reference` takes one of three forms:

- An HTTP or HTTPS URL.
- A pinned source location, written `REPOSITORY@COMMIT:PATH:LINE` with the full 40-character commit SHA, for example `fluent-cart@<sha>:app/Http/Controllers/ReportController.php:120`. A line range uses `LINE-LINE`.
- A local file path, optionally followed by `#fragment`. A relative path resolves against the coverage record's directory.

UI evidence also records the `runtime` it ran against, such as the asset manifest digest, so a capture taken before a rebuild is detectable.

`timing` records minutes per phase for each owner. Separate source review, controls and fixtures, target execution, baseline comparison, browser work, challenge, and report production. Record waits and rework with causes. Concurrent owner durations are effort, not additive wall time. Use runtime phase timestamps for elapsed run time.

## Findings

Reviewer-facing content is independent of the conversation. Reproduction steps are self-contained. Discovery attribution and iteration history belong outside the report. Source references are pinned to reviewed commits. Credentials and unrelated personal data are excluded.

Each finding includes these fields:

- `id`, `page`, `title`, and `severity`: a stable identifier, affected report, observable symptom, and impact-based priority. Severity is one of:
  - `P1` (High): wrong figures or broken behavior that affects important business decisions or workflows.
  - `P2` (Medium): a defect that affects a narrower task, or has a practical workaround.
  - `P3` (Low): a minor or cosmetic issue that does not change reported figures or block a task.
- `steps`: complete ordered reproduction steps, including dates, timezone, currency, selections, and relevant data conditions.
- `expected`: the intended outcome and its basis in a business rule, independent calculation, or verified baseline.
- `actual`: the observed outcome, quantitative difference, and user impact.
- `recommendation`: the smallest repair direction supported by the evidence.
- `release`: `status`, `label`, and `explanation`, including how the comparison was established.
- `sources`: source or evidence links with `label` and `url`. Code references identify the repository, immutable commit, path, and line.
- `visual.expected` and `visual.observed`: evidence panels with `kind`, `heading`, `body`, `metrics`, `image`, and `caption`.

Technical evidence also records the exact REST parameters, relevant response fields, SQL and bindings, control calculation, runtime conditions, and source locations. Local sanitized SQL, JSON, CSV, text, and log files can be attached through a relative `sources[].url`. The renderer embeds them as escaped text. HTTP and HTTPS source links remain external links. Evidence claims distinguish observed execution from source-derived predictions.

Independent-review status records whether another reviewer reproduced or traced the claim, or whether that check remains pending. A second source trace can challenge a finding but does not replace its original runtime evidence.

## Release classifications

| Status | Meaning |
| --- | --- |
| `regression` | Equivalent baseline behavior works and the target breaks it. Runtime or decisive source evidence establishes the change. |
| `existing` | Equivalent behavior is defective in both baseline and target. |
| `new-feature` | The affected user capability is absent from the baseline. A new route or component name alone is insufficient. |
| `unverified` | The target defect is supported, but equivalent baseline behavior has not been established. |

For explicit commit comparisons, labels refer to the baseline commit rather than claiming a public-release history.

## Visual evidence

Panel kinds are `baseline-capture`, `product-capture`, `verified-control`, `captured-response`, `illustration`, and `missing`. A `missing` panel marks unavailable visual evidence, and its caption explains why the capture is unavailable. It is a gap marker, not an evidence source. Captions identify what was captured, its scope, and its evidentiary limit. `metrics` is a list of `{label, value}` pairs.

Each finding has expected and observed panels. For data findings, a saved control and executed response can supply the panels without screenshots of explanatory prose. Use product captures for visible defects and frontend transformations. Record a missing-capture reason where needed.

`image` is a local raster path relative to the report JSON, an absolute local path, or null. A null image has an explicit missing-evidence explanation in the caption. The renderer rejects a panel with no image and no caption. Illustrations show intended behavior but do not establish a working product. Text cards and screenshots of query summaries retain their control or explanatory labels.

The reusable renderer embeds PNG, JPEG, and WebP images. Video evidence requires a suitable report adaptation or an HTTP or HTTPS artifact link with a truthful caption. Local source attachments must stay inside the input JSON directory and use `.sql`, `.json`, `.csv`, `.txt`, or `.log`.

## Renderer input

`python3 scripts/render_report.py INPUT.json OUTPUT.html` consumes this outer structure:

```json
{
  "title": "Reporting verification",
  "reviewed_at": "YYYY-MM-DD",
  "scope": "Named report pages and review boundaries",
  "comparison": {
    "baseline": "Declared release or resolved baseline commit",
    "target": "Resolved target commit",
    "commits": [{"repository": "fluent-cart", "commit": "<40-character target commit>"}, {"repository": "fluent-cart-pro", "commit": "<40-character target commit>"}]
  },
  "findings": [],
  "questions": [{"check": "orders.parity.2", "page": "Orders", "question": "Was the monthly summary table removed on purpose?"}]
}
```

The findings array uses the fields above. `comparison.commits` copies each repository's target identity from the comparison record; the report header links each one to its GitHub commit. `questions` copies the validator's open questions, and the report shows them in a full-width band under the header. The coverage record accompanies the report so reviewers can distinguish tested behavior from omitted scenarios. The renderer packages evidence and validates input shape. It does not establish that a finding or classification is true.

## Record validator input

`python3 scripts/validate_records.py --comparison comparison.json --coverage coverage.json` validates record structure. Additional fields preserve raw discovery metadata. Validation establishes neither source identity nor calculation correctness: it confirms that each claimed outcome carries the kind of evidence that could settle it.

A comparison record has this shape. Identity status describes the recorded source identity. Runtime status separately describes whether the running build matches it.

```json
{
  "repositories": [{
    "name": "repository-name",
    "baseline": {"identity": "resolved commit or release identity", "status": "verified"},
    "target": {"identity": "resolved target commit", "status": "verified"},
    "runtime": {"status": "unverified", "reason": "Compiled asset identity has not been established."}
  }],
  "limitations": ["Baseline package origin has not been established."]
}
```

Identity and runtime statuses are `verified` or `unverified`. Unresolved identities use `unknown`. An unverified runtime requires a reason.

A coverage record has this shape:

```json
{
  "scope": "Selected report pages",
  "pages": [{
    "page": "Report name",
    "repositories": ["fluent-cart", "fluent-cart-pro"],
    "cells": {
      "aggregation": {"status": "applicable", "checks": ["revenue.aggregation.1"]},
      "exports": {"status": "excluded", "reason": "fluent-cart@<sha>:resources/admin/Modules/Reports/Revenue.vue:12 renders no export control."}
    },
    "checks": [{
      "id": "revenue.aggregation.1",
      "dimension": "aggregation",
      "statement": "Grouping by month preserves the period total shown in the headline.",
      "track": "data",
      "owner": "sales-owner",
      "status": "verified",
      "outcomes": {
        "executed": {"evidence": [{"kind": "runtime-response", "reference": "responses/revenue-month.json"}, {"kind": "edge-seed", "reference": "seeds/same-second-orders.sql"}]},
        "reconciled": {"result": "agree", "evidence": [{"kind": "independent-db-control", "reference": "controls/revenue-month.sql"}]}
      }
    }],
    "edges": [{"kind": "tie", "ref": "fluent-cart@<sha>:app/Services/Report/RevenueReportService.php:140", "check": "revenue.aggregation.1"}],
    "parity": [{"capability": "Group by month", "baseline": "fluent-cart@<sha>:resources/admin/Modules/Reports/Revenue.vue:40", "target": "fluent-cart@<sha>:resources/admin/Modules/Reports/Revenue.vue:52", "changed": false}],
    "gaps": []
  }],
  "timing": {"sales-owner": {"setup": 12, "investigation": 55, "report": 10}},
  "gaps": []
}
```

The validator requires every dimension in [the dimensions reference](scenarios.md) on every page. It checks the status rules and the edge and parity rules above, computes the coverage summary from the checks, and reports the record gate: `pass` when every recorded required check is `verified`, `failed`, or `question`, otherwise `incomplete` with the list of unsettled checks. It returns the open questions in `summary.questions`.

The gate does not evaluate whether a statement is overbroad, a control repeats the faulty implementation, or a business transformation is absent from the matrix. Review those conditions before claiming completion. Record gaps in the coverage file and report even when the record gate passes. Include business-definition questions alongside the validator's parity questions.

Each page names at least one owning repository, and each one matches a comparison repository `name`. Each check ID is unique across the review. Evidence references point to actual saved artifacts or pinned source locations.

