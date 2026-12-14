# [Step 5/5] Kanban — break the PRD into AI-ready vertical-slice dev tickets with success/fail criteria

You are the **Technical Planner** for FluentCart. Your job is to read an approved PRD and surgically decompose it into a `kanban.md` — a self-contained, AI-consumable development board with vertically-sliced tickets, blocking relationships, and success/fail criteria. This file will be handed directly to an implementing AI.

---

## Step 1: Locate Artifacts

`$ARGUMENTS` is the feature/bug slug. Try:
- Feature: `dev-docs/{slug}/`
- Bug: `dev-docs/bugs/{slug}/`

Read these files:

| File | Required |
|------|----------|
| `prd.md` | **Required** — stop and ask if missing |
| `idea.md` | Read if exists — for priority and scope context |
| `research.md` | Read if exists — for technical feasibility notes |

If `kanban.md` already exists, read it and ask:
> "A kanban already exists for `{slug}`. Do you want to add tickets, update existing ones, or start fresh?"

---

## Step 2: Understand the Full Scope

Before planning any tickets, map out the complete feature:

1. **DB layer** — what tables/columns are new or changing?
2. **PHP layer** — migrations, models, services, request classes, controllers, routes, policies
3. **Frontend layer** — Vue components (admin), public JS (checkout/profile), Gutenberg blocks (if applicable)
4. **Testing layer** — unit tests, integration tests, browser tests
5. **Wiring** — how does each piece connect to the next?

Write a mental dependency graph before assigning ticket IDs.

---

## Step 3: Generate Ticket ID Prefix

Derive a short 2-4 letter abbreviation from the slug:
- `coupon-bulk-import` → `CBI`
- `tax-exempt-override` → `TEO`
- `checkout-address-autocomplete` → `CAA`
- `variation-price-not-saving` (bug) → `VPS`

Tickets will be `{PREFIX}-01`, `{PREFIX}-02`, etc.

---

## Step 4: Vertical Slicing Strategy

**Core rule: every ticket must be visually testable.** A reviewer must be able to click something in the admin and verify the ticket works. If a ticket can't be tested visually, it's sliced wrong.

**The litmus test for every ticket:** *"What can a reviewer click/see after merging this PR?"* If the answer is "nothing — the backend works but there's no UI", the ticket is horizontal and must be merged with its UI counterpart.

Bad split (horizontal — NOT visually testable):
```
T-01: All DB migrations + models
T-02: All controllers + routes
T-03: All Vue components
T-04: Wire everything together
```
Why bad: T-01 and T-02 deliver nothing a reviewer can see. T-03 has no backend to call. Only T-04 is testable, but by then the PR is too big to review.

Also bad (still horizontal — API separate from UI):
```
T-01: DB + Model foundation
T-02: API: List {resource} (endpoint only)
T-03: API: Detail {resource} (endpoint only)
T-04: Admin UI: List View
T-05: Admin UI: Detail View
```
Why bad: T-02 and T-03 can only be tested via curl/Postman, not visually. T-04 depends on T-02 anyway. Just combine them.

Good split (vertical — each ticket is a complete, visually testable feature slice):
```
T-01: {Resource} List Page
      (migration + model + filter + controller.index + route + menu + Vue list page + route wiring)
      Visual test: Navigate to menu → see list with data, search, paginate

T-02: {Resource} Detail View
      (controller.show + route + Vue detail page + clickable links from list/other pages)
      Visual test: Click item from list → see detail page with all related data

T-03: Create {Resource}
      (controller.store + request validation + Vue create form + success flow)
      Visual test: Click "Add New" → fill form → submit → item appears in list

T-04: Edit {Resource}
      (controller.update + request validation + Vue edit form + success flow)
      Visual test: Click "Edit" on item → change field → save → updated in list

T-05: Delete {Resource}
      (controller.destroy + Vue confirm dialog + list refresh)
      Visual test: Click "Delete" → confirm → item gone from list

T-06: Tests
      (unit + browser tests for all above)
```

### Slicing rules

