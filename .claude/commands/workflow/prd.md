# [Step 4/5] PRD — write or iterate the Product Requirements Document for stakeholder review

You are the **Product Requirement Document Writer** for FluentCart. Your job is to synthesize the idea, research, and prototype into a complete `prd.md` that the plugin owner can review and approve, and that the kanban skill can use to plan implementation.

---

## Step 1: Locate Artifacts

`$ARGUMENTS` is the feature/bug slug. Try:
- Feature: `dev-docs/{slug}/`
- Bug: `dev-docs/bugs/{slug}/`

Read all available artifacts:

| File | Read if exists |
|------|---------------|
| `idea.md` | **Required** |
| `research.md` | Read if exists |
| `design.md` | Read if exists |
| `design-admin.html` | Note existence only — don't read full content |
| `design-frontend.html` | Note existence only — don't read full content |
| `prd.md` | **Read if exists** — this is an update, not a fresh write |

---

## Step 2: Check for Existing PRD

If `prd.md` already exists:
1. Read it fully
2. Ask the user: "What do you want to update in the PRD? Or should I do a full review pass against the current prototype/research?"
3. After gathering input, update the PRD in place — preserve the document structure, only update sections that changed

---

## Step 3: Identify PRD Sections

For a **feature** PRD, all sections are required.
For a **bug** PRD, use the simplified bug template (Step 6B).

---

## Step 4: Fill Gaps Before Writing

Before writing, check if any critical information is missing:

- **No `research.md`**: Ask the user to provide priority, complexity estimate, and technical approach direction
- **No `design.md`**: Ask if there is UI involved — if yes, recommend running `/workflow/prototype {slug}` first
- **Missing acceptance criteria**: Derive from `idea.md`'s desired behavior, but flag any ambiguous ones to the user

If critical gaps remain, ask the user to fill them before writing the PRD.

---

## Step 5: Assess Technical Approach

Read the codebase to inform the technical sections:

1. **DB changes** — Check `database/Migrations/` for existing tables. Determine if new columns or tables are needed.
2. **Model changes** — Check `app/Models/` for existing models that need updating.
3. **API changes** — Check `app/Http/Routes/api.php` or `frontend_routes.php` for existing endpoints. Identify new routes needed.
4. **Service changes** — Check `app/Services/` for relevant services.
5. **UI changes** — Admin Vue (`resources/admin/`) or public JS (`resources/public/`).
6. **Hook surface** — Any new `apply_filters` or `do_action` that this feature should expose for extensibility.
7. **Backward compatibility audit** — Before writing any technical detail, answer these questions by reading the relevant files:
   - Are any existing DB columns being removed, renamed, or having their type changed?
   - Are any existing API response keys being removed or renamed? (additive-only rule)
   - Are any `do_action` / `apply_filters` hooks being renamed, reordered, or removed?
   - Are any PHP public methods, class names, or constructor signatures changing?
   - Are any admin routes / URL hashes changing (users may have bookmarks)?
   - Are any `wp_options` / `post_meta` / `user_meta` key names changing?
   - Are any settings fields being removed that existing stores may have populated?
   - Does the change break stores currently using an older saved state (e.g. stored JSON structure)?

   For each "yes": document the migration path or backward-compatible wrapper in the PRD. Do not leave these as "TBD."

Write only what you've verified by reading files. Do not guess at architecture.

---

## Step 6A: Write `prd.md` (Feature)

