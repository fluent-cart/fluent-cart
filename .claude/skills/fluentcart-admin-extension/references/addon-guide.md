# Add-on guide: putting a plugin's Vue screens into FluentCart's admin

This applies to any plugin: Pro, a first-party add-on such as customer-rights or product feed,
or a third-party plugin. Pro's licensing module is the reference implementation:
`vite.modules.config.mjs`, `resources/licensing/`, and `app/Modules/Licensing/Licensing.php`.

## Contents
- What the plugin gets from core
- Files to add
- Controls (`fct-*`)
- Permissions
- Strings
- CSS
- Carrier settings sections
- Old core
- Patterns to migrate away from
- Tests

## What the plugin gets from core

- **Import map specifiers:** `@fluent-cart/vue`, `@fluent-cart/dayjs`, `@fluent-cart/echarts`,
  `@fluent-cart/ui` (core components and helpers, as named exports).
- **Globally registered on core's app:** the `fct-*` controls (API 3), Element Plus, the router
  (`$router`, `<router-link>`), and core's mixin (`$get`, `$post`, `$t`, `handleError`, `handleSuccess`).
- **JS filters, through `window.fluent_cart_admin.hooks`:**
  - `fluent_cart_routes`: add routes, or child routes such as `routes.product_route.children`.
  - `fluent_cart_admin_components`: hand named components to core screens.
  - Feature filters such as `fluent_cart_product_gallery_tabs`.
- **PHP hooks:**
  - `fluent_cart/loading_app`: enqueue here.
  - `fluent_cart/admin_translations`: add your strings.
  - `fluent_cart/global_admin_menu_items` and `fluent_cart/global_admin_menu_more_items`: menu
    items with a `permission`.
  - `fluent_cart/product_admin_items`: product tabs.
- **Contract version:** `FLUENTCART_MODULE_API`. Gate on it.

## Files to add

| File | Start from |
|---|---|
| `vite.admin-modules.config.mjs` | [assets/templates/vite.admin-modules.config.mjs](../assets/templates/vite.admin-modules.config.mjs) |
| `resources/admin-modules/<feature>/entry.js` + screens | [assets/templates/admin-entry.js](../assets/templates/admin-entry.js) |
| A PHP class that enqueues, adds strings and menu items | [assets/templates/AdminModuleAssets.php](../assets/templates/AdminModuleAssets.php) |
| `package.json` scripts | `"build:admin-modules": "vite build -c vite.admin-modules.config.mjs"`, called from `build` with `&&` |