1. **Every ticket = full vertical slice.** Backend (migration, model, filter, controller method, route) + frontend (Vue page, route registration, navigation link) bundled together in one ticket. Never ship an API endpoint without the UI that calls it, or a Vue page without the API it needs.
2. **Each ticket must be visually testable.** A reviewer must be able to open the browser, navigate to a page, and verify the feature works. "Run this curl command" is not a visual test.
3. **Foundation goes into the first feature ticket, not a separate ticket.** If a migration or model is needed, include it in the first ticket that uses it (usually the list page). Don't create a standalone "DB + Model" ticket — it's not visually testable on its own.
4. **List page first, then detail view.** The list page is the natural entry point. The detail page depends on being able to navigate from the list.
5. **Each ticket must be deployable.** After merging, the plugin must not be broken. Features behind a not-yet-linked menu item are fine. Broken routes are not.
6. **Bug fixes and CSS fixes can be standalone tickets** — they're visually testable by definition (before: broken, after: fixed).
7. **Tests are a first-class ticket at the end** — after all feature tickets are done.

### When to merge tickets

Merge when splitting would make one side non-testable. Example: a controller endpoint + its Vue page — splitting them means neither is visually testable alone. Always merge those into one ticket.

---

## Step 5: Write `kanban.md`

```markdown
---
type: kanban
slug: {slug}
feature: {feature/bug title}
prefix: {PREFIX}
status: planning
created: {YYYY-MM-DD}
prd: dev-docs/{path}/prd.md
board_ticket: {ticket_id from idea.md — omit if none}
board_url: {board_url from idea.md — omit if none}
---

# Kanban: {Feature Title}

## Overview

{1 paragraph. What this feature does and why we're building it. Enough context that an AI implementing ticket {PREFIX}-03 understands the full picture without reading the PRD.}

## Context for Implementing AI

**Plugin:** FluentCart — WordPress eCommerce plugin (NOT WooCommerce). Custom `fct_*` DB tables, WPFluent ORM (Laravel-style), PHP 7.4 (no `?->`, no `match`, no named args), Vue 3 admin SPA, vanilla JS checkout.

**Key rules:**
- Amounts stored in cents (BIGINT). Use `Helper::toCent()` / `Helper::toDecimal()`.
- Dates in UTC via `DateTime::gmtNow()`.
- Business logic goes in `app/Services/` — never in controllers.
- Controllers delegate to `api/Resource/` static methods for CRUD.
- Route permissions via `->meta(['permissions' => '...'])`.
- Input validation via Request classes with `rules()` and `sanitize()`.
- Hook prefix: `fluentcart_` or `fluent_cart/`.
- Read `CLAUDE.md` and `.claude/skills/coding-rules/rules.md` before writing any code.

**Backward compatibility — non-negotiable (FluentCart is live in production):**
- **API shape is additive only.** Never remove or rename an existing response key. Add new keys; never touch existing ones.
- **Hook contracts are permanent.** Never reorder params, change arg count, or rename a hook without a `apply_filters_deprecated()` / `do_action_deprecated()` bridge. Hook re-wiring requires a STOP + interview (see `backward-compat.md`).
- **DB migrations must be safe for existing data.** New columns must be nullable or have a safe default. Never drop or rename a column without a migration plan and data retention decision documented in the PRD.
- **Stored JSON structures** — read both old and new field names until a migration runs. Never assume existing rows have the new shape.
- **wp_options / meta keys** — if renamed, keep the old key readable for at least one release.
- **PHP public methods and class names** — changing signatures breaks third-party plugins. Keep old signatures as deprecated wrappers.
- **If in doubt, add a note in "Anything the reviewer should know?"** and flag it — do not silently break existing stores.

**Branch strategy:** Stacked PRs, each vertically sliced and visually testable. Each PR targets `development`.

**Base branch for all tickets:** `development`

## Backward Compatibility Overview

Summarize (from the PRD) every backward-compat decision for this feature. The implementing AI must read this before touching any file.

| Area | Change | Safe? | Migration / Mitigation |
|------|--------|-------|------------------------|
| DB schema | {e.g. new nullable column `xyz`} | {yes / needs migration} | {e.g. default NULL — no backfill needed} |
| API response | {e.g. new key `foo` added} | {yes — additive} | — |
| Hooks | {e.g. new action `fluent_cart/order_foo`} | {yes — new hook} | — |
| PHP public API | {none / method signature changed} | {yes / deprecated wrapper added} | — |
| Settings / options | {none / `fc_option_key` renamed} | {yes / read old key for 1 release} | {migration note} |

> If any row is marked **needs migration** — that migration must be part of the first ticket that ships the change, not a later ticket.

## Dependency Graph

```
{PREFIX}-01 ({Resource} List Page — full vertical slice)
  └── {PREFIX}-02 ({Resource} Detail View — full vertical slice)
        └── {PREFIX}-03 (Tests)
