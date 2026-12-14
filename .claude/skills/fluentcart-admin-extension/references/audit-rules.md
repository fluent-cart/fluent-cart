# Audit rules (run before the first push)

Moving a screen ships its old bugs under your name, and the reviewer treats every moved line as
new. The reviewer also reports only one blocking finding per surface per round. Run this whole
audit first.

`<view>`, `<manage>` and `<delete>` stand for the module's permission slugs. Take them from the
`meta(['permissions'])` of the module's Pro REST routes. Licensing has three
(`licenses/view`, `licenses/manage`, `licenses/delete`). A module without its own slugs uses
exactly what its routes use; order bump uses `store/sensitive` everywhere. Adding new slugs to
`PermissionManager` is a separate PR.

## Contents
- Start with a permission audit agent
- Permissions
- Correctness
- Build and tests
- Where these rules came from
- Test templates

## Start with a permission audit agent

Have one agent map every trigger → method → REST path → required permission, across the moved
screens and the core components they embed. Check the result against
`PermissionManager::getAllRoles()`. Ask it for severity, file:line, the affected roles and the
minimal fix. A single sweep finds what would otherwise take one review round per finding.

## Permissions

- **Route permission = menu permission = read-endpoint permission.**
  - Never copy the old `meta.permission` blindly. Licensing copied `store/sensitive` while its
    REST routes and menu used `licenses/view`, so managers, workers and accountants saw the menu
    and hit Unauthorized.
  - Use the read endpoints' slug on every route, including the core fallback routes, and give
    the menu item the same `permission`. A menu item with no permission shows to roles that the
    route then refuses.
- **Gate every write control with its endpoint's exact slug.**
  - For each `$post`, `$put` or `$del`, find the trigger (button, link, popconfirm, dropdown
    item) and wrap it in `<UserCan permission="<manage>">`, or `<delete>` for deletes.
  - Inline separators hide together with their links.
- **Forms render read-only without `<manage>`.**
  - Add `:disabled="!canManage"` to the `el-form` and to any switch outside it, with
    `const canManage = Permission.has('<manage>')`.
  - Put the save button inside `<UserCan>`.
- **Cross-module endpoints.** Embedded core components may call endpoints that need other slugs,
  e.g. `ProductVariationSelector` needs `products/view`. List each one, and gate or document it.
- **Embedded core components keep their own editing switches.** Bind props like
  `:shouldEnableEditing` to what that component's endpoints need:
  - `OrderCustomerInformation` → `Permission.hasAll(['orders/manage', 'customers/manage'])`
  - `Labels` → `Permission.has('labels/manage')`
- **Links follow the target route's permission.** A product name links to `product_edit`, which
  needs `products/edit`. Without it, render plain text:
  `<component :is="canEdit ? 'router-link' : 'span'">`.
- **Data follows `<view>`.** This covers:
  - Pro filters that attach module rows to core responses (`fluent_cart/order/view`,
    `customer/view`, `subscription/view`). They return early without `<view>`.
  - Core cards that render those rows: `v-if="x.rows && canView"`.
  - Product tabs and menu items the module adds.
- **Per-table policies.** Every table with saved views needs its `object_type` in Pro's
  `SavedViewsPolicy::getPermissionMap()`, with the same slug as its routes. Missing means 403 for
  everyone; a different slug means some roles can save views of a table they can't open.
- **Admin-only actions say so.** Updating Pro or turning a module on is for site admins only
  (`Permission.isSuperAdmin()`). Everyone else gets "Ask a site administrator…" with no button
  (`ProFeatureNotice :show-button="false"`).

## Correctness

- **Every user-visible string goes through `translate()`** (the scanner also finds `$t`). That includes `label=` and
  `title=` attributes and `||` fallbacks like `'Unlimited'`. Then run
  `npm run translate:modules`.
- **A word with two meanings uses Pro's own `_x(text, context)`** (`resources/licensing/utils/statusLabels.js`),
  never `_x` from `@fluent-cart/ui`: a new core name fails at module load on older cores. The generator writes
  it keyed `"context\x04text"` in Pro's domain; a core `Badge` gets it through `:text`, which every core has.
  Pro `tests/js/licensing-status-contexts.test.mjs` checks every pair is in the map.
- **No hard-coded ids or values from the old screen.** Licensing's customer page always fetched
  customer `1`.
  - Route params come in as declared props.
  - `watch` the prop, reset pagination and refetch, because the router reuses the component.
- **Every endpoint the module calls returns 200 as admin.** A controller action with an untyped
  first argument, such as `fn($request, $id)`, makes the framework pass the route id string to
  `Policy::verifyRequest(Request $request)`. That TypeError reaches the client as a 403.
  Type-hint `Request`, and add an integration test that dispatches the REST request.
- **Old Pro on new core shows a clear screen everywhere.** See
  [old-pro-compat.md](old-pro-compat.md).

## Build and tests

- **Build scripts fail loudly.** Never end a chain with `|| true`; make only the optional step
  optional: `… && { [ "$npm_config_zip" != "true" ] || npm run pack; }`.
- **Tests are the spec. Don't pin the old behaviour.** A test that asserts a copied value, like
  `store/sensitive`, locks the bug in.

## Where these rules came from

Every rule above traces back to a review finding, a QA bug or a user decision. The full list is
in [lessons.md](lessons.md), with the test that now enforces each one. Add new ones there first
(SKILL.md, "Learn from every run").

## Test templates

Copy these from the licensing move and rename the paths and slugs.

| Template | Checks |
|---|---|
| Pro `tests/js/licensing-module-bundle.test.mjs` | Bare imports, routes and their permission, seam registration, every imported name exported by core |
| Pro `tests/js/licensing-permission-gates.test.mjs` | Parses templates with `@vue/compiler-dom`; every write trigger has a `<UserCan>` ancestor with the right slug; read-only forms; embedded editing switches; product links |
| Pro `tests/js/licensing-customer-licenses.test.mjs` | Runs SFC options with a stubbed `$get`: route props, refetch on change, translatable labels |
| Pro `tests/js/build-script.test.mjs` | Runs the real `build` script with each step stubbed to `true`/`false` |
| Pro `tests/js/licensing-css-core-utilities.test.mjs` | No core utility repeated in the module CSS |
| Pro `dev/wp-browser/.../CustomerLicensesRouteTest.php` | A REST endpoint returns 200 with only the requested records |
| Pro `dev/wp-browser/.../LicensingPermissionScopeTest.php` | Data filters, tabs and saved-view policies follow `<view>` |
| Pro `dev/wp-browser/.../LicensingAdminAppTest.php` | Module enqueue gate and old-core fallback |
| Core `tests/js/licensing-legacy-pro-routes.test.js` | Fallback routes, banner per case, admin-only button |
| Core `tests/js/admin-module-import-map.test.js` | Shared entries, no `export *`, pinned names, seams in core screens |
