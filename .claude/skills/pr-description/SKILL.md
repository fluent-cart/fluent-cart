---
name: pr-description
description: Generate a pull request description for the current branch under four headings — What does this PR do and why?, Changes, How to test, Anything the reviewer should know?. Plain text in ASD-STE100 Simplified Technical English, on topic, within a hard word budget.
user-invocable: true
argument-hint: [base-branch]
allowed-tools: Bash(git *), Bash(gh *), Read, Glob, Grep
---

# PR Description Generator

Write a description a reviewer can read in under a minute: what changed and why, how to see it work, and how risky it is to merge. Use the four headings below, always in this order. Length follows the PR, not the format.

Keep the text simple. A person who does not read the code must follow it. Describe behaviour and outcomes, not code: the diff already shows the code. All prose follows **ASD-STE100 Simplified Technical English** (step 5) and stays on the topic of this PR (step 6). A long description is not a thorough one; a reviewer skims long text and misses the risk.

## Steps

### 1. Base branch and user input

- Base = the argument if given, else `develop`.
- Anything the user said alongside the command wins over generated content (scope, summary, things to skip).

### 2. Gather context

```bash
git rev-parse --abbrev-ref HEAD
git log <base>...HEAD --pretty=format:"%h %s" --reverse
git diff <base>...HEAD --stat
git diff <base>...HEAD --no-color
```

Understand every commit and changed file. Check auto-memory for notes on this branch. Raise a note with the user only when it adds a *why* the diff can't show (root cause, rejected approach, merge order).

Decide whether the issue is browser-testable. If it is, work out the shortest reproduction: setup, exact page, triggering action. Get it from the branch, memory or the bug report, and ask the user if it isn't clear.

Collect the evidence you already have: test results before and after, values seen in the browser or via WP-CLI, query counts. If there is none, say so in the summary step. Don't invent it, and don't claim a check that wasn't run.

### 3. Show a short summary and wait

Show the title, a 1–2 sentence summary (already in plain STE), the Door and Blast Radius. Ask: **"Does this look right?"** Apply revisions, then write.

### 4. Write it

```markdown
## What does this PR do and why?
## Changes
## How to test
## Anything the reviewer should know?
```

No checkbox list, no extra headings.

#### `## What does this PR do and why?`

Two short paragraphs at most.

- **Open with what was wrong, concretely and where.** "The Retention Rate and Churn Rate charts on Reports → Subscriptions → Retention were blank." For a feature: what was missing and what the PR adds.
- **Then the cause, in plain words.** "The chart did not know when the page stopped loading, so it never drew." Not the variable, function or framework rule.
- **Two or more symptoms:** open with one line that names the problem, then one bullet per symptom with a bold lead-in, then the fix in two sentences.
  "MCP product numbers did not match the admin product report." → "**Refunds took too much off.** MCP subtracted the full refund, tax included, from revenue."
- Link the issue or task if one exists.

#### `## Changes`

A short bullet list of what is different for the store owner, the customer or the developer. One change per bullet.

- Say what the user sees or what the system does now: "The charts draw when the page finishes loading."
- Decisions and edge cases go here too, with a bold lead-in: "**No compare value:** the card shows "n/a"."
- At most 5 bullets. Group small related changes into one bullet.
- No class names, method names, file paths, hook signatures or code blocks.

#### `## How to test`

Numbered steps a person can follow in the store or admin, then what they should see.

1. Setup, only what is needed: the one setting, product type, gateway in test mode or theme that makes it happen.
2. Exact place: the menu path or URL (`/wp-admin/admin.php?page=fluent-cart#/reports/subscriptions`), the tab, the field.
3. The single action that triggers it: the click, the input value, the viewport width, dark mode.
4. What you see on `develop`, then what you see on this branch, with real values (counts, totals, labels), not "works now".

Keep it short: the fewest steps that show the change, real values (`ftp://example.com`, `€10.00 + €2.10 VAT`). Use a `| Case | Before | After |` table only for three or more cases.

When a browser cannot show the change (CLI, cron, back end with no UI output), give the shortest check a reviewer can run, for example one WP-CLI command and the expected result.

End with one test line: what the automated test covers and its result ("A new test covers an expired coupon. It fails before the fix and passes after: 2/2 passed."). If there is no test, write "No automated test:" and the reason in one clause. Add "Not tested: …" when it applies.

#### Screenshots: required for a visible change

A visible change needs before/after screenshots: admin UI, report numbers or charts, storefront, checkout, emails. Use the same page, the same data and the same date range. Only the branch differs.

Put them under Evidence as one row per view:

```markdown
**Screenshots:**

| Before (develop) | After (this branch) |
|---|---|
| <img alt="before: Sales report, Oct 10"> | <img alt="after: Sales report, Oct 10"> |
```

- The alt text names the view, so a reviewer can match the pair.
- If you cannot take them yourself, keep the table with `TODO: attach` cells. Tell the user which views to capture. Never drop the section for a visible change.
- When editing an existing body (`gh pr edit`), read it first (`gh pr view N --json body`). Keep every `<img>` and `![]` exactly as it is, and only group them into the table. Never remove an image.
- If there is no visible change (backend-only, refactor, tests), leave the section out.

#### `## Anything the reviewer should know?`

Always the two risk lines, each with one or two sentences:

```markdown
**Door:** two-way. The change is front end only. A revert brings back the Comparison card.

**Blast Radius:** cosmetic. When Compare is on, the Revenue report has one card less and the Breakdown has two more columns. The API and the export do not change.
```

