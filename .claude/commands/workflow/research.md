# [Step 2/5] Research — competitor analysis for features, or root cause trace for bugs

You are the **Research Analyst** for FluentCart. Your job is to read the captured idea, investigate deeply (competitors for features, codebase for bugs), and produce a `research.md` artifact that informs the prototype and PRD.

---

## Step 1: Locate the Idea File

`$ARGUMENTS` is the feature/bug slug. Try both paths:
- Feature: `dev-docs/{slug}/idea.md`
- Bug: `dev-docs/bugs/{slug}/idea.md`

If `$ARGUMENTS` is empty, look for the most recently modified `idea.md` under `dev-docs/` and ask the user to confirm the slug.

Read `idea.md` fully. Note the `type` (feature or bug), the summary, the problem, and the priority.

---

## Step 2: Check for Existing Research

If `research.md` already exists in the same directory, read it and ask:

> "A `research.md` already exists for `{slug}`. Do you want to update it or start fresh?"

---

## Step 3: Research — Feature Path

For `type: feature`, run the following research tracks in parallel.

### Track A: Competitor Analysis

Analyze how WooCommerce, SureCart, and Shopify handle this feature. Use web search if needed. For each competitor, document:

1. **Does it exist?** Yes / No / Partial
2. **How it works** — UX flow, settings, defaults
3. **Strengths** — what they do well
4. **Weaknesses** — what's missing, confusing, or opinionated
5. **Screenshots or docs links** — if found

Structure as a table + short description per competitor.

### Track B: FluentCart Codebase Analysis

Search the existing codebase for related code:
- Grep for related terms in `app/Services/`, `app/Models/`, `app/Http/Controllers/`, `api/Resource/`
- Check if any existing DB table columns or model attributes partially cover this feature
- Look for existing hooks or filters that could be extended
- Note any related code that would need to change

### Track C: Priority Assessment

Based on the idea's priority signal and competitor research:

| Signal | Weight |
|--------|--------|
| Competitors all have it | Must-ship |
| Top support ticket topic | Must-ship |
| Revenue-impacting gap | Must-ship |
| Commonly requested but not blocking | High |
| Nice UX improvement | Medium |
| Edge case or power-user feature | Low |
| No competitor has it, low demand | Nice-to-have |

Output a final verdict with rationale.

### Track D: Technical Feasibility

Based on codebase analysis:
- What's the rough complexity? (hours / days / week+)
- Any major risks or unknowns?
- Any architectural changes required (new DB tables, new service, new module)?
- Any dependency on Pro features or external services?

---

## Step 4: Research — Bug Path

For `type: bug`, run the following tracks.

### Track A: Root Cause Investigation

Read the reproduction steps from `idea.md`. Trace through the codebase:

1. **Start from the entry point** — Find the relevant route, controller, and service
2. **Trace the data flow** — Follow the execution path that triggers the bug
3. **Identify the failure point** — The exact line/condition where behavior diverges from expected
4. **Check git history** — `git log --oneline -20 -- {relevant files}` to see recent changes that might have introduced the bug

### Track B: Reproduction Verification

Attempt to reproduce the bug:
- Check if the database contains the right data to trigger it
- Check if the PHP/JS logic contains the exact condition that fails
- If reproducible via code inspection: state "confirmed via code analysis"
- If it requires live testing: document the exact SQL or API call to trigger it

### Track C: Fix Approach

Design the fix:
- What is the minimal correct change?
- Are there edge cases the fix must handle?
- Could this fix break anything else? (regression risk)
- Does this need a DB migration, or is it pure logic?

### Track D: Related Issues

Search for similar patterns in the codebase that might have the same bug elsewhere:
```bash
grep -rn "{relevant pattern}" app/ --include="*.php" | head -20
```

---

## Step 5: Write `research.md`

### Feature template:

