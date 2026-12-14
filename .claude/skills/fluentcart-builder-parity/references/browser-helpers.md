# Browser verification helpers

These helpers live in this skill's `scripts/` folder; paths below are relative to the FluentCart core root. Use them only for the current authorized test environment; the workflow still requires editor interaction and frontend verification against the matrix.

## Authentication

Prefer an existing authenticated browser session or normal login. If WP-CLI access and local test-user authentication are already authorized, use:

```bash
bash .claude/skills/fluentcart-builder-parity/scripts/wp-auth-cookie.sh TEST_USER /path/to/wordpress /private/tmp/parity-cookies.json
```

Provide the exact existing user, WordPress root, and a new output path. The helper creates a four-hour WordPress session and a permission-restricted JSON cookie file, including the appropriate HTTP/HTTPS auth cookie and WordPress cookie paths. It does not change the user's roles, fall back to an administrator, or print cookies to the conversation. Do not commit or attach the cookie file; treat it as a login credential. A failed run can leave an empty output file; use a new path for retry. For unusual cross-domain installations use normal login instead.

Generating a cookie does not prove browser authentication. Verify the expected account/editor screen after navigation. For permission-sensitive behavior, use the appropriate test role rather than always testing as administrator.

## Computed-style and markup assertions

Run with an existing Playwright installation; the helper tries the current working directory and known local installations. `PLAYWRIGHT_DIR` may point to a `node_modules` directory containing `playwright`; `CHROME_PATH` may point to a compatible browser executable. Otherwise it checks cached macOS Chromium builds or uses Playwright's default executable. Do not install dependencies implicitly just because a launcher suggests it.

```bash
node .claude/skills/fluentcart-builder-parity/scripts/verify-page.mjs /private/tmp/parity-run/spec.json
```

Example spec (replace URL and wrapper with the actual tested instance):

```json
{
  "url": "http://wordpress.test/designated-test-page/",
  "cookies": "../parity-cookies.json",
  "viewport": { "width": 1400, "height": 1000 },
  "waitFor": "#tested-rating",
  "scope": "#tested-rating",
  "screenshot": "rating.png",
  "checks": [
    { "selector": ".fct-product-card-stars", "property": "column-gap", "expect": "40px" },
    { "selector": ".fct-star-half", "count": 1 },
    { "classesInHtml": ["fct-star-half-empty", "fct-star-half-fill"] }
  ]
}
```

- File paths resolve relative to the spec. Omit `cookies` for logged-out checks. `frame` optionally selects an iframe by URL substring; verify it identifies the intended canvas.
- `scope` must match exactly one element. Queries include that root and its descendants. Computed-style assertions use the first matching element, so use a precise selector for the part/instance being checked; counts cover all matches in scope.
- At least one assertion is required. Each check must use exactly one shape: `classesInHtml` (a nonempty array of class tokens), `selector` + `count` (a nonnegative integer), or `selector` + `property` + `expect` (an explicit expected string). Mixed types and extra fields are rejected; split multiple assertions into separate checks. `classesInHtml` checks real DOM class membership, not incidental text in an HTML attribute.
- A non-success navigation status, failed assertion, page exception, or console error fails the run. Cookies and successful navigation alone are not login assertions; include an expected authenticated-screen selector for editor checks.
- The helper waits for page load and optional `waitFor`; choose a readiness selector representing the settled state. It does not exercise controls, hover/focus states, wait for every possible async interaction, or fully audit network traffic. Use normal browser automation for those cases and inspect failed requests there.
- Screenshots are evidence to inspect, not automatic visual-difference assertions. A pass verifies only the supplied assertions in that run. Record editor versus frontend coverage accurately.

Assertion-schema regression checks run without a browser or WordPress:

```bash
node --test .claude/skills/fluentcart-builder-parity/scripts/verify-page.test.mjs
```
