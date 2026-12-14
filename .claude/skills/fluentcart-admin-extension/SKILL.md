---
name: fluentcart-admin-extension
description: Adds Vue admin screens from any plugin (FluentCart Pro, first-party add-ons, third-party plugins) into FluentCart's admin app through core's @fluent-cart/* import map, and moves existing screens out of core into the plugin that owns the feature. Use automatically, before writing code, whenever a plugin adds or changes a FluentCart admin page, route, tab or card in Vue; when moving screens between free and Pro or an add-on ("move to Pro", "this is a Pro feature but its Vue is in free", order bump, dynamic pricing, inventory, roles, PDF templates, accounting export, multi-currency, withdrawals); when an add-on enqueues a core-built bundle or mounts its own Vue app; when touching vite.modules.config.mjs, resources/admin/shared/module-*.js, @fluent-cart/ui, FLUENTCART_MODULE_API, fluent_cart_routes, fluent_cart_admin_components or old-version fallbacks; and before opening or answering review on such a PR.
user-invocable: true
argument-hint: [plugin or module, e.g. order-bump, customer-rights]
compatibility: Claude Code with git, gh (GitHub CLI), node 20+, php; FluentCart core checkout for builds and tests.
---

# FluentCart admin extension

Core publishes its Vue runtime and UI kit through an import map on the FluentCart admin page.
Any plugin builds its screens against that map and registers them through JS filters. Core
renders them in its own app: one Vue, core's Element Plus, core's components. Nothing gets
bundled twice.

This is the pattern from FluentCRM's "Extending FluentCRM" guide, Tier 2, adapted to FluentCart.
The licensing move (core #3156, Pro #482) is the worked example.

**Screens and bundles still in the wrong place:** [inventory.md](inventory.md)

## Pick the workflow

| Situation | Workflow |
|---|---|
| A plugin adds new admin screens, tabs or cards | **A** |
| A feature's screens live in core but belong to Pro or an add-on | **B** (B also uses A's steps) |
| An add-on enqueues a core-built bundle (`Vite::enqueueScript` from core) | **B**, with the add-on as the target |
| An add-on mounts its own Vue app inside a core route | **A**, migrating to the import map |

## Reference files: read each one at the step that needs it

| File | Read when |
|---|---|
| [references/architecture.md](references/architecture.md) | Before writing code: import map, export contract, build, seams |
| [references/addon-guide.md](references/addon-guide.md) | Workflow A: files to add to the plugin, with [assets/templates/](assets/templates/) |
| [references/audit-rules.md](references/audit-rules.md) | Before the first push: every rule from the licensing review, test templates |
| [references/old-pro-compat.md](references/old-pro-compat.md) | When core and the plugin can be updated out of step |
| [references/verify.md](references/verify.md) | Verification: commands, gate baseline, browser recipes |
| [references/lessons.md](references/lessons.md) | Start of every run (skim the inbox), and the Learn step at the end |

## Workflow A: a plugin adds admin screens

```
- [ ] A1 Contract   - [ ] A3 Entry + seams   - [ ] A5 Old core   - [ ] A7 Verify
- [ ] A2 Build      - [ ] A4 PHP + strings   - [ ] A6 Audit      - [ ] A8 Pre-PR checklist
```

1. **Contract.** Read [references/architecture.md](references/architecture.md). Your screens
   import only `vue`, `dayjs`, `echarts` and named exports of `@fluent-cart/ui`. Don't bundle
   Vue, `element-plus` or `vue-router`: a second copy can't see core's app, so every `<el-*>`
   component and router injection breaks. If a core name you need isn't exported, add it to core's
   `module-ui.js` in a core PR, and make the plugin require that core version.
2. **Build.** Copy [assets/templates/vite.admin-modules.config.mjs](assets/templates/vite.admin-modules.config.mjs).
   One entry per screen group; output to `assets/admin-modules/`. Add `build:admin-modules`
   to the plugin's `build` script so a failure fails the build.
3. **Entry and seams.** Copy [assets/templates/admin-entry.js](assets/templates/admin-entry.js). Register lazy
   routes on `fluent_cart_routes`, and components for core screens on
   `fluent_cart_admin_components`. The entry has no exports.
4. **PHP and strings.** Copy [assets/templates/AdminModuleAssets.php](assets/templates/AdminModuleAssets.php).
   - Enqueue on `fluent_cart/loading_app`, only when `FLUENTCART_MODULE_API` is high enough.
   - A `script_loader_tag` filter for that handle alone adds `type="module"`.
   - Merge your strings into `fluent_cart/admin_translations` (your text domain, core wins).
   - Add menu items with a `permission`, using core's slugs. Add-ons can't add new slugs.
5. **Old core.** Without the import map, register nothing and show a "requires FluentCart x.y"
   notice. Bundling your own Vue as a fallback brings back the two-Vue breakage, so don't. See
   [references/old-pro-compat.md](references/old-pro-compat.md).
6. **Audit.** Run a permission audit agent, then check every rule in
   [references/audit-rules.md](references/audit-rules.md).
7. **Verify** with [references/verify.md](references/verify.md).
8. **Open the PR** with the pre-PR checklist below filled in.

Full detail for each step: [references/addon-guide.md](references/addon-guide.md).

## Workflow B: move screens out of core

```
- [ ] 1 Scope        - [ ] 5 Remove from core       - [ ] 9  Audit (audit-rules.md)
- [ ] 2 Rules        - [ ] 6 Move coverage           - [ ] 10 Verify (verify.md)
- [ ] 3 Copy         - [ ] 7 Enqueue, strings, CSS   - [ ] 11 Pre-PR checklist in PR body
- [ ] 4 Entry, seams - [ ] 8 Old target plugin (old-pro-compat.md)
```

"Target" below means the plugin that owns the feature: Pro, or an add-on such as customer-rights.

1. **Scope.** Read the row in [inventory.md](inventory.md), then verify it, because rows go stale:
   - Vue files, core helpers only it uses (they move too), and core screens that embed it (they
     need a seam).
   - Grep core for the module's route names, table name (`getTableName()`), CSS class prefix and
     REST prefix.
   - Find the menu item (core `AdminHelper::getMenuItems()` or a target-plugin filter) and its
     `permission`.
   - Record who enqueues the entry today, and its **script handle**; step 8 needs it.
   - Record the permission slug(s) from the module's REST routes (`meta(['permissions'])`).
   - Update inventory.md with anything the row missed.
2. **Rules and branches.** Read `.claude/skills/coding-rules/rules.md`, then `vue-structure.md`,
   `backward-compat.md` and `hooks-filters.md`. Work in git worktrees for both repos unless the
   user says otherwise. Branch from `origin/develop` if the previous move has merged; otherwise
   stack on its branches.
3. **Copy to the target** as `resources/<module>/`. Follow workflow A, steps A1–A2: rewrite
   every `@/…` import to a named import from `@fluent-cart/ui`, build, and add to core exactly
   the names the bundle test reports missing.
4. **Entry and seams.** As in A3. Each core screen that embedded the module renders
   `<ExtensionComponent name="…">`.
5. **Remove from core:** the module directory and its Vite input, plus any scan path or glob
   that names it directly: `resources/dev/translator.js`,
   `resources/styles/tailwind/admin-tailwind.config.js`, `resources/dev/element-plus-resolver.js`.
   Modules under `resources/admin/**` usually have none.
6. **Move coverage, don't delete it.** Core tests that referenced the moved directory lose that
   path, e.g. the route list in `tests/wp-cli/lint/translation-map-integrity.php`, or the directory walk
   in `tests/js/product-placeholder-everywhere.test.js`. Add the same guarantee in the target.
7. **Enqueue, strings, CSS.** As in A4, and:
   - On cores without `FLUENTCART_MODULE_API`, the target keeps loading core's old bundle.
   - Grep `resources/styles` for the module's class prefix. Move module-only rules to the
     target's module CSS, and keep in core any class a core screen still uses.
8. **Old target plugin on new core.** Add the fallback routes and embedded-card notices, and drop
   the old bundle request. See [references/old-pro-compat.md](references/old-pro-compat.md).
9. **Audit before the first push.** Run a permission audit agent, then check every rule in
   [references/audit-rules.md](references/audit-rules.md). The licensing move needed six review
   rounds because this step came after review.
10. **Verify** with [references/verify.md](references/verify.md). Check both builds, all suites
    and the gate against a `develop` baseline. In the browser, check each role outcome,
    production and dev mode, and the old target plugin.
11. **Open both PRs** with the pre-PR checklist filled in. While they are open, merge `develop`
    into the branches; rebasing rewrites commits reviewers have already seen. Port any change
    `develop` makes to a moved file into the target's copy, with a test. Keeping only the deletion
    would silently drop that change from the product.

## Pre-PR checklist (paste into the PR description, with evidence)

Each line needs a test name, command output or browser result. "Looks fine" is not evidence.
Mark lines that don't apply (e.g. "nothing removed from core") as n/a, with the reason.

```
- [ ] Scope verified (files, helpers, embedding screens, menu gate, handle, REST slugs)
- [ ] Only @fluent-cart/* + bundled stateless packages in the build; new core names in a core PR
- [ ] Permission audit agent run (trigger → endpoint → slug, all roles); findings fixed or listed
- [ ] Route meta.permission = menu permission = read endpoints (test: …)
- [ ] Every write control gated with its endpoint's slug; forms read-only (test: …)
- [ ] Embedded core components' editing switches bound to permissions (test: …)
- [ ] Cross-module links, added tabs, data filters, saved-view policies checked (test: …)
- [ ] All strings via translate() (scanner also finds $t); string map regenerated (test: …)
- [ ] No hard-coded ids; route props watched (test: …)
- [ ] Every endpoint the screens call returns 200 as admin (integration test: …)
- [ ] Out-of-step versions: old core → notice, no screens; old target on new core → fallback
      + embedded-card notices; admin-only update button (tests + browser)
- [ ] Build guard and bundle test green; core per-entry size ≈ develop
- [ ] Build scripts fail on any failing step (test: …)
- [ ] develop merged in; moved-file changes ported (test: …)
- [ ] Browser: each role outcome (permission override), prod + dev mode, out-of-step versions
- [ ] Gate on PHP 7.4 = develop baseline; vitest; plugin JS tests; plugin Integration
- [ ] Lessons from this run recorded/absorbed; validate-skill.mjs passes
```

## Answering review

- Run `node .claude/skills/fluentcart-admin-extension/scripts/harvest-reviews.mjs <owner/repo#PR>…`.
  It lists the review findings and marks the ones this skill doesn't cover yet as NEW.
- Fix each finding with code plus a test that fails first. Reply on its thread with the commit,
  the test name and the browser result.
- **A repeated finding means a surface is still uncovered, not a false positive.** List every
  place the screens can be reached from (routes, embedded cards, menus, tabs, data filters), and
  check each one before replying.

## Learn from every run (last step, every time)

This skill improves itself. Before reporting done, check whether any of these happened:
- a review finding the harvest script marks NEW
- a bug caught after the checklist passed
- a wrong inventory row or reference
- a step where you had to guess
- a user correction
- a gap found in a dry run

For each one, follow "How to learn" in [references/lessons.md](references/lessons.md): record
it, absorb it into a rule plus a test, generalise it, prune what's stale, then run
`node .claude/skills/fluentcart-admin-extension/scripts/validate-skill.mjs`. Lessons that
stay only in a conversation are lost; lessons written here make the next run better.
