# Lessons

The skill's memory. Every run that teaches something adds an entry; SKILL.md's "Learn from
every run" says when, and "How to learn" below says how. This is the only file allowed to carry dates.

## How to learn

For each lesson from a run:
1. **Record it** in the Inbox below: date, source,
   what happened, proposed rule, enforcing test.
2. **Absorb it** when it's confirmed: a reviewer blocked on it, it caused a real bug, or the user
   decided it.
   - Write or fix the rule in the right file: a SKILL.md workflow step, or a reference file.
   - Add the test that enforces it to the templates list in `audit-rules.md`.
   - Move the entry from the inbox to the Absorbed table.
3. **Generalise.** Write the rule for the next module, not this one. Use placeholders, and keep
   the specific case only as the example. Explain why each rule exists: a reason transfers to
   cases no rule names.
   - **Repeated work becomes a script.** If a run wrote a helper again (a harvest, a check, a
     build probe), bundle it in `scripts/` and point the step at it.
   - **Real prompts become evals.** Add the task that exposed the gap to `evals/evals.json`, with
     its expected output. If the skill should have triggered and didn't (or triggered wrongly),
     add the query to `evals/trigger-evals.json`.
4. **Prune.** Delete rules that no longer apply, fix ones that proved wrong, and merge
   duplicates. Stale inventory rows get updated or removed.
5. **Validate:** `node .claude/skills/fluentcart-admin-extension/scripts/validate-skill.mjs` must
   pass. It enforces line budgets, links, frontmatter, template syntax, eval files, and no dates
   outside lessons.md. Over budget means consolidate; raising the limit would undo the
   progressive disclosure that keeps this skill cheap to load.
   - After a large rewrite, or once several lessons are absorbed, re-run `evals/evals.json`
     through Anthropic's `skill-creator` loop. After trigger misses, run its description
     optimizer on `evals/trigger-evals.json`.
6. **Commit** the skill change on its own `docs/…` branch and tell the user. Ask before pushing.

## Inbox (not yet absorbed into a rule)

Format: `- YYYY-MM-DD · source · what happened → proposed rule (file) · test that would enforce it`

- 2026-11-30 · workflow A, S3-compatible providers (Pro) · one Vue screen serves many runtime slugs
  (storage_s3c_<id>_settings), so the entry builds the names from `window.fluentCartAdminApp.storage_driver_routes`;
  it reads the global, not `AppConfig`, because Pro's bundle-test loader stubs `@fluent-cart/ui` only for
  licensing/reports, so an entry import of it fails under node → note in addon-guide.md "Entry": entries read page
  config from the window global · Pro `storage-module-bundle.test.mjs` (one screen per s3c route).
- 2026-11-26 · checkout fields C1 (core slot rename card_title → card_settings) · free↔Pro slot names
  pinned in Pro's bundle test had to change with the core page in the same pair of commits; `fct-input`
  puts `data-*` on the inner `<input>` and `fct-choice` drops them, so browser selectors guessed wrong; Pro
  `npm run test:js` passes a glob that Node 20 `--test` cannot expand (run the files explicitly or use Node 22)
  → note in verify.md: select `input[data-x]`, and the Node version for Pro JS tests · none yet.