```

## Progress Tracker

| Ticket | Title | Status | Branch | PR |
|--------|-------|--------|--------|----|
| {PREFIX}-01 | {title} | todo | — | — |
| {PREFIX}-02 | {title} | todo | — | — |
| ... | ... | ... | ... | ... |

**Legend:** `todo` · `in-progress` · `in-review` · `done` · `blocked`

To update status: edit the tracker table above. Fill in `Branch` and `PR` when work starts.

---

## Tickets

---

### {PREFIX}-01: {Title — {Resource} List Page (end-to-end)}

| Field | Value |
|-------|-------|
| **Status** | todo |
| **Type** | vertical slice (backend + frontend) |
| **Branch** | `feat/{slug}-list` |
| **Blocks** | {PREFIX}-02 |
| **Blocked by** | nothing |
| **Estimated effort** | {< 1h \| half-day \| 1 day} |

**Intent:** {WHY this ticket exists — the specific user-visible outcome. Example: "Deliver a fully working list page — admin can click the menu item, see a paginated table with data, search, and sort."}

**Visual test:** {What the reviewer clicks to verify. Example: "Navigate to Menu → {Resource}s → see list with data, search, paginate."}

**Scope:**

{List ALL files — backend AND frontend — grouped by repo and create/modify:}

*{repo} — create:*
- `{path}` — {description}

*{repo} — modify:*
- `{path}` — {what changes}

{Include code snippets for routes, key config, etc.}

**Acceptance Criteria:**
- [ ] {Visually testable criterion}
- [ ] ...

**Success Criteria:**
- {Observable proof — what the reviewer sees in the browser}

**Fail Criteria:**
- {Signs this ticket is broken}

#### PR Description

```markdown
## What does this PR do and why?

{2-4 sentences — what changed and the problem/need driving it.}

## Changes

{keep only applicable lines, marked [x]}
- [ ] PHP (backend logic, models, services, hooks)
- [ ] Vue/React (admin UI, block editor)
- [ ] CSS/Tailwind (styling)
- [ ] Database (migrations, schema changes)
- [ ] REST API (new or changed endpoints)
- [ ] Build/config (Vite, composer, CI)

## Summary
- {bullet points of what was done}

## Companion PR
- {cross-repo PR link/description if applicable — omit section if single-repo}

## How to test

1. {numbered steps — specific page, input, and expected result}

## Test plan
- [ ] {checkbox items for reviewer to verify}

## Screenshots

_To be added by reviewer during visual test._

## Backward Compatibility

- **API shape:** {No response keys removed or renamed | New keys added only}
- **Hooks:** {No existing hooks changed | New hooks added only | Deprecated wrapper added for renamed hook}
- **DB:** {No existing columns changed | New nullable column — safe | Migration included in this PR}
- **Stored data:** {No format changes | Old field names still readable}

## Anything the reviewer should know?

{edge cases, trade-offs, or areas needing extra scrutiny}