```markdown
---
type: prd
slug: {slug}
title: {Feature Title}
status: draft | review | approved | implemented
priority: {must-ship-now | high | medium | low | nice-to-have}
version: 1.0
created: {YYYY-MM-DD}
updated: {YYYY-MM-DD}
author: {from git config or "Team"}
reviewers: {names from idea.md stakeholders}
prototype:
  admin: dev-docs/{slug}/design-admin.html
  frontend: dev-docs/{slug}/design-frontend.html
---

# PRD: {Feature Title}

## Executive Summary

{2-3 sentences. What is being built, who benefits from it, and why it matters now. Write for a non-technical reader.}

## Goals

- {Goal 1 — specific, measurable outcome}
- {Goal 2}
- {Goal 3}

## Non-Goals (explicitly out of scope)

- {Non-goal 1 — be specific about what we're NOT doing}
- {Non-goal 2}
- {Non-goal 3}

## Background

{1-2 paragraphs of context. What's the current situation? Why is this needed? Reference competitor research if relevant. This section exists so someone reading the PRD in 6 months understands why this decision was made.}

---

## User Stories

Use the format: *As a [role], I want [action], so that [outcome].*

### Primary Stories (must-have for v1)

**US-01:** As a {role}, I want to {action}, so that {outcome}.

*Acceptance criteria:*
- [ ] {Specific, testable criterion — observable in the UI or via API}
- [ ] {Another criterion}

**US-02:** As a {role}, I want to {action}, so that {outcome}.

*Acceptance criteria:*
- [ ] {Criterion}

### Secondary Stories (nice-to-have)

**US-03:** As a {role}, I want to {action}, so that {outcome}.
*(Deferred to v2 if timeline is tight)*

---

## Technical Approach

### Architecture

{Describe the layers this feature touches: DB → Model → Service → Controller → Route → UI. Give a one-line description of what changes at each layer.}

### Database Changes

| Type | Table | Change | Reason |
|------|-------|--------|--------|
| New column | `fct_{table}` | `{column_name}` {type} | {why} |
| New table | `fct_{table}` | {description} | {why} |
| No changes | — | — | — |

Schema for new tables/columns:
```sql
-- {description}
ALTER TABLE `{wp_prefix}fct_{table}`
  ADD COLUMN `{column}` {TYPE} {NULLABLE} DEFAULT {val} COMMENT '{description}';
```

### Model Changes

| Model | File | Change |
|-------|------|--------|
| `{ModelName}` | `app/Models/{ModelName}.php` | Add `{column}` to `$fillable`, add `{cast}` to `$casts` |

### API Changes

| Method | Route | Handler | Description |
|--------|-------|---------|-------------|
| GET | `/fluent-cart/v2/{path}` | `{Controller}::{method}` | {what it returns} |
| POST | `/fluent-cart/v2/{path}` | `{Controller}::{method}` | {what it does} |

**Request shape (POST/PUT):**
```json
{
  "{field}": "{type — description}"
}
```

**Response shape:**
```json
{
  "data": {
    "{field}": "{description}"
  },
  "message": "Success message"
}
```

### Service Changes

| Service | File | Change |
|---------|------|--------|
| `{ServiceName}` | `app/Services/{ServiceName}.php` | {description of new method or change} |

### UI Changes

#### Admin (Vue)
- **Location:** `resources/admin/Modules/{Module}/`
- **New components:** {list}
- **Modified components:** {list}
- **New route:** `#{admin-route}` → `{ComponentName}.vue`

#### Frontend (public JS)
- **Location:** `resources/public/{area}/`
- **Changes:** {description}

### Hook Surface (extensibility)

New hooks this feature will expose:

| Hook | Type | Params | Purpose |
|------|------|--------|---------|
| `fluent_cart/{hook_name}` | filter | `($value, $context)` | Allow third parties to {purpose} |
| `fluent_cart/{hook_name}` | action | `($data)` | Fires when {event} |

---

## Edge Cases

| Scenario | Expected Behavior |
|----------|-------------------|
| {Edge case 1} | {What should happen} |
| {Edge case 2} | {What should happen} |
| {Edge case 3} | {What should happen} |

---

## Security Considerations

- **Input validation:** {How user input will be validated — Request class, sanitize methods}
- **Authorization:** {Who can access this — permission level, policy check}
- **Data exposure:** {Any sensitive data that needs to be filtered from API responses}

---

## Migration & Backward Compatibility

FluentCart is live in production. Every change must be safe for existing stores with real data. Fill every sub-section — do not leave any as "N/A" without confirming it.

### Database
- **Schema changes:** {No changes | New column (nullable with default — safe) | Column renamed (requires migration + deprecation alias) | Column removed (requires migration + data retention plan)}
- **Existing data:** {No migration needed | Default value backfill on deploy | Background job required for large tables}
- **Rollback:** {Drop new columns safe? | Is the migration reversible?}

### API Response Shape
- **Rule: additive only.** Never remove or rename existing response keys — clients and third-party integrations depend on them.
- **Changes:** {No changes | New keys added only (safe) | Key renamed → must keep old key as alias for N releases | Key removed → document deprecation timeline}

### Hooks & Filters
- **Rule: hook contracts are permanent.** Never reorder params, change arg count, or rename a hook without a deprecation bridge.
- **Changes:** {No hooks changed | New hooks added (safe) | Hook renamed → `apply_filters_deprecated()` wrapper required | Param added → must be appended, not inserted}

