# Verify ("built" is not "works")

## Contents
- Builds and suites
- Gate baseline
- Bundle checks
- Browser
- Role override recipe
- Worktree integration tests

## Builds and suites

- **Core:**
  - `npx vite build`: the shared-entry guard must pass.
  - `npx vitest run`.
  - `npm test -- wp-cli` (the gate).
  - wp-browser Integration for any PHP change.
- **Pro:**
  - `npm run build:modules`, with `FLUENTCART_CORE_DIR` set when core isn't at `../fluent-cart`.
  - `npm run test:js`.
  - Integration for the module folder.

## Gate baseline

- Run the gate on PHP 7.4, Herd's default `php`. A PHP 8.4 shim on `PATH` makes the
  pure-function phase fail for reasons unrelated to the change.
- Compare against `npm test -- wp-cli` on an untouched `origin/develop` worktree. Only failures that
  `develop` doesn't have are yours. Baseline failures change over time, so re-run the baseline
  instead of trusting an old list.
- S1 REST smoke runs against the live site and can flake. Re-run the smoke tier alone before
  treating an extra failure as real.

## Bundle checks

- Only `@fluent-cart/*` specifiers may appear as bare imports in the bundle:
  `grep -rhoE '(from|import)\s*"[^".][^"]*"' assets/modules`.
- Size: compare per-entry JS weight (each entry plus its static import closure) in core's
  `assets/` against a `develop` build. `app.js`, `Start*.js` and the side entries may grow only by
  chunk-split noise.

## Browser

Check all of this in production mode and in dev mode. Dev mode is set in `config/app.php`. Don't commit
that file: it is a local toggle and is excluded from every commit.

- The import map is the first `importmap` and comes before every `type="module"` tag.
- Pro's module script prints before core's `app.js`.
- Vue loads from exactly one URL: `vendor-vue.js` in production, `.vite/deps/vue.js` in dev.
- Every moved route renders, with Element Plus styled.
- Core screens show the seam component.
- Responsive layouts are right: desktop versus mobile table slots.
- The console is clean.
- **Roles:** derive the matrix from `PermissionManager::getAllRoles()` for the module's slugs.
  Check one role per outcome: full access, read-only (if any role has the view slug but not the
  manage slug), and no access. For licensing that was admin, manager and worker. For an
  admin-only module (`store/sensitive`), check admin and one other role: no menu, and the route
  guard on direct URLs.
- **Old Pro:** follow the steps in [old-pro-compat.md](old-pro-compat.md).

## Role override recipe

This needs no user account. In Playwright, before any page loads:

```js
await context.addInitScript((permissions) => {
    let value;
    Object.defineProperty(window, 'fluentCartAdminApp', {
        configurable: true,
        get() { return value; },
        set(next) { if (next && next.app_config) { next.app_config.permissions = permissions; } value = next; },
    });
}, rolePermissions);
```

- Take `rolePermissions` from
  `PermissionManager::getAllRoles()['worker']['permissions']`, through `wp eval`. JSON escapes
  `/` as `\/`, so don't grep the raw output for slugs.
- Use the system Chrome (`chromium.launch({channel: 'chrome'})`) if the Playwright MCP browser is
  busy.

## Worktree integration tests

wp-browser loads the plugins named in `tests/codeception/.env`.

1. Copy `tests/codeception/vendor` from the main checkout. Don't symlink it; the autoloader resolves
   real paths.
2. Symlink the worktree into `wp-content/plugins/` under a new name.
3. Point `FLUENT_CART` / `FLUENT_CART_PRO` at that name.
4. Run the tests, then remove the symlink.