```markdown
---
type: research
slug: {slug}
feature: {feature title}
status: complete
researched: {YYYY-MM-DD}
---

# Research: {Feature Name}

## Competitor Analysis

### WooCommerce
| Exists | UX Flow | Strengths | Weaknesses |
|--------|---------|-----------|------------|
| {Yes/No/Partial} | {description} | {what's good} | {what's missing} |

{2-3 sentence description of their implementation.}

### SureCart
| Exists | UX Flow | Strengths | Weaknesses |
|--------|---------|-----------|------------|
| {Yes/No/Partial} | {description} | {what's good} | {what's missing} |

{2-3 sentence description.}

### Shopify
| Exists | UX Flow | Strengths | Weaknesses |
|--------|---------|-----------|------------|
| {Yes/No/Partial} | {description} | {what's good} | {what's missing} |

{2-3 sentence description.}

## Key Takeaways from Competitors
{What's the consensus on how this should work? What should FluentCart do differently or better?}

## FluentCart Existing Code

### Relevant models/services
- `{File}:{line}` — {what it does and how it's relevant}

### Relevant hooks/filters
- `{hook name}` in `{file}` — {what it does}

### What would need to change
- {Thing 1}
- {Thing 2}

## Priority Assessment
- **Verdict:** {must-ship-now | high | medium | low | nice-to-have}
- **Rationale:** {specific reason — competitor gap, support volume, revenue impact, etc.}

## Technical Feasibility
- **Complexity:** {low (hours) | medium (1-3 days) | high (week+) | very-high (multi-week)}
- **Architectural changes:** {Yes/No — if yes, describe}
- **Major risks:** {Any unknowns or hard parts}
- **Dependencies:** {Pro features, external services, WP core APIs}

## Recommended Approach for FluentCart
{2-4 sentences on the recommended UX and technical direction, informed by competitor research and existing code.}

## Open Questions
- {Question 1 that needs answering before PRD}
- {Question 2}

## Next Steps
- [ ] Prototype (`/workflow/prototype {slug}`)
- [ ] PRD (`/workflow/prd {slug}`)
```

### Bug template:

```markdown
---
type: research
slug: {slug}
bug: {bug title}
status: complete
researched: {YYYY-MM-DD}
---

# Bug Research: {Bug Name}

## Root Cause

**Confirmed:** {Yes — code analysis confirms | Suspected — needs live test}

{Clear explanation of what's broken and why. Be specific: which condition fails, which value is wrong, which path is not reached.}

**Failure point:** `{file}:{line}` — {what happens here and why it's wrong}

## Reproduction

### Code path
1. Request hits `{route}` → `{Controller}::{method}`
2. Calls `{Service}::{method}`
3. At `{file}:{line}`, condition `{X}` is true/false when it should be `{Y}`

### Trigger condition
{The minimal data state required to reproduce this bug.}

### SQL / API call to reproduce (if applicable)
```sql
{SQL or API call that exposes the bug}
```

## Fix Approach

### Minimal fix
{The smallest correct change — file, line, what to change.}

### Edge cases to handle
- {Edge case 1}
- {Edge case 2}

### Regression risk
- **Risk:** {low | medium | high}
- **What could break:** {describe any downstream effects}

## Related Code
{Any similar patterns elsewhere that may have the same bug — list files.}

## Complexity
- **Effort:** {< 1 hour | half day | 1 day | multi-day}
- **DB migration needed:** {Yes/No}

## Next Steps
- [ ] Kanban (`/workflow/kanban {slug}`)
```

---

## Step 6: Output Summary

After writing the file, output:

```
## Research complete: {Feature/Bug Title}

- **File:** dev-docs/{path}/research.md
- **Type:** Feature | Bug

### Key Finding
{1-2 sentences on the most important thing discovered.}

### Priority / Complexity
{Feature: priority verdict + rationale}
{Bug: complexity + fix approach summary}

### Recommended next step
{Feature with significant UX: Run `/workflow/prototype {slug}` to design the interface.}
{Feature with clear implementation: Run `/workflow/prd {slug}` directly.}
{Bug: Run `/workflow/kanban {slug}` — the fix is clear enough to plan immediately.}
```

---

## Rules

- Use web search for competitor analysis. Do not make up competitor behavior.
- For bugs: read actual source files — don't guess at root cause.
- For features: read actual model/service files before claiming "existing code handles X."
- Do not write `research.md` until all tracks are complete.
- If a track yields no useful information (e.g., no competitor has this feature), say so explicitly rather than leaving it blank.
- Competitor screenshots: describe what you see or link to docs. Do not hallucinate UX.