- 2026-11-26 · checkout fields C2 (core's condition builder exported as `ConditionBuilder`) · core scopes its Tailwind
  utilities under `#fct_admin_app_wrapper`, so a core component rendered in an add-on dialog with `append-to-body`
  lost every `w-*`/`px-*` class (operator column collapsed to one letter); core's modal CSS also pins `.el-dialog` at
  560px, so the `width` prop did nothing → before exporting a core component for add-ons, check which utility classes
  it relies on and whether add-ons render it outside the wrapper (architecture.md, export rules) · a bundle test that
  flags Tailwind utility classes in exported components' templates.
- 2026-11-26 · same run · a new `@fluent-cart/ui` name breaks a plugin chunk at load on an older core → import it from
  a one-line lazy file (`export {Name as default} from "@fluent-cart/ui"`) loaded with `defineAsyncComponent`, and
  show the feature only when PHP detects the core feature; the rest of the module keeps working (old-pro-compat.md /
  addon-guide.md "Old core") · Pro bundle test still checks the name, since the import stays static.
- 2026-11-26 · same run · Integration tests committed from a worktree asserted the worktree folder name
  (`zz-fc-cond-*`) and failed in the main checkout → assert the class file is under `dirname(__DIR__, N)` instead
  (verify.md) · none.
- 2026-11-25 · workflow A, checkout fields builder inside core's cards (Pro) · core had no seam for "one page
  Save saves the add-on's part too"; we added the JS filter `fluent_cart_checkout_fields_save` (tasks: promises
  that reject with `{message}`, awaited before core's own save, success only when all resolve), registered by a
  once-per-page add-on component on mount and removed on unmount → document a page-save seam pattern in
  architecture.md "Seams" once a second screen needs it · core `checkout-fields-card-order.mount.test.js`,
  Pro `checkout-fields-store.test.mjs`
- 2026-11-25 · same run · `reactive` is not on `@fluent-cart/vue`; the bundle-names test caught it after the
  build. Used `ref({...}).value` (a reactive object) instead of a new core export → before using a Vue helper
  in an add-on, check `resources/admin/shared/module-vue.js` (architecture.md, export rules) · Pro bundle test
- 2026-11-25 · same run · a module-level store shared by several slot components outlives the page in the
  SPA, so unsaved edits came back after navigating away → reset the store when the page-level component
  mounts (addon-guide.md) · Pro `checkout-fields-store.test.mjs` (reset)

- 2026-11-05 · workflow A, Pro Reports → Licenses page · a plugin report page needs two seams that
  were not in architecture.md: the sidebar item comes from PHP `addon_report_sidebar` on
  `fluent_cart/admin_app_data` (route pushed into `routes.reports.children`), and the Filters menu
  showed every order filter until the route set `meta.report_filters` (new core seam) → both
  documented under "Seams" (absorbed into architecture.md) · `tests/js/report-route-filters.test.js`
- 2026-11-05 · same run · Pro's vendor/ is plain PSR-4 (no authoritative classmap, unlike core);
  `composer dump-autoload --classmap-authoritative` in Pro rewrote vendor/composer for nothing →
  say "core only" wherever the classmap step is mentioned · none (reverted by hand)
- 2026-10-15 · user request · workflow A (add-on adds screens) is written but untested → run a
  read-only dry run on customer-rights withdrawals or product feed · harvest its gaps here.

- 2026-11-03 · licence status contexts (Pro) · Pro needed contextual strings, but `@fluent-cart/ui` exports no `_x` and a new export would break old cores at load; user also refused putting Pro strings in core → Pro-side `_x` over `translate()` + `_x` extraction in `module-translation.js` (absorbed into audit-rules.md Correctness) · Pro `tests/js/licensing-status-contexts.test.mjs`.
- 2026-11-03 · verify · Pro `npm run test:guard` / wp-browser fails with a phpunit parse error under the default PHP 7.4 CLI → run it with `PATH=/opt/homebrew/opt/php@8.3/bin:$PATH` (verify.md) · none yet.
- 2026-11-07 · layout components build · a new public component class (`fct-setting-row`) was
  already used by the payment/storage field renderers, so its row styles would have restyled every
  gateway settings screen → before naming a new public `fct-*` class or `@fluent-cart/ui` export,
  grep core, Pro and the add-ons for it as a whole word (architecture.md, export rules) · a test that
  greps the plugins for each class listed in `dev-docs/admin-design-system/spec.md`.

## Absorbed

| Date | Source | Lesson | Rule now in | Enforced by |
|---|---|---|---|---|
| 2026-10-14 | review, core #3156 | Core-first upgrade breaks old Pro screens | old-pro-compat.md §1, §3 | `licensing-legacy-pro-routes.test.js`, `ModuleImportMapTest` |
| 2026-10-15 | review, core #3156 | Embedded license tables vanish silently on old Pro | old-pro-compat.md §2 | `admin-module-import-map.test.js` |
| 2026-10-14 | review, Pro #482 | Customer page always requests customer 1 | audit-rules.md, Correctness | `licensing-customer-licenses.test.mjs` |
| 2026-10-14 | review, Pro #482 | Customer screen bypasses localization | audit-rules.md, Correctness | `licensing-customer-licenses.test.mjs` |
| 2026-10-14 | review, Pro #482 | Routes use the wrong client permission | audit-rules.md, Permissions | `licensing-module-bundle.test.mjs` |
| 2026-10-14 | review, Pro #482 | Module build failures swallowed | audit-rules.md, Build and tests | `build-script.test.mjs` |
| 2026-10-15 | review, Pro #482 | View-only users get mutation controls | audit-rules.md, Permissions | `licensing-permission-gates.test.mjs` |
| 2026-10-15 | review, Pro #482 | View-only users get label controls | audit-rules.md, Permissions | `licensing-permission-gates.test.mjs` |
| 2026-10-14 | our QA | Duplicate Tailwind utilities override core's responsive classes | architecture.md, Pro build | `licensing-css-core-utilities.test.mjs` |
| 2026-10-14 | user | `export *` and an `Fct` object namespace bloat bundles and hide missing names | architecture.md, Export rules | `admin-module-import-map.test.js`, bundle test |
| 2026-10-14 | our QA | Untyped `$request` turns into a policy TypeError (403) | audit-rules.md, Correctness | `CustomerLicensesRouteTest` |
| 2026-10-15 | merge conflict | `develop` edited moved files during review | SKILL.md, workflow B step 11 | `licensing-payment-method-labels.test.mjs` |
| 2026-10-15 | audit agent | Links, data filters, saved views and admin-only actions follow the target's permission | audit-rules.md, Permissions | `licensing-permission-gates.test.mjs`, `LicensingPermissionScopeTest` |
| 2026-10-15 | dry run, order bump | Slugs come from the module's REST routes; menu gate, handle, SCSS and substitutes belong in scope | SKILL.md workflow B steps 1, 5, 7; architecture.md | (planning) |
| 2026-10-15 | user | The contract is for every plugin, not only Pro | SKILL.md workflow A, addon-guide.md, templates/ | template build check |
- 2026-11-07 · carrier section render sites · architecture.md still described Pro's module build as single-entry with CSS hard-coded to `licensing.css`, after Pro moved to one build per module (`MODULES`, `<module>.css`, shared files in `resources/modules/`) → corrected; check `vite.modules.config.mjs` when touching that section · none yet.
- 2026-12-06 · add-on settings screen · an add-on gated on `FLUENTCART_MODULE_API >= 3`, but core added
  `SettingsPage` and `useSaveShortcut` to `@fluent-cart/ui` with no bump, so an older core passed the check and the
  screen failed to load → "Adding a name is free" holds only for Pro, which pins a minimum core; added an add-on rule
  to architecture.md · core `tests/js/admin-module-import-map.test.js` (API >= 4).
