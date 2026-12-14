# Browser parity verification

Use the target addon's browser-testing workflow plus the parity matrix. Reuse equivalent scenarios across Gutenberg and each target; adapt interaction steps to the builder UI. A build or PHP render check alone does not finish this workflow.

## Prepare comparable fixtures

- Discover available browser automation, the local site URL, active builder/version, relevant feature gates, authenticated session, and existing designated test pages. Reuse session context and read-only environment discovery before asking for missing information. Do not embed passwords in the skill or evidence.
- Verify Gutenberg and target pages use the same product, data, settings, theme conditions, and viewport dimensions. Capture a fresh source baseline or use existing evidence only when its code revision and fixtures still match.
- Use designated local test pages and disposable fixtures. Do not overwrite customer content or change production templates/theme activation as incidental test setup. Create local fixtures within existing task authorization; obtain missing authorization only when actually required. If builders need incompatible active themes, use established isolated environments or resolve the environment prerequisite.
- Save artifacts in a new per-run subdirectory of the repository's established browser artifact location, commonly `.playwright-mcp/`. Keep earlier evidence. Record URLs/page IDs, versions or revisions, fixture identifiers, and viewport sizes without credentials.
- Confirm the code being served before trusting a live result. WordPress loads activated plugins from the configured installation, even when `wp eval-file` runs a test located in another git worktree. Check a relevant class with `ReflectionClass::getFileName()`, the active plugin paths, and the served asset manifest. Use an isolated test install or an already-authorized live checkout arrangement; do not overwrite a dirty checkout to make a worktree live. Static worktree checks alone cannot verify its runtime behavior.
- Save the exact content, builder post meta, and options touched by a test, not only `post_content` (builders may store the layout elsewhere). Prefer disposable copies. Restore only changes owned by the test; detect intervening edits before restoration and never overwrite another session's work. Derive database prefixes and storage from the installation instead of using hardcoded `wp_posts` SQL.

## Available browser helpers

Use existing browser automation when available. For reproducible page assertions, the merged [verify-page.mjs](../scripts/verify-page.mjs) accepts a JSON spec; [browser-helpers.md](browser-helpers.md) documents setup, authentication, and limitations. These scripts supplement actual UI interaction, not replace it.

Bricks and Elementor previews run in builder iframes; identify the correct frame before querying. For Divi Theme Builder templates, open the template through its edit action and use the app-window canvas; do not assume appending `et_fb=1` to any post boots that context. Test the current builder's actual navigation instead of treating historical URLs as universal.

## Exercise the full contract

1. **Discovery and insertion:** Find each requested widget/module/element in the builder, insert it, and verify its defaults and preview. Cover the family's children and standalone components, not just its container.
2. **Content controls:** Exercise every matrix control with a non-default value and reset it. Check both sides of toggles, conditional panels, relevant numeric boundaries, and explicit false/zero/empty values. Verify observable output and saved behavior, not just control presence.
3. **Design controls:** Expand every design section. Change each mapped control to a visible value, verify the intended descendant changes, and reset it. Cover native controls satisfying matrix rows as well as custom ones. Check relevant normal/hover/focus states and component-specific styles. Use DOM/computed-style assertions when screenshots cannot establish the effect.
4. **Persistence:** Save the configured test page, reload the editor, then load its actual frontend outside the editor. Confirm settings, appearance, and interactions survive. Browser automation may use native builder APIs to set up fixtures, but do not bypass the UI for the controls whose usability is being tested.
5. **Responsive parity:** Compare the same desktop, tablet, and mobile widths, plus relevant custom breakpoints. Exercise responsive overrides and fallback/reset behavior. Check wrapping, overflow, spacing, alignment, and interaction targets. Do not assume builders share breakpoint thresholds.
6. **Context and composition:** Test explicit product selection and inherited/current product context where supported, nested and standalone variants, layout/preset transitions, and multiple instances with different settings. Verify one instance's styles, product context, or listeners do not leak into another. For native children, exercise insertion, reorder/remove/duplicate where supported, and persistence of child settings. For sidebar adaptations, exercise every child-part toggle, content/design section, and ordering/repeater control; verify hidden parts do not leave unintended spacing or active interactions. Record editing-structure differences separately from visual/behavioral parity.
7. **Runtime states:** Exercise applicable empty/loading/error states and feature/role gates. Check keyboard operation and focus for changed interactive controls. Repeat editing/re-rendering to catch lost handlers or duplicate listeners. Inspect console errors, failed requests, and missing/stale assets.

For Product Reviews, derive scenarios from the source matrix: populated/empty reviews, visibility toggles, filters and pagination, relevant view modes, summary/list agreement, form validation and authorized test submission, and button/form relationships. Cover logged-out and logged-in behavior when the source distinguishes them. Use disposable review data for mutation scenarios.

Use the rating, Pro/free, store-setting, and CSS boundaries in [fluentcart-contracts.md](fluentcart-contracts.md) when they apply. Inspect real saved builder values before programmatically creating fixtures; guessed nested control shapes can silently do nothing. Establish that the target addon's wrapper and assets are present so a core-rendered Gutenberg section cannot be mistaken for the new builder implementation.

## Evidence and completion

- Link each matrix row to its test result; rows may share a browser scenario. Preserve captures of defaults, expanded panels, representative changed designs, responsive views, and saved frontend output, supported by assertions/results for the remaining controls.
- Compare the rendered component at equal settings and dimensions; editor chrome need not match. Explain deviations that come from builder capabilities or global styles. Do not label an unexplained mismatch as parity.
- Fix failures and repeat affected scenarios plus any shared behavior touched by the fix. Record pass, fail, or blocked accurately; never mark an unrun check passed.
- An automated PR reviewer can repeat a finding. Identical wording alone does not establish that it is stale. Verify the current PR commit and reproduce the reported behavior or run a targeted regression check. Treat the finding as resolved only when that evidence demonstrates the fix; otherwise keep it open or record the verification gap. Summarize the evidence to the user, and post a PR reply only when the task authorizes that external communication.
- If browser tooling, authentication, an active builder, or fixtures are unavailable, continue independent source/build work and report what is needed. Leave browser verification pending until it actually runs. Do not replace it with a checklist for the user and claim the builder complete.