- **Dev dependencies:** `vite`, `@vitejs/plugin-vue`, `@vue/compiler-sfc` (core's major versions).
  `vue` is a dev dependency only and must never end up in the bundle; the bundle test checks this.
- **Output** goes to `assets/admin-modules/`; the PHP enqueues those built files, even in dev
  mode (use `vite build --watch`).

## Controls (`fct-*`)

Write `<fct-*>` tags, not `<el-*>`, with no import: core registers them on the admin and portal apps, and they
survive a UI-library swap. Only declared props reach them. Names, props, slots: core's
`dev-docs/admin-design-system/fct-components-inventory.md`.
- **Gate on API 3.** The old-core fallback bundle (the "Update FluentCart" card) loads on API 1–2: no `fct-*` in it.
- **Field props instead of `el-form-item`:** `label`, `tooltip`, `required`, `help`, `validation-errors` +
  `field-key` on `fct-input`, `fct-select`, `fct-choice`, `fct-switch`, `fct-date-picker`. Core's `Field.vue` is internal.
- Still `el-*` (no `fct-*` name): breadcrumb, tag, alert, tabs, icon, empty, timeline, steps, tree-select, upload,
  color-picker, and `el-form` with `rules`/`validate()` or side labels.
```vue
<fct-input v-model="apiKey" :label="translate('API key')" required :validation-errors="errors" field-key="api_key"/>
```

## Permissions

- Add-ons can't add permission slugs: `PermissionManager::getAllPermissions()` has no filter.
  Pick the existing core slug that matches what the screen does. For example, withdrawal requests
  use `orders/view` to read and `orders/manage` to change.
- The route `meta.permission`, the menu item `permission` and the REST routes' permission must be
  the same slug.
- Gate every write control with its endpoint's slug, using `<UserCan>` or `Permission.has()` from
  `@fluent-cart/ui`. See [audit-rules.md](audit-rules.md).

## Strings

- Use `translate('…')` in screens. Core's translator looks strings up in the admin map.
- PHP: keep a string map in your text domain and merge it on `fluent_cart/admin_translations`
  with core winning: `array_merge($mine, $translations)`. Generate the map by scanning your
  screens; Pro's `resources/dev/module-translation.js` is a template.

## CSS

- Scope custom CSS under a plugin prefix, e.g. `.fct-<plugin>-…`.
- Tailwind: with core's source at build time, use core's admin config as a preset and drop the
  utilities core ships (Pro's `postcss-drop-core-utilities.mjs`); without it, write prefixed CSS.
  Never ship a utility core has: it loads after core's CSS and overrides its responsive variants.

## Carrier settings sections

`FLUENTCART_MODULE_API` >= 3. A carrier's settings page (`SingleCarrier.vue`) draws one card per
`section` field. An add-on can draw its own Vue inside any card, after that section's fields:

- **Name:** `carrier_<carrier slug>_<section field key>`, e.g. `carrier_shippo_section_connection`.
  Fields before the first section share a card named `intro` (`carrier_shippo_intro`).
- **Rendered only when registered**, keyed by carrier slug, so it re-resolves on a slug change.
  A section with no fields still renders its card, so a component can be its only content.
- **Prop:** `carrier`, the carrier payload the page holds (as `describeCarrier` builds it).
- **Event:** `carrier`, with a full carrier payload (e.g. from your own REST response). The page
  invalidates its carriers cache and swaps it in, keeping the admin's unsaved edits in other
  fields. Anything that is not an object, or a payload for another slug, is ignored.
- **No form state.** The component is not a field: it gets no `v-model`, and the page's Save does
  not send its values. It saves through its own routes.

```js
// Enqueued on fluent_cart/loading_app as type="module", only when FLUENTCART_MODULE_API >= 3.
import {defineAsyncComponent} from '@fluent-cart/vue';

window.fluent_cart_admin.hooks.addFilter('fluent_cart_admin_components', 'my_addon', (components) => ({
    ...components,
    carrier_shippo_section_connection: defineAsyncComponent(() => import('./ShippoConnect.vue')),
}));
```

```vue
<!-- ShippoConnect.vue -->
<script setup>
import {Rest} from '@fluent-cart/ui';
const props = defineProps({carrier: {type: Object, required: true}});
const emit = defineEmits(['carrier']);
const disconnect = () => Rest.post('my-addon/shippo/disconnect')
    .then((response) => response.carrier && emit('carrier', response.carrier));
</script>
```

## Old core

- No `FLUENTCART_MODULE_API`, or a version below what you need: register no screens or menu items, and
  show one admin notice: "<Plugin> needs FluentCart x.y or later".
- If you need a `@fluent-cart/ui` name added after `FLUENTCART_MODULE_API` 1, also compare
  `FLUENTCART_VERSION` against the core release that added it.
- Don't fall back to bundling your own Vue for old cores: it brings back the two-Vue breakage.

## Patterns to migrate away from

| Pattern | Example | Problem | Fix |
|---|---|---|---|
| Enqueuing a bundle that core builds | customer-rights calls `\FluentCart\App\Vite::enqueueScript('fctcr_admin', 'withdrawal/withdrawal.js')` | Core ships and releases the add-on's UI | Workflow B, with the add-on as the target |
| Mounting a separate Vue app inside a core route | product feed's `feed-loader.js` | A second copy of Vue and the router; core's components can't be used | Build against the import map; screens become routes |
| Bundling `vue` or `element-plus` | (any) | Two Vues; every global component breaks | `CORE_MODULES` externals |
| Writing `<el-*>` where a `fct-*` exists | `<el-button>`, `<el-form-item label>` | Breaks when core swaps Element Plus | `<fct-*>` + field props, API 3 gate |

## Tests

Adapt the templates listed in [audit-rules.md](audit-rules.md#test-templates). At minimum:
- **Bundle test:** bare imports, route permissions, every imported name exported by core.
- **Permission gates:** every write trigger is inside `<UserCan>` with its endpoint's slug.
- **Build script:** a failing step fails `npm run build`.
- **Integration:** the enqueue gate on old and new core; endpoints return 200.