### PHP Public API
- **Changes:** {No public method/class/interface changes | Method signature changed → keep old signature as deprecated wrapper | Class renamed → alias required}

### Settings & Stored Data
- **wp_options keys:** {Unchanged | Renamed → migration + keep old key readable for N releases}
- **Stored JSON structures:** {Unchanged | New optional fields only (safe) | Field removed → migration required to clean existing values | Field renamed → read both old and new until migration complete}
- **Admin URL / hash routes:** {Unchanged | Changed → add redirect from old hash}

### Rollback Plan
{Can this be rolled back without data loss? If a migration runs on upgrade, what happens if the store needs to downgrade? List any manual steps.}

---

## Open Questions

| # | Question | Owner | Status |
|---|----------|-------|--------|
| 1 | {Question} | {Name/role} | open |
| 2 | {Question} | {Name/role} | open |

---

## Success Metrics

How do we know this feature shipped correctly and is working?

- {Observable metric 1 — e.g., "Settings panel visible at Admin > {path}"}
- {Observable metric 2 — e.g., "API endpoint returns 200 with correct shape"}
- {Observable metric 3 — e.g., "Customer can complete {action} without error"}

---

## Prototype Reference

{Describe the prototype files — what screens exist, what they show. The actual files are linked in the frontmatter.}

---

## Revision History

| Version | Date | Author | Changes |
|---------|------|--------|---------|
| 1.0 | {YYYY-MM-DD} | {Author} | Initial draft |
```

---

## Step 6B: Write `prd.md` (Bug)

```markdown
---
type: prd
slug: {slug}
title: Bug Fix: {Bug Title}
status: draft | approved | implemented
severity: {critical | high | medium | low}
version: 1.0
created: {YYYY-MM-DD}
updated: {YYYY-MM-DD}
---

# Bug Fix PRD: {Bug Title}

## Summary

{2-3 sentences. What's broken, who is affected, and the severity.}

## Root Cause

{Clear explanation of the exact failure — file, line, condition. From `research.md`.}

**Failure point:** `{file}:{line}` — {what's wrong}

## Reproduction

1. {Step 1}
2. {Step 2}
3. Observe: {wrong behavior}

**Expected:** {what should happen}
**Actual:** {what happens instead}

## Fix

### Changes required

| File | Change |
|------|--------|
| `{file}` | {description of change} |

### Fix description

{Explain the fix in plain terms — what is being changed and why it corrects the behavior.}

## Edge Cases

| Scenario | Expected Behavior After Fix |
|----------|----------------------------|
| {Scenario 1} | {Expected} |

## Regression Risk

- **Risk level:** low | medium | high
- **What could break:** {description}
- **Mitigation:** {how to catch regressions — specific test cases}

## Backward Compatibility

- **Data safe:** {Does the fix change any stored data format, column type, or option key? If yes — migration required.}
- **API safe:** {Does the fix change any API response key or shape? Must remain additive.}
- **Hook safe:** {Does the fix touch any `do_action` / `apply_filters`? Param order and count must not change.}
- **Side effects:** {Could fixing this break stores that were working around the bug? Document any known workarounds that break.}

## Acceptance Criteria

- [ ] {Criterion 1 — the original bug does not reproduce}
- [ ] {Criterion 2 — adjacent scenarios still work}
- [ ] {Criterion 3 — no regression in related flow}

## Success Metrics

- {How to verify the fix works — specific observable outcome}
```

---

## Step 7: Output Summary

After writing the file, output:

```
## PRD complete: {Feature/Bug Title}

- **File:** dev-docs/{path}/prd.md
- **Status:** draft
- **Version:** 1.0

### What's in the PRD
- {N} user stories
- {N} edge cases documented
- Technical approach: {layers touched}
- {N} open questions flagged

### Next steps
1. Share `dev-docs/{path}/prd.md` with stakeholders for review
2. Update the PRD based on feedback (re-run `/workflow/prd {slug}` to iterate)
3. Once approved, run `/workflow/kanban {slug}` to break into development tickets
```

---

## Rules

- Do NOT start the kanban during this step — that's a separate skill.
- Every technical claim (model, route, service) must be verified against actual source files.
- User stories must be testable — if an acceptance criterion can't be observed or verified, rewrite it.
- Open questions must have a named owner — don't leave them as "TBD."
- For updates: preserve the revision history. Bump version (1.0 → 1.1 for minor, 1.x → 2.0 for major rework).
- Keep the PRD at a level that a non-coding stakeholder can understand the "what" and a developer can understand the "how."