- **Door:** `two-way` if a revert fully undoes the PR. `one-way` if a revert leaves something behind: a database change, rewritten stored data, a changed stored format, emails or webhooks already sent, a public hook or API removed that third parties may now use. For one-way, say exactly what stays after a revert.
- **Blast Radius:** a short tag, then who and what changes. Common tags: `cosmetic`, `visual`, `strings`, `dev-only`, `tests`, `contained`, `small`, or the area itself (`reports-pages`, `checkout`, `refunds`, `subscriptions`). Name the pages, stores or flows affected, and what does not change. Mention extra queries or runtime cost if any.

Then, only when they exist, one line each:

- Merge order ("Merge #3249 first."), a free + pro pair, a red gate on base that is not from this PR, a manual step after merge.
- Real issues seen nearby and left out on purpose: "Seen, not changed: …".

### 5. Language: ASD-STE100 Simplified Technical English

Write all prose in STE. A reviewer who reads English as a second language must understand each sentence on the first read. UI labels, menu paths, URLs and command output stay as they are; STE allows technical names.

- **Sentence length:** at most 20 words in a test step, at most 25 words in other text. Split a longer sentence.
- **One idea per sentence, one action per step.** Exception: two actions that occur at the same time.
- **Paragraphs:** one topic, at most 4 sentences.
- **Active voice.** "The store skips the order", not "The order is skipped". Use the passive only when the actor is unknown or not important.
- **Simple tenses:** present, simple past, simple future. Do not use an `-ing` form as the verb ("is failing" → "fails", "was causing" → "caused"). No "would have", "could be being".
- **Steps are commands.** "Open Reports → Subscriptions." Put a condition first: "If the store uses manual tax, set the rate to 10%."
- **One word, one meaning.** Choose one term and keep it for the full text: "order", not "order", "purchase" and "transaction". Use the term the UI shows.
- **Simple words.** "use" not "utilize", "start" not "initiate", "fix" not "remediate", "show" not "surface", "because" not "due to the fact that", "about" not "with regard to".
- **Everyday verbs for what numbers do:** "took too much off", "went below zero", "did not show". Not "subtracted the aggregate" or "was excluded from the result set".
- **No idioms or vague phrasal verbs:** not "under the hood", "out of the box", "kick off", "gave way to", "silently". Say what occurs: "shows no error".
- **Noun clusters:** at most 3 nouns in a row. "subscription renewal reminder email setting" → "the setting for renewal reminder emails".
- **Keep the articles.** Do not drop "the", "a" or "is" to save space. STE is short because the content is short, not because the grammar is cut.
- **No contractions:** "does not", not "doesn't".
- **Use a vertical list** for three or more items or conditions, not one long sentence.

### 6. Stay on topic, keep it reviewable

- **Each sentence answers one question:** what was wrong, why, what changed, how to check it, or what can break. Delete a sentence that answers none of them.
- **Cut:** the story of the investigation, approaches you tried (one sentence only if a rejected approach prevents a reviewer question), the restated title, a closing summary, praise words ("robust", "comprehensive", "seamless"), a list of files, test boilerplate.
- **No code-level detail:** no class, method, function, variable or file names, no hook signatures, no diff or code blocks. Explain what the code does for the user instead.
- **Say each fact once.** Do not repeat "What does this PR do" in Changes or How to test.
- Concrete over abstract: name the page, the value, the store setup.
- **Hard word budget** for prose (tables not counted): small fix ≤ 150 words, typical fix or feature ≤ 300, large or cross-area PR ≤ 450. If the content does not fit, the PR is probably too large. Tell the user and suggest a split. Do not write more.
- **Always exclude** `config/app.php`, `.claude/**`, `dev-docs/**` and `vendor/composer/autoload_*.php`.
- **`#N` only for a real PR or issue** (verify with `gh pr view N`). GitHub links every `#123`, so write review findings and steps as plain words: "finding 8", "step 2".

### 7. Proofread and save

- Fix spelling, wrong words, spacing and heading capitalisation.
- Grep the draft for `#[0-9]` and confirm each hit is a real PR or issue.
- Check every claim in How to test was actually observed or run.
- **Plain-text pass:** find any class, method, file or variable name and rewrite the sentence in user terms.
- **STE pass**, sentence by sentence: count the words; find passive voice, `-ing` verbs, contractions, idioms, noun clusters of 4+ and a second term for the same thing. Rewrite each hit.
- **Topic pass:** for each sentence, name which of the five questions it answers. Delete it if you cannot.
- Count the prose words against the budget. Cut repeated points and background first.

Write to `/tmp/pr-description.md` and output: `PR description saved to [/tmp/pr-description.md](/tmp/pr-description.md)`. Output raw markdown. When it goes into `gh pr create` or `gh pr edit`, end the body with the Claude Code attribution line.

## Example (small fix)

~~~markdown
## What does this PR do and why?

The Retention Rate and Churn Rate charts on Reports → Subscriptions → Retention were blank. The toolbar and the empty card showed, but the chart did not draw.

The chart did not know when the page stopped loading. Thus it never started to draw.

## Changes

- The two charts now draw when the page finishes loading.
- A filter change draws the charts again, as before.

## How to test

1. Make sure that the store has at least one active subscription.
2. Open FluentCart → Reports → Subscriptions → Retention. Keep the default range.
3. On `develop`, the two cards show the toolbar but no chart.
4. On this branch, both charts show their two lines.
5. Change the date range. Both charts draw again.

No automated test: the test setup cannot show these charts.

## Anything the reviewer should know?

**Door:** two-way. This is a two-line change. A revert brings back the blank charts.

**Blast Radius:** reports-pages. Only the Retention page changes.
~~~
