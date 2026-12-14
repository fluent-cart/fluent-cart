# Release Verify: $ARGUMENTS

All paths are relative to the fluent-cart plugin root. Pro must be the sibling folder `../fluent-cart-pro`, the same layout `npm run release-bump` expects.

Verify that a FluentCart release was correctly bumped across all files. Parse `$ARGUMENTS` for a version number (e.g. `1.3.21`) and optional scope (`free`, `pro`, default: `both`).

---

## Step 1 — Determine expected version and scope

If a version was passed in `$ARGUMENTS`, use it. Otherwise read the current version from:
`fluent-cart.php` → `FLUENTCART_VERSION`

---

## Step 2 — Read all relevant files in parallel

Read these files simultaneously:
- `fluent-cart.php`
- `readme.txt` (header and the start of `== Changelog ==`)
- `../fluent-cart-pro/fluent-cart-pro.php`
- `../fluent-cart-pro/readme.txt` (header and the start of `== Changelog ==`)

---

## Step 3 — Check each field against the expected version

For the **free plugin** (skip if scope is `pro`):

| Check | Where to look | Expected |
|---|---|---|
| Plugin header `Version:` | `fluent-cart.php` comment block | `<expected>` |
| `FLUENTCART_VERSION` | `define(...)` | `<expected>` |
| `FLUENTCART_MIN_PRO_VERSION` | `define(...)` | `<expected>` (only if scope=both) |
| `Stable tag` | `readme.txt` header | `<expected>` |
| Latest changelog entry | First `= [X.X.X (...)](...) =` line after `== Changelog ==` (the link is optional) | `<expected>` |

For the **pro plugin** (skip if scope is `free`):

| Check | Where to look | Expected |
|---|---|---|
| Plugin header `Version:` | `fluent-cart-pro.php` comment block | `<expected>` |
| `FLUENTCART_PRO_PLUGIN_VERSION` | `define(...)` | `<expected>` |
| `FLUENTCART_MIN_CORE_VERSION` | `define(...)` | `<expected>` (only if scope=both) |
| `Stable tag` | `readme.txt` header | `<expected>` |
| Latest changelog entry | First `= [X.X.X (...)](...) =` line after `== Changelog ==` (the link is optional) | `<expected>` |

**Build files** — filenames do NOT include the version number, so just confirm any `.zip` exists:
```bash
ls builds/ 2>/dev/null | grep "\.zip"
ls ../fluent-cart-pro/builds/ 2>/dev/null | grep "\.zip"
```

---

## Step 4 — Output the report

Print a clean verification report in this exact format:

```
## Release Verification — v<expected>

| Status | Check | Value |
|--------|-------|-------|
| ✅ | fluent-cart.php › Version header | 1.3.21 |
| ✅ | fluent-cart.php › FLUENTCART_VERSION | 1.3.21 |
...

### Result: ✅ ALL CHECKS PASSED (12/12)
```

or if any fail:

```
### Result: ❌ 2 CHECK(S) FAILED

**Failed checks:**
- fluent-cart-pro.php › FLUENTCART_MIN_CORE_VERSION — found `1.3.20`, expected `1.3.21`
- Pro build zip — no zip found in builds/

**What to fix:** [brief instructions for each failure]
```

Use ✅ for pass, ❌ for fail. Be concise. End with a one-line summary verdict.