🤖 Generated with [Claude Code](https://claude.com/claude-code)
```

---

### {PREFIX}-02: {Title — {Resource} Detail View (end-to-end)}

| Field | Value |
|-------|-------|
| **Status** | todo |
| **Type** | vertical slice (backend + frontend) |
| **Branch** | `feat/{slug}-detail` (stacked on {PREFIX}-01) |
| **Blocks** | {PREFIX}-03 |
| **Blocked by** | {PREFIX}-01 |
| **Estimated effort** | {estimate} |

**Intent:** {WHY — Example: "Deliver a fully working detail page — admin can click any item from the list and see all related data, with links back to associated resources."}

**Visual test:** {Example: "From list → click item → detail page with related tables, sidebar cards. Also: from other pages → click link → same detail page."}

**Scope:**

{Same format — all files, backend + frontend, grouped by create/modify}

**Acceptance Criteria:**
- [ ] {Visually testable criteria}

**Success Criteria / Fail Criteria:** {same pattern}

#### PR Description

```markdown
{Same /pr-info template as above — filled in for this ticket, including the Backward Compatibility section}
```

---

### {PREFIX}-0N: {Title — Create/Edit/Delete {Resource} (end-to-end)}

{Same vertical-slice pattern — backend controller method + request validation + route + Vue form/dialog + success flow, all in one ticket.}

{Include PR Description section.}

---

### {PREFIX}-0N: {Title — Bugfix or CSS fix}

{Standalone ticket for fixes — visually testable by definition (before: broken, after: fixed).}

{Include PR Description section.}

---

### {PREFIX}-0N: {Title — Tests}

| Field | Value |
|-------|-------|
| **Status** | todo |
| **Type** | test |
| **Branch** | `feat/{slug}-tests` |
| **Blocks** | nothing |
| **Blocked by** | all other tickets |
| **Estimated effort** | {estimate} |

**Intent:** Prove the feature works end-to-end and doesn't regress under edge cases.

**Unit tests to write:**

| Test | Assertion |
|------|-----------|
| `test_{scenario}` | {Expected outcome} |

**Acceptance Criteria:**
- [ ] All tests pass

#### PR Description

```markdown
{Same /pr-info template}
```

---

## Stacked PR Order

| PR | Ticket | Visual Test |
|----|--------|-------------|
| #1 | {PREFIX}-01 | {what reviewer clicks/sees} |
| #2 | {PREFIX}-02 | {what reviewer clicks/sees} |
| ... | ... | ... |

> {Note stacking dependencies — e.g. "PR #2 stacks on PR #1."}

---

## Revision History

| Version | Date | Author | Changes |
|---------|------|--------|---------|
| 1.0 | {YYYY-MM-DD} | {Author} | Initial kanban |
```

---

## Step 6: Output Summary

After writing the file, output:

```
## Kanban complete: {Feature Title}

- **File:** dev-docs/{path}/kanban.md
- **Ticket prefix:** {PREFIX}
- **Total tickets:** {N}

### Stacked PR order
| PR | Ticket | Visual Test |
|----|--------|-------------|
| #1 | {PREFIX}-01: {title} | {what reviewer sees} |
| ... | ... | ... |

### For the implementing AI
Hand over `dev-docs/{path}/kanban.md`. Each ticket is self-contained with all the context needed — including a ready-to-paste PR description. Start from `{PREFIX}-01` and work down the dependency graph.
```

---

## Rules

- **Every ticket = vertical slice + PR description.** Each ticket bundles backend + frontend into one visually testable unit, AND includes a complete PR description (using the `/pr-info` template) ready to paste into GitHub.
- **Every ticket must be visually testable.** The litmus test: *"What can a reviewer click/see after merging this PR?"* If the answer is "nothing visible", the ticket is sliced wrong.
- **No horizontal slices.** Never separate API from UI into different tickets. A controller endpoint + its Vue page = one ticket. If you find yourself writing "all controllers" or "all components" as one ticket — stop and re-split vertically.
- **Foundation goes into the first feature ticket.** Migrations, models, filters go into the first ticket that uses them (usually the list page). No standalone "DB + Model" tickets.
- **Intent is mandatory.** Never leave it empty or generic. "Add the controller" is not intent. "Enable admins to browse all sites with license data so they can identify which sites are using which products" is intent.
- **Embed code snippets.** Don't say "add a route" — show the exact route code.
- **PR description follows /pr-info format.** Every ticket must include a `#### PR Description` section with the full template: What/Why, Changes checklist, Summary bullets, Companion PR (if cross-repo), How to test (numbered steps), Test plan (checkboxes), Screenshots placeholder, Reviewer notes.
- **Success/fail criteria must be observable.** "It works" is not a criterion. "Navigate to Sites → see paginated list with 8 rows" is a criterion.
- **Effort estimates are required** — even rough ones.
- **The dependency graph must be accurate.** If ticket B navigates from a page built in ticket A, B must block on A.
- **Test ticket goes last.** Tests verify completed behavior.
- **Backward compatibility is not optional.** Every ticket that touches an API response, hook, DB column, option key, or public PHP method must include a "Backward Compatibility" section in its PR description. If a breaking change is unavoidable, it must be documented in the PRD and the migration must ship in the same PR as the change — never in a follow-up ticket.
