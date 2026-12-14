# Admin layout components: migration handoff

Status 2026-11-09 (layout components merged 2026-11-08; `fct-*` components open in core #3568). Read this before you change an admin screen in core, Pro or an add-on, or before you
review a PR that does.

**Where things are** (merged into each repo's `develop` on 2026-11-08, unless marked **open**)

| What | Where |
|---|---|
| Layout components, Settings migration, SortableList, `FLUENTCART_MODULE_API` 3 (numbered 5 before release) | core #3550 |
| `Alert` and `FluidTab` keyboard fix and exports | core #3552 |
| `CoreUpdateCard`: the shared "Update FluentCart" card for add-ons | core #3554 |
| Unused Settings/Webhooks screens deleted | core #3553 |
| Skill lesson: check class names before making them public | core #3551 |
| Pro licensing and report sections on the components; update card on API 1–2 | fluent-cart-pro #570 |
| Customer Rights: `EmptyState`, `MIN_MODULE_API` 3, update card on API 1–2, readme | fluent-cart-customer-rights #15, #16, #17 |
| Shipping: update notice in the carrier settings below API 3 | shipping-for-fluent-cart #36 |
| Public developer guide (Admin Screens), now with `CoreUpdateCard` | fluent-cart-dev-docs #52 — **draft**: replace "X.Y.Z" with the release |
| `fct-*` components (14 names wrapping Element Plus, on the admin and portal apps) and core screens moved onto them | core #3568 — **open** |
| Add-ons moved onto `fct-*` | Pro #577, Customer Rights #19, Shipping #39, Migrator fluent-cart/fluent-cart-migrator#18 — all **open**; see section 2 |
| `fct-*` API list and decisions | [fct-components-inventory.md](fct-components-inventory.md) |
| Component spec | [spec.md](spec.md) — source of truth for props, slots and classes |
| Design-system reference (tokens, patterns, visual examples) | `dev/admin-design/DESIGN_SYSTEM.md`, `dev/admin-design/design-system.html` |

**Release steps:** ship FluentCart with #3550, #3552, #3554 and #3568 together (that release is module API 3; FluentCart 2.3.0 shipped API 2).
Then raise Pro's `FLUENTCART_MIN_CORE_VERSION` to that version (Pro #577 needs it too), and fill in "X.Y.Z" in docs #52.

## 1. Old pattern → new component

Contextual classes stay: put the screen's own class on the component (`<Section class="fct-vat-card">`). Keep
any class a test, SCSS rule or JS selector still uses.

| Old | New | Notes |
|---|---|---|
| `<div class="setting-wrap"><SettingsHeader …/><div class="setting-wrap-inner">` | `<SettingsPage>` (core Settings only) | Same props as `SettingsHeader`. Pass `breadcrumbs` instead of an `el-breadcrumb` in `#heading`. |
| `PageHeading`, hand-built `single-page-header` | `<Page :title :breadcrumbs>` + `#status`, `#actions` | One `h1` per screen. Sections inside start at `h2`. |
| `Card.Container` + `Card.Header :title` + `Card.Body` | `<Section :title>` | `border_bottom` → `divided`; `title_size="small"` → `size="sm"`; `:text` → `:description`; `#action` → `#actions`; body `p-0` → `flush`. |
| Card with no header | `<Section>` (no title) | Renders a plain `div`, no landmark. |
| Raw `h2.fct-card-header-title`, `h4.sidebar-title`, `*-section__title` | `<Title>` (or the Section's own title) | `level` = tag, `size` = look. |
| `fct-setting-form-row` + `fct-setting-form-content/-fields` + `fct-inline-tip` | `<SettingRow :label :description :error v-slot="{id}">`, pass `:id="id"` to the control | `layout="inline"` for a lone switch/number on the right; `layout="toggle"` for a feature switch before its label; `group` for radio/checkbox groups. Class is `fct-setting-field`; **`fct-setting-row` belongs to the gateway field renderers — never reuse it.** |
| `fct-content-card-list-*` rows, `fct-thread-item`, `fct-report-sold-product-list` | `<List>` + `<ListItem :title :meta>` with `#media`, `#badges`, `#aside`, `#actions` | `meta` is the 14px description line. A clickable row is fine; keep a button or link in it. |
| `VueDraggableNext` list of rows | `<SortableList v-model item-key :handle-label @reorder>` + `<component :is="handle"/>` | Gives keyboard reordering, focus, and "Moved to position 2 of 4". Save in `@reorder`. Tables, tags and grids keep their own drag code. |
| `fct-admin-summary-item`, `fct-lists` | `<KeyValueList>` + `<KeyValue :label :value>` | Empty value shows "—"; 0 stays 0. |
| `summary-item`, `fct-dashboard-stat-widget` | `<StatGrid :columns>` + `<StatTile :label :value :loading>` | Format money with `CurrencyFormatter.formatFixed(cents)`. |
| `<Empty>`, `<el-empty>`, `fct-*-empty-state` | `<EmptyState :title :text>` + `#actions` | `variant="no-results"` when a filter hides data; `size="sm"` inside a section. |
| `fct-single-*-wrapper` + `fct-admin-sidebar` | `<DetailLayout>` + `#sidebar` | Sidebar sections use `size="sm"`. |
| Add-on screen on a FluentCart that is too old | `<CoreUpdateCard :title :text :note>` in a small fallback bundle | Only for add-ons that need more than API 3; below API 3 copy Pro's `resources/licensing/core-update/`. See spec, CoreUpdateCard. |
| Closable `Alert`, tab switches | `Alert`, `FluidTab` (keyboard-fixed in #3552) | |

### `<el-*>` → `fct-*` (core #3568)

Write the tags with no import: core registers them globally on the admin app and the customer portal app. They
need module API 3. Only declared props reach the component (plus `class`, `style`, and `data-*` on `fct-button` and `fct-input`); any other attribute
is dropped. Full prop lists: each `.vue` in `resources/admin/Bits/Components/Fct/` and
[fct-components-inventory.md](fct-components-inventory.md).

| Old | New | Notes |
|---|---|---|
| `el-button` | `fct-button` | `type`, `size` (`small`, `x-small`), `plain`, `text`, `link`, `loading`; `tag="a"` + `href`. |
| `el-input` | `fct-input` | `type`: `text`, `password`, `textarea`, `email`, `url`. |
| `el-input-number` | `fct-input type="number"` | The stepper. `:controls="false"` = a plain box; with `precision` the box rounds. |
| `el-select` + `el-option` / `el-option-group` | `fct-select :options` | `[{label, value, disabled}]` or groups `[{label, options}]`; `#option` slot gets `{ option }`. |
| `el-checkbox`, `el-checkbox-group`, `el-radio`, `el-radio-group`, `el-radio-button` | `fct-choice` | No `options`: one checkbox (`true-value`/`false-value`). `options`: a group. `type="radio"`, `button` for segments; `#option` slot. |
| `el-switch` | `fct-switch` | `active-value`, `inactive-value`, `active-text`, `loading`. |
| `el-date-picker` | `fct-date-picker` | `type`: `date`, `datetime`, `daterange`. |
| `el-dropdown` + `-menu` / `-item` | `fct-dropdown :items` | `[{command, label, icon, disabled, danger, divided}]`; `@command`; `#item` slot gets `{ item }`; trigger in the default slot. |
| `el-tooltip` | `fct-tooltip` | `content`, `placement`, `trigger`. No `popper-class` / `effect`. |
| `el-popover` / `el-popconfirm` | `fct-popover` / `fct-popover confirm` | `#reference`; confirm: `title`, button texts, `confirm-button-type`, `@confirm`. |
| `el-dialog` / `el-drawer` | `fct-dialog` / `fct-dialog drawer` | `v-model`, `title`, `width` (also the drawer's size), `#footer`. |
| `el-table` / `el-table-column` | `fct-table` / `fct-table-column` | `:loading` instead of `v-loading`. The cell slot gives `{ row, index }`. Column `type` is `''` or `expand`. |
| `el-skeleton` / `el-skeleton-item` | `fct-skeleton` / `fct-skeleton variant="p"` | `rows`, `animated`; default slot = custom layout. |
| `el-progress` | `fct-progress` | `percentage`, `show-text`, `stroke-width`, `status`. |
| `el-form-item label` around an input | Field props on the input | `label`, `tooltip`, `required`, `help`, `validation-errors` + `field-key`. No form component. |

Field props work on `fct-input`, `fct-select`, `fct-choice`, `fct-switch` and `fct-date-picker`. With none set the
input renders alone; with a label, the label's `for` points at the input. Set `disabled` on each input (there is no
form-wide `disabled`). Core's `Field.vue` draws the wrapper; it is core-internal, so add-ons use the props, never
the file.

```vue
<fct-input v-model="apiKey" type="password" :label="translate('API key')" required
           :help="translate('From your carrier dashboard')" :validation-errors="errors" field-key="api_key"/>
<fct-select v-model="mode" :label="translate('Mode')" :options="[{label: translate('Test'), value: 'test'}, {label: translate('Live'), value: 'live'}]"/>
```

**Still `el-*`** (no `fct-*` name yet; keep them): `el-breadcrumb`, `el-tag`, `el-alert`, `el-tabs`, `el-icon`,
`el-empty`, `el-timeline`, `el-steps`, `el-tree-select`, `el-upload`, `el-color-picker`, and forms that need Element
Plus validation (`rules` / `validate()`) or side labels (`el-form` + `el-form-item`). Why: add-ons use them once
or never (one `el-tag` and one `el-timeline` in Pro), or `@fluent-cart/ui` already covers them (`Alert`,
`EmptyState`, `DynamicIcon`, `Page` breadcrumbs); validation forms rely on Element Plus's rules. A name is added
when an add-on needs one.

## 2. Add-ons that already have Vue screens

Audited 2026-11-08 on each plugin's checked-out branch.

| Plugin | How it loads | Legacy to migrate | Action |
|---|---|---|---|
| **fluent-cart-pro** (57 .vue) | Import map for licensing and reports; its own `createApp` only for onboarding (outside the FluentCart admin, out of scope) | `Card.Header` 66 (25 with `border_bottom`), hand-written `fct-card-header-title` 11, `single-page-header` 6, `fct-admin-sidebar` 5, `<Empty>` 15, `<el-empty>` 5, `summary-item` 2, ECharts in 24 places | Done in Pro #570. |
| **fluent-cart-customer-rights** (3 .vue) | Import map, `MIN_MODULE_API = 3` | `<Empty>` ×1 (`WithdrawalRequestTable.vue:267`) | Done in #15; update card in #16. |
| **shipping-for-fluent-cart** (3 .vue) | Import map, `MIN_MODULE_API = 3` (carrier render sites) | None; `ShippoConnection.vue` hand-builds a tab list (`fct-tax-class-tabs`) that `FluidTab` could replace | Update notice in #36. |
| **fluent-cart-migrator** (8 .vue) | Import map, `MIN_MODULE_API = 1` | None (uses only `DynamicIcon`) | None for the layout components. |
| eu-withdrawal, shipping-connector, page-history, postcode-autofill, bricks/divi/elementor blocks | No admin Vue | — | None. |
| Gateway add-ons (Square, Paystack, Flutterwave, SSLCommerz, Razorpay, Airwallex, Mercado Pago) | No admin Vue; settings come through core's payment field renderer | — | None. Their own payment webhooks are unrelated to #3553. |

### `fct-*` migration status

| Plugin | PR (all **open**) | Gate |
|---|---|---|
| fluent-cart-pro | #577: licensing, reports, and the runtime string templates (R2 storage settings, portal saved payment methods, integration templates) | Module screens already need API 3. The string templates compile in the browser and cannot fall back to a bundle, so Pro gates them through `CoreCompat`: below API 3, R2 and the integration fields show an "Update FluentCart" notice instead, and the portal Payment Methods section is not added. Raise `FLUENTCART_MIN_CORE_VERSION` when the release version is known. |
| fluent-cart-customer-rights | #19: withdrawals table | Already `MIN_MODULE_API = 3`; the update card covers API 1–2. |
| shipping-for-fluent-cart | #39: connection cards | Already `MIN_MODULE_API = 3`; the carrier-settings notice covers older cores. |
| fluent-cart-migrator | fluent-cart/fluent-cart-migrator#18 | Raises `MIN_MODULE_API` 1 → 3. On FluentCart 2.3.0 (API 2) its screen is hidden until the release ships. |

Old-core fallback bundles (the "Update FluentCart" card) load on API 1–2, where `fct-*` does not exist: build them
without `fct-*` tags, as before.

### The version gate

An add-on that imports `Page` (or any new name) from `@fluent-cart/ui` **fails to load on an older FluentCart**:
a missing named import breaks the whole ES module. The next FluentCart release (with #3550, #3552, #3554) sets module API 3, and
`tests/js/admin-module-import-map.test.js` fails if the API drops below 3 while those names are exported.

Never load the screens on a FluentCart that is too old, and never leave the admin with nothing. What to show:

| The add-on needs | FluentCart too old is | Show |
|---|---|---|
| API 3 | API 1–2 | Keep the menu item. Load a small fallback bundle that registers the same routes and shows an "Update FluentCart" card. Build it **only from names FluentCart 2.2.0 (API 1) exports**, and add a test that checks the built file against that list. Copy from Pro `resources/licensing/core-update/` or Customer Rights `resources/admin-modules/core-update/`. |
| API 4 or later | API 3 up to one below the add-on's minimum | The same fallback bundle, but import `CoreUpdateCard` from `@fluent-cart/ui` instead of a copy. |
| API 4 or later | API 1–2 | A WordPress admin notice. The `CoreUpdateCard` fallback cannot load there, because API 1–2 does not export it. |
| anything | no `FLUENTCART_MODULE_API` | Below every supported FluentCart: register nothing, show a WordPress admin notice. |
| a render site inside a FluentCart screen (e.g. shipping carrier sections, API 3) | below that | The screen's PHP fallback fields, with a `notice` field at the top (shipping #36). |

```php
// The lowest module API whose names this add-on imports (3 for the layout components).
const MY_ADDON_MIN_MODULE_API = 3;
// The lowest API the fallback bundle loads on: 1 for a self-built card, 3 if it imports CoreUpdateCard.
const MY_ADDON_FALLBACK_MODULE_API = 1;

// Add-ons load before fluent-cart.php, so check the constant on plugins_loaded, not at file load.
add_action('plugins_loaded', function () {
    if (!defined('FLUENTCART_MODULE_API') || FLUENTCART_MODULE_API < MY_ADDON_FALLBACK_MODULE_API) {
        add_action('admin_notices', 'my_addon_core_too_old_notice');
        return;
    }
    add_action('fluent_cart/loading_app', function () {
        $bundle = FLUENTCART_MODULE_API >= MY_ADDON_MIN_MODULE_API ? 'my-addon' : 'my-addon-update';
        // enqueue $bundle
    });
});
```

The card's text: a title ("Update FluentCart to manage …"), why ("This version of … needs a newer FluentCart."),
and a note only when it is true ("Customers can still … in the meantime."). Check the note against the PHP: which
hooks and routes load without the admin screen.

### The reverse: new FluentCart, old add-on

FluentCart only adds names to `@fluent-cart/*`; it never removes or renames one (`Empty`, `Heading`,
`PageHeading` stay), and the import-map test fails if a name a shipped add-on imports goes missing. So an
add-on that is not updated keeps working on a new FluentCart, with its old look. Checked in the browser on
2026-11-08: FluentCart `develop` (then API 5, now 3) with Pro `develop` before #570, Customer Rights before #15 (API 3,
`Empty`) and Shipping `develop` before #36 — every screen loaded with no errors.

Before a FluentCart release, keep it that way: no export removed, no public `fct-*` class renamed.

### Steps to migrate an add-on

1. Pick its minimum API (3 if it imports a layout component or writes a `fct-*` tag) and add the fallback from the
   table above in the same change. The fallback bundle uses no `fct-*` tags.
2. Map each old pattern with the tables in section 1, `<el-*>` → `fct-*` included (`fct-*` tags need no import).
   Import components only from `@fluent-cart/ui`; keep `vue`/`echarts` imports as they are (the build config maps
   them to FluentCart's copies). FluentCart's `vue` does not export `h`: write `.vue` files.
3. Keep the plugin's own classes on the components; move screen-only CSS to the plugin's prefixed classes and
   the `--fct-*` variables.
4. Build, then check the built files: `from"` should show only `@fluent-cart/…` and the plugin's own chunks.
5. Before/after screenshots of every changed screen, light and dark (see section 5 for the method), and the
   fallback on a too-old FluentCart (set `FLUENTCART_MODULE_API` lower in a local copy; put it back after).
6. Run the plugin's tests; for Pro also FluentCart's import-map test.

## 3. Open PRs that touch admin screens

Scanned 2026-11-08 (still open at the end of the day): 33 open PRs changed `.vue` or SCSS (30 core, 3 Pro). Six need something.

| PR | What | Needs |
|---|---|---|
| Pro #489 (Order Bump screens move to Pro, pairs with core #3218) | Adds `<Empty>` ×3 and `single-page-header` ×3 — code moved from core, not new design | Migrate in a follow-up after #489 + #3218 merge (`EmptyState`, `Page`), or in #489 if it is reopened |
| core #1367 (draft, stale since March) | `Card.Header` ×2, `SettingsHeader` ×2, `setting-wrap` ×3 | If revived: `SettingsPage` + `Section` + `SettingRow` |
| core #1364 (draft, stale) | `fct-admin-sidebar` ×1 | If revived: `DetailLayout` |
| core #3294 (cart drawer settings) | Edits `setting.scss` | Rebase after #3550 |
| core #3343 (dark-mode contrast) | Edits `EditEmailNotification.vue` | Rebase after #3550 (file was migrated; reapply the contrast change to the new markup) |
| core #1365 (draft, stale) | Edits `CheckoutFields.vue` | Rebase if revived |

No action: core #3544, #3543, #3542, #3453, #3435, #3395, #3278, #3267, #3266, #3265, #3253, #3218, #3111,
#3086, #2657, #2646, #2485, #2368, #2120, #1953, #1532, #1408, #1369, #1368, #1366, #1363, #1233; Pro #538, #383.
#2368 (webhook events) shares no files with #3553.

## 4. Core screens still to migrate

In this order; one PR per area, each with before/after screenshots.

1. **Shipping** (7 screens) and **Tax** (3) — still on `SettingsHeader`. Move them to `SettingsPage`; Tax gets
   `SettingRow layout="toggle"` for its "Enable Tax" row. Delete `SettingsHeader.vue` once Reports (1 use) moves.
2. **Orders, Customers, Subscriptions** — `DetailLayout`, `KeyValueList` (order summary, UTM details), `Title`
   for sidebar headings.
3. **Products** — product edit page (`Page`, `DetailLayout`, sidebar `KeyValueList`, variation empty states).
4. **Reports and Dashboard** — `StatGrid`/`StatTile` for both stat-tile systems, `Section` for chart cards.
5. **Cleanup** — remove `ContentCard`, `ReportCard`, `SectionFul` and duplicate SCSS; deprecate `Heading`,
   `PageHeading`, `Empty` with a dev-only `console.warn`; delete the unused `FormGroup` and `Tab` family.

Left on purpose (see spec): the gateway field renderers (`PaymentComponet/Renderer.vue`,
`StorageComponent/Renderer.vue`), the shared form renderer's "Features & addon" rows, tables and tag lists with
their own drag code. `SettingRow` gaps (`required`, centring, no-divider) wait for a real use — spec, SettingRow.

## 5. Rules for every change (review checklist)

- [ ] New screens and changed screens use the components; no new `fct-setting-form-row`, `single-page-header`,
      `fct-admin-sidebar`, `<Empty>`, `<el-empty>` or hand-written `fct-card-header-title`.
- [ ] No new `<el-*>` tag that has a `fct-*` name (section 1); field props instead of `el-form-item`.
- [ ] The screen's own classes stay on the components; nothing deleted that a test, SCSS or JS still selects.
- [ ] `translate('literal')` only — never a variable (the map scanner can't see it, and the lint doesn't catch it).
- [ ] Money in cents; display with `CurrencyFormatter.formatFixed`.
- [ ] A new public `fct-*` class or `@fluent-cart/ui` name is grepped across core, Pro and add-ons first.
- [ ] Before/after screenshots, light and dark; `npm test -- js` and `npm test -- wp-cli` green (the one REST
      smoke case `customer-profile/orders//billing-address` fails on `develop` too, from local data).
- [ ] Add-on change: minimum API raised and the too-old fallback (update card or notice) added in the same change.
- [ ] Nothing removed from `@fluent-cart/*` and no public `fct-*` class renamed (old add-ons keep working).

### Gotchas we hit

- `npm run build` switches `config/app.php` to production and rewrites a line in `vendor/composer/autoload_*.php`:
  never commit those; `npm run dev` switches back.
- The built file names have no hash: after a build, clear the browser cache or reload with cache disabled, or
  you test the old code. Navigating to the same URL with only a different `#` does not reload.
- Screenshots: use a new browser context with `deviceScaleFactor: 2` (a CDP override resets on reload), set
  `localStorage.fluent_theme_mode` before load for light/dark, and scroll the element to 140px below the top —
  FluentCart's sticky header covers the first ~96px.
- Tailwind v4: `theme('spacing[7.5]')`, not `theme('spacing.7.5')`; the spacing scale stops at 18 (no `w-24`).
- `.fct-card p` sets a dark-mode text colour; a single-class colour rule loses to it (use two classes).
- `el-switch` puts `aria-describedby` on its wrapper, not the input: the label names the switch, the
  description is not announced.
- `CurrencyFormatter.formatNumber` trims zeros ("$2", "$487.5"); `formatFixed` shows "$2.00".
