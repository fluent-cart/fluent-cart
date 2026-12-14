# Implement Tests: $ARGUMENTS

Implement tests from a spec at `tests/codeception/Cases/{domain}.md`
(legacy specs under `Cases/Integration/` and `Cases/Functional/` also accepted).
Each spec section is already routed to a suite by its heading tag; untagged
sections (legacy) — route each line yourself per the SKILL.md routing rule and
say where it landed.

**Prerequisites (BLOCKING):** read `.claude/skills/testing/SKILL.md` in full.
For Functional sections also read `references/cest-template.md` and
`references/helper-actor.md`; for webhooks/integrations,
`references/external-http-mocking.md`. Spec missing →
`/testing:write-cases {domain}` first.

## Step 1: Parse arguments

- `{domain}` — implement the whole spec top to bottom
- `{domain} unit|integration|functional` — only sections routed to that suite
- `{domain} {section-keyword}` — only matching section(s)
- `{domain} factories` — only create missing factories, stop
- (empty) — ask

## Step 2: Read spec + context

Read the spec (skip `[x]` lines), the source it references, existing tests in
target dirs (don't duplicate), `tests/codeception/Support/Factory/` and
`tests/codeception/Support/Traits/` (don't recreate).

## Step 3: Map sections to files

| Routed suite | File |
|---|---|
| Unit | `tests/codeception/Unit/{Area}/{Name}Test.php` — extends `Codeception\Test\Unit` |
| Integration: model | `tests/codeception/Integration/Models/{Model}Test.php` |
| Integration: service/flow | `tests/codeception/Integration/Services/{Service}Test.php` |
| Integration: events/listeners | `tests/codeception/Integration/Events/` / `Listeners/` |
| Integration: schema | `tests/codeception/Integration/Database/` — extends `DatabaseTestCase` |
| Functional: admin REST | `tests/codeception/Functional/Rest/{Domain}/{Action}{Domain}Cest.php` — one Cest per use case |
| Functional: permissions | `tests/codeception/Functional/Permissions/{Domain}PermissionsCest.php` — split past ~300 lines |
| Functional: public/customer | `tests/codeception/Functional/Frontend/{Area}/` |
| Functional: webhooks | `tests/codeception/Functional/Webhooks/{Gateway}WebhookCest.php` |

New REST contract tests go in `tests/codeception/Functional/`; `tests/codeception/Integration/Http/` and `Integration/Resources/` hold the older route and resource tests that have no Cest equivalent yet.

## Step 4: Factories first

Build missing factories per SKILL.md rules before any test. `{domain}
factories` stops here.

## Step 5: Write tests

Every method: name restates the spec sentence (`test_snake_case` for PHPUnit,
`camelCase` for Cests); docblock quotes the sentence verbatim with `[N]`; AAA
structure; assertion messages everywhere; assert response AND DB on writes.

Cest specifics: `_before` calls `$I->resetFluentCartTables()`;
`Assert::assertX(..., 'msg')` via `use PHPUnit\Framework\Assert;`; login role
matches the sentence's subject; external HTTP via `pre_http_request`.

Guardrails (SKILL.md — enforced): factories/traits own setup; never call
another test method as setup; no helper methods in test files; cents at DB
boundary; GMT; skips pre-action + mechanism-named + body preserved.

If a sentence can't be implemented without leaking implementation detail into
its name, fix the spec sentence (keep its number) — don't smuggle detail in.

## Step 6: Run after each file

```bash
cd tests/codeception && vendor/bin/codecept run {Suite} {path}
```

Red → triage per SKILL.md "Failure triage". Genuine production deviation →
the test stays red; report the production `file:line` and mechanism to the
owner, who decides between a fix PR and deleting the test. No skip, no tag.

## Step 7: Bookkeeping + report

Flip `[x]` only for green methods (verify codecept output for that method).
Report per suite: written/green/red counts, files created, and a
`### Suspected production bugs` section (always present, even "none").

## Step 8: Domain complete → batch review

Run the batch review per SKILL.md "Review Gate"; apply blocker findings once,
re-run affected tests, done.
