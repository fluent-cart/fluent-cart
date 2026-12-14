# Architecture and export contract

## Contents
- How it works
- Export rules (the contract)
- Pro build
- Seams into core
- Gotchas

## How it works

- **Core prints an import map** on `page=fluent-cart`. This happens in
  `app/Hooks/Handlers/ModuleImportMap.php`, on `admin_enqueue_scripts` priority 1. The map must
  come before every module tag, or the browser drops it.
  - Specifiers: `@fluent-cart/vue`, `@fluent-cart/dayjs`, `@fluent-cart/echarts`, `@fluent-cart/ui`.
  - Filter: `fluent_cart/admin/module_import_map`.
  - Contract version: `FLUENTCART_MODULE_API`, in `fluent-cart.php`.
- **Element Plus and vue-router get no specifier.** Core registers both on its app, so `<el-*>`
  and `$router` resolve at runtime. The add-on bundles `@element-plus/icons-vue` itself.
- **New add-on templates write `<fct-*>`, not `<el-*>`** (`FLUENTCART_MODULE_API` >= 3). Core
  registers the `fct-*` components (`resources/admin/Bits/Components/Fct/`) on the admin and
  portal apps; each maps only its declared props (plus `class`/`style`, and `data-*` on button/input) onto Element Plus, so a
  UI library swap doesn't break add-ons. List and API: `dev-docs/admin-design-system/fct-components-inventory.md`.
- **Targets** are `resources/admin/shared/module-*.js`, thin facades over the vendor chunks
  `vendor-vue`, `vendor-dayjs` and `vendor-echarts`.
- **One Vue instance, enforced at build.** `manualChunks: vendorChunk` and
  `preserveEntrySignatures: 'strict'` keep library code out of the facades.
  `build/vite/plugins/sharedModuleGuardPlugin.mjs` fails the build if any chunk imports a
  `module-*` entry. Otherwise a CDN that rewrites one URL would load two Vues.

## Export rules (the contract)

- **Never `export *`.** Every shared entry names exactly what a shipped add-on imports. A
  whole-package re-export makes the build keep all of it. Re-exporting all Element Plus icons
  added about 140 KB to every admin page, and the Element Plus vendor chunk it forced added about
  410 KB to the Elementor editor scripts.
- **Flat named exports, imported by name.** Components and helpers alike are plain names.
  - Group only a component that really is a set of parts:
    `export const Card = {Container, Header, Body, Footer}`.
  - Never wrap everything in one object, such as an `Fct` namespace. A named import that core no
    longer exports fails at module load. A missing object member is just `undefined` until some
    screen renders.
  - Don't use `import * as X from "@fluent-cart/ui"`; it loses that load-time check.

  ```js
  import {Card, Badge, Label as Labels, translate, formatDate} from "@fluent-cart/ui";
  ```
- **Take the needed names from the build, not from the source.** Compiled templates need Vue
  helpers that never appear in source, such as `openBlock`, `withCtx`, `defineComponent` and
  `resolveDynamicComponent`.
  - Build Pro and list every name `assets/modules/**` imports from `@fluent-cart/*`.
  - Add exactly those names to core.
  - Pro's bundle test does this check, including namespace members like `echarts.init`.
- **Adding a name is free for Pro.** Removing or renaming one breaks shipped Pro: bump
  `FLUENTCART_MODULE_API` and update the pinned lists in core's
  `tests/js/admin-module-import-map.test.js`.
- **An add-on that needs a new name needs a bump.** An add-on does not pin a core version; it
  checks only `FLUENTCART_MODULE_API`. If core adds a name with no bump, an add-on on an older
  core passes its check, then fails to load its screen (blank page). Bump the API, and raise the
  add-on's minimum API to match.
- **New core names raise Pro's minimum core.** A Pro build that needs a newly added name only runs
  on that core, so raise Pro's `FLUENTCART_MIN_CORE_VERSION` when it ships.

## Pro build

