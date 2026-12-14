# Run Tests: $ARGUMENTS

Run the FluentCart test suites and report results. All commands from
`tests/codeception/`.

## Map arguments to commands

- (empty) — `vendor/bin/codecept run Unit && vendor/bin/codecept run Integration`
- `unit` / `functional` — run that suite (`run Unit`, `run Functional`)
- `{dir}` — `run Integration tests/codeception/Integration/{Dir}/` (Models, Services, Events, …)
- `{file}` — `run Integration tests/codeception/Integration/{path}/{File}Test.php`
- `{file}:{method}` — single method
- `--filter {pattern}` — `run Integration --filter "{pattern}"`

Suite names are case-sensitive (`Integration`, not `integration`).

## Report

All green: counts, assertions, time, skipped count.

Failures: per failure — `Class::method`, expected vs actual, `file:line`, then a
short diagnosis (test bug vs suspected production bug — triage per
`.claude/skills/testing/SKILL.md` "Failure Triage").

Skips: if the run reports skipped tests, list counts by reason category. Flag
any reason that violates the skip policy (vague, "covered by manual QA",
post-action) — those are debt, not noise.

If asked to fix failures: fix test bugs directly; for suspected production bugs
follow "Failure triage" in the testing SKILL.md — never auto-fix production
code from a test failure.