- `vite.modules.config.mjs`:
  - `CORE_MODULES` are `external`, and `output.paths` rewrites them to the `@fluent-cart/*`
    specifiers.
  - `BUNDLED_PACKAGES` lists the bare packages that may be bundled.
  - Output goes to `assets/modules/<module>.js|css`. Routes load lazily. `chunkCacheBustPlugin`
    stamps `?ver=` on chunk imports.
  - **One build per module.** `MODULES` maps each name (`licensing`, `reports`) to its entry and
    chunk folder; `FC_MODULE=<name>` picks one (licensing by default). `cssCodeSplit` stays
    `false` and `assetFileNames` names the stylesheet `<module>.css`, so each module ships one
    CSS file. A new module adds a `MODULES` row, a `build:modules` step, and its folder to the
    `BUNDLES` list in `tests/js/support/core-modules-loader.mjs`. Shared build files live in
    `resources/modules/` (`postcss-drop-core-utilities.mjs`, core Tailwind config helpers).
- `npm run build` runs `build:modules`. In development use `npm run dev:modules`, a watch build;
  the module bundle is always a built file, even in dev mode.
- The Tailwind config uses core's admin config as a preset, found through `FLUENTCART_CORE_DIR`
  (default `../fluent-cart`). `postcss-drop-core-utilities.mjs` drops every utility core already
  ships. A duplicate loaded after core's CSS overrides core's responsive variants: licensing's
  `.hidden` beat `md:block` and hid the desktop table.

## Seams into core

- **Routes** go through the JS filter `fluent_cart_routes`.
- **Components that core screens render by name** go through `fluent_cart_admin_components`,
  with `<ExtensionComponent name="…">` and `hasExtensionComponent()` from
  `resources/admin/utils/extensionComponents.js`.
  - `ExtensionComponent` resolves its name once, at setup. A screen reused across a route param
    (e.g. `SingleCarrier.vue` across `:slug`) must `:key` each render site by that param.
  - Carrier settings sections (`FLUENTCART_MODULE_API` >= 3): see
    [addon-guide.md](addon-guide.md#carrier-settings-sections).
  - Storage driver settings (API >= 3): `storage_<driver slug>_settings` (e.g. `storage_r2_settings`)
    replaces core's form on that driver's page. Props `payload` (`getSettingsTemplatePayload()`)
    and `data` (`{route_name}`). It saves itself: core hides its Save button and shortcut, and
    the driver's `getSettingsTemplate()` should return null.
- **The Pro entry is bootstrap only**, with no exports, so it has one URL and runs once.
- **A plugin report page** pushes its route into `routes.reports.children`. Its sidebar item
  comes from PHP: append `{route, label, url, icon}` to `addon_report_sidebar` on the
  `fluent_cart/admin_app_data` filter, and check the same permissions as the route.
- **A plugin settings page** is a child of `routes.settings.children` (drop any same-name child
  first) and renders core's `SettingsPage` (`@fluent-cart/ui`, with `useSaveShortcut`). Its
  sidebar item comes from PHP: append `{name, icon, permission, url}` to `addon_settings_sidebar`
  on `fluent_cart/admin_app_data`, with the route's permission.
- **Report filters**: set `meta.report_filters` on the report route to the filter keys it reads
  (for example `['variation_ids']`). Without it, the Filters menu shows every order filter.

## Substitutes for forbidden imports

| Instead of | Use |
|---|---|
| `useRouter()` from `vue-router` | `getCurrentInstance().proxy.$router`, or `<router-link>` |
| `ElMessageBox`, `ElNotification` from `element-plus` | Core's wrappers, exported from `@fluent-cart/ui` (`Notify`, `$confirm`) |
| A core component that uses vue-router internally (e.g. `SaveBar`) | Export the core component from `@fluent-cart/ui`; don't copy it |

Add each new export to core's `module-ui.js` and to the pinned list in
`tests/js/admin-module-import-map.test.js`.

## Gotchas

- Without the vendor chunks and strict signatures, Rollup puts library code inside an exporting
  entry. The guard catches this; don't silence it.
- Don't add a vendor chunk for a library core only uses partly, such as Element Plus. The chunk
  keeps everything any entry reaches, so every script that imports one piece then loads it all.
- `dayjs` must come from core, because core's copy carries the utc/timezone plugins and the store
  locale.
- In Pro's main `vite.config.mjs`, the `@/` alias points at Pro's own admin app. Never import core
  sources by path from Pro.
