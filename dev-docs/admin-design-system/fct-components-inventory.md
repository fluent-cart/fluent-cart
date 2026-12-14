# `fct-*` components: Element Plus inventory

Status: batches 1 and 2 built (`FLUENTCART_MODULE_API` 3, `resources/admin/Bits/Components/Fct/`). Add-on migrations not started.

## Goal

Add-ons must not depend on Element Plus. Core registers its own components under the `fct-` prefix
(`<fct-input>`, `<fct-table>`, `<fct-table-column>`), the same way it registers Element Plus today. Each one
wraps Element Plus at first. When core changes the UI library, only the inside of the `fct-*` components
changes, and every add-on keeps working.

This holds only if the `fct-*` API is ours. Every prop, event, slot, slot field, ref method and CSS class an
add-on uses is part of the contract and must survive the library swap. This file lists what the add-ons use
today, so the first `fct-*` API supports exactly that and nothing more.

## How add-ons get Element Plus today

- `resources/admin/bootstrap/app.js` calls `app.use(ElementPlus, {locale})`. That registers every component
  under its own name.
- An add-on adds its screens to core's router through the `fluent_cart_routes` JS filter. The screens render
  inside core's app.
- The add-on template writes `<el-table>` with no import. Vue's `resolveComponent('el-table')` finds core's copy
  at render time.
- Nothing versions or tests these names. `FLUENTCART_MODULE_API` and
  `tests/js/admin-module-import-map.test.js` cover only `@fluent-cart/*` exports.

## Scope: where add-on templates render

| Surface | Renders in | Files | In scope |
|---|---|---|---|
| Pro `resources/licensing/`, `resources/reports/` (module build) | core admin app | 45 `.vue` | Yes |
| Customer Rights `resources/admin-modules/` | core admin app | 1 `.vue` with `el-*` | Yes |
| Shipping `resources/admin/components/` (carrier render sites) | core admin app | 2 `.vue` with `el-*` | Yes |
| Pro `app/Modules/StorageDrivers/R2/VueTemplates/SettingsPage.vue`, `app/Modules/Integrations/WebhookConnect.php`, `WPUserConnect.php` (`render_template`) | core admin app, compiled from a string in the browser | 3 | Yes. These cannot import anything, so only global registration reaches them. |
| Pro `app/Modules/SavedPaymentMethods/VueTemplates/PaymentMethodsSection.vue` | core **customer portal** app, compiled from a string | 1 | Yes. The portal has its own registry: `resources/public/customer-profile/mixin/useElementPlusComponents.js`. |
| Pro `resources/admin/onboarding/` | Pro's own Vue app with its own Element Plus copy | — | No. A core swap does not touch it. |
| Pro `resources/admin/app.js`, `resources/scss/admin.scss` | Pro's own app | — | No. No PHP enqueues them, so they look dead (see Findings). |

Data: `origin/develop` of fluent-cart-pro, fluent-cart-customer-rights and shipping-for-fluent-cart. Every
template was parsed with `@vue/compiler-dom`, so the counts are real tags and attributes, not grep matches.

## Totals (in-scope surfaces)

| Repo | `<el-*>` uses | Distinct tags | Files |
|---|---|---|---|
| Pro | 415 | 34 | 49 |
| Customer Rights | 20 | 6 | 1 |
| Shipping | 13 | 4 | 2 |
| **All add-ons** | **448** | **34** | **52** |

Core itself (for the swap, not the `fct-*` contract): 4,020 `<el-*>` uses (60 tags, 446 files) in
`resources/admin`, 160 uses (26 files) in `resources/public`, 1,645 `.el-*` CSS references, and about 20 files
that import from `element-plus` directly (`utils/Notify.js`, `utils/Message.js`, `utils/Confirmation.js`,
`Bits/common.js`, `term-products.js`, the Elementor editors, the portal's `Start.js` and others). Core must move
to `fct-*` too before the swap, but tags that no add-on uses don't need a public `fct-*` name.

## The 14 components

Few names on purpose: one component per kind of control, configured by props.

| Component | Replaces | Main props |
|---|---|---|
| `fct-button` | `el-button` | `type`, `size`, `disabled`, `loading`, `plain`, `text`, `link`, `tag`/`href` |
| `fct-input` | `el-input`, `el-input-number` | `type` (`text`, `password`, `textarea`, `number`); number: `min`, `max`, `step`, `precision`, `controls`, `controls-position` |
| `fct-select` | `el-select`, `el-option`, `el-option-group` | `options` (`[{label, value, disabled}]` or groups `[{label, options}]`), `filterable`, `clearable`, `remote` |
| `fct-choice` | `el-checkbox`, `el-checkbox-group`, `el-radio`, `el-radio-group`, `el-radio-button` | no `options`: one checkbox (`true-value`/`false-value`); `options`: a group; `type="radio"`; `button` |
| `fct-switch` | `el-switch` | `active-value`, `inactive-value`, `active-text`, `loading` |
| `fct-date-picker` | `el-date-picker` | `type` (`date`, `daterange`), placeholders, `shortcuts`, `size` |
| `fct-dropdown` | `el-dropdown`, `-menu`, `-item` | `items` (`[{command, label, icon, disabled, danger}]`), `trigger`, `placement`; event `command` |
| `fct-tooltip` | `el-tooltip` | `content`, `placement`, `trigger` |
| `fct-popover` | `el-popover`, `el-popconfirm` | `placement`, `width`, `trigger`, `#reference`; `confirm` + `title`, button texts, event `confirm` |
| `fct-dialog` | `el-dialog`, `el-drawer` | `v-model`, `title`, `width`, `#footer`; `drawer` slides it in from the side |
| `fct-table`, `fct-table-column` | the same | `data`, `loading`, `default-sort`; column `prop`, `label`, `sortable`, `type="expand"`/`"selection"`, slot `{ row, index }` |
| `fct-skeleton` | `el-skeleton`, `el-skeleton-item` | `rows`, `animated`; `variant="p"` for one bar; default slot = custom layout |
| `fct-progress` | `el-progress` | `percentage`, `show-text`, `stroke-width` |

Every input (`fct-input`, `fct-select`, `fct-choice`, `fct-switch`, `fct-date-picker`) also takes the field props:
`label`, `tooltip`, `required`, `help`, `validationErrors` + `fieldKey`.

## Element Plus usage the API is based on

The counts are uses. "Values" lists the static values seen. This is the minimum API each `fct-*` component must
support. Anything not listed is not part of the first API.

### Data display

**`el-table` → `fct-table`** (19 uses, 16 files: Pro, Customer Rights)
- Props: `data` ×19, `default-sort` ×3, `row-class-name` ×1, `size="small"` ×1, `stripe` ×1, `row-key` ×1 (a function).
- Slots: `#empty` ×10.
- Ref: Pro `ProductLicenseSettings.vue` sets `ref="elTable"` but never calls a method on it.
- CSS: Customer Rights `WithdrawalRequestTable.vue` styles `.el-table__expand-icon` and `.el-table__expand-column`.
- Directive: Customer Rights `WithdrawalRequests.vue` uses `v-loading` (the only `v-loading` in the add-ons).

**`el-table-column` → `fct-table-column`** (105 uses, 16 files)
- Props: `label` ×101, `width` ×56, `min-width` ×43, `prop` ×28, `sortable` ×20, `sort-method` ×14, `align="right"` ×5,
  `type` ×2 (`expand`, `selection`), `header-align="right"` ×1, `fixed` ×1.
- Slots: `default` ×79, `#header` ×1.
- Slot data: only `row` is read (`scope.row` ×151, `props.row` ×8). `$index`, `column` and `store` are never read.
  So the add-on slot contract could be `{ row }`; core reads the index too, so the slot gives `{ row, index }`.

**`el-skeleton` → `fct-skeleton`** (44 uses, 32 files) — props `animated` ×44, `rows` ×35; slot `#template` ×9.

**`el-skeleton-item` → `fct-skeleton variant="p"`** (32 uses, 6 files) — prop `variant="p"` ×9, misspelled `varient="p"` ×22 (see Findings).

**`el-progress` → `fct-progress`** (5) — `percentage`, `show-text`, `stroke-width`.

**`el-tag` → `fct-tag`** (1) — `size="small"`, `type="info"`. Core already has `Badge` in `@fluent-cart/ui`; check whether it covers this one use before adding a component.

**`el-timeline` / `el-timeline-item`** (1 each) — item props `timestamp`, `placement`, `color`.

### Form controls

**`el-button` → `fct-button`** (64 uses, 19 files: all three add-ons, admin and portal)
- Props: `size="small"` ×32, `disabled` ×22, `type` ×21 (`primary`, `danger`), `loading` ×12, `aria-label` ×6, `text` ×4,
  `link` ×4, `plain` ×3, `title` ×1, `tag="a"` with `href`/`target`/`rel` ×1, `aria-expanded`/`aria-controls` ×1.
- Events: `click` ×54.
- Ref: Shipping `ShippoConnection.vue` focuses `cancelEl.value.$el`. The root element must stay the native
  `<button>` (or `<a>` with `tag="a"`), and ARIA attributes must land on it.

**`el-input` → `fct-input`** (29 uses, 9 files: admin and portal)
- Props: `placeholder` ×26, `size="small"` ×5, `disabled` ×5, `type` ×5 (`number`, `textarea`, `password`), `autocomplete` ×4,
  `id` ×2, `show-password` ×2, `min` ×2, `rows` ×2, `spellcheck` ×2, `maxlength` ×2, `aria-label` ×2, `clearable` ×1,
  `readonly` ×1, `aria-describedby` ×1.
- Events: `click` ×6, `input` ×4, `clear` ×1. `v-model` ×29.
- `id`, `aria-*` and `autocomplete` must reach the native `<input>`, not the wrapper.

**`el-input-number` → `fct-input type="number"`** (2, 1 file) — `min`, `controls-position="right"`; events `change`, `keyup`; slots `#decrease-icon`, `#increase-icon`.

**`el-select` → `fct-select`** (11 uses, 10 files)
- Props: `aria-label` ×5, `size="small"` ×4, `placeholder` ×4, `clearable` ×3, `filterable` ×3, `disabled` ×2,
  `remote` + `remote-method` + `loading` ×1.
- Events: `change` ×3, `visible-change` ×1, `click` ×1. `v-model` ×9 (plus 2 `:model-value` + `@update:model-value`).

**`el-option` / `el-option-group` → `fct-select` `options`** (13 / 3) — `label`, `value`; group `label`.

**`el-checkbox` → `fct-choice`** (3: admin and portal) — `size="small"`, `v-model`.

**`el-switch` → `fct-switch`** (4) — `active-value="yes"` ×3, `inactive-value="no"` ×3, `active-text` ×2, `loading`, `disabled`,
`size`, `aria-label`; event `change` ×2; `v-model`.

**`el-radio-group` → `fct-choice type="radio"`** (6) — `size="small"`, `aria-label`, `v-model`.
**`el-radio` → `fct-choice` `options`** (6) — `value`; event `click` ×2.
**`el-radio-button` → `fct-choice` `button`** (7) — `value`.

**`el-date-picker` → `fct-date-picker`** (3, 2 files) — `type` (`daterange`, `date`), `placeholder`, `default-value`,
`range-separator`, `start-placeholder`, `end-placeholder`, `unlink-panels`, `clearable`, `shortcuts`; event `change` ×3; `v-model`.

**`el-form` / `el-form-item` → no component** (2 / 22, 4 files) — `label` ×15, slot `#label` ×6, `label-position="top"`,
`disabled`. No `rules` and no `validate()` anywhere in the add-ons. Each `fct-*` input takes its own field props instead
(see Batch 2 decisions).

### Overlays

**`el-tooltip` → `fct-tooltip`** (17, 14 files) — `content` ×17, `placement="top"` ×17, `popper-class="fct-tooltip"` ×14, `trigger` ×5, `effect="dark"` ×1.
Recommendation: make `fct-tooltip` the default class inside the component and leave `popper-class` out of the API.

**`el-popover` → `fct-popover`** (3) — `placement`, `width`, `trigger="click"`, `popper-class` ×1; slot `#reference`.

**`el-popconfirm` → `fct-popover confirm`** (7, 5 files: admin and portal) — `title`, `confirm-button-text`, `cancel-button-text`,
`width`, `confirm-button-type="danger"`, `popper-class` ×1 (portal scope class); event `confirm` ×7; slot `#reference` ×7.

**`el-dialog` → `fct-dialog`** (3: admin and portal) — `title`, `append-to-body`, `close-on-click-modal`,
`close-on-press-escape`, `show-close`, `before-close`, `width`; events `opened`, `closed`; `v-model`; slot `#footer`.
CSS: Pro `resources/public/customer-profile/saved-payment-methods.scss` styles `.el-dialog`.

**`el-drawer` → `fct-dialog drawer`** (1) — `size` (now `width`), `title`, `v-model`.

**`el-dropdown` → `fct-dropdown`** (2) — `trigger="click"`, `popper-class="fct-dropdown"`, `placement="bottom-end"`; event `command`; slot `#dropdown`.
**`el-dropdown-menu`** (2), **`el-dropdown-item`** (3) — `command`; event `click` ×1.

### Map to something that already exists, not a new `fct-*`

- **`el-alert`** (2) — `title`, `type` (`warning`, `info`), `show-icon`, `closable`. `Alert` in `@fluent-cart/ui` already
  covers this (`type`, `content`, `icon`, `closable`).
- **`el-row` / `el-col`** (5 / 19, 4 files) — `gutter`; `lg`, `md`, `xs`. Grid layout only. Replace with Tailwind grid
  classes or `StatGrid`; don't wrap.
- **`el-icon`** (1) — wrapper for one icon. Use `DynamicIcon`.

## Other parts of the contract

| What | Where | Note |
|---|---|---|
| `v-loading` directive | Customer Rights `WithdrawalRequests.vue` | Element Plus registers it with `app.use`. Needs an `fct` equivalent (`v-fct-loading`) or a `loading` prop on `fct-table`. |
| `.el-*` classes on native elements | Pro and Customer Rights `core-update/CoreUpdate.vue` (`el-button el-button--primary`) | Leave as is. That bundle only loads on cores older than API 5, which still ship Element Plus. |
| `.el-*` size classes on `el-*` tags | Pro `LicenseInformation.vue` (`el-input--x-small`, `el-button--x-small`), `PlanChanger.vue` (`el-button--x-small`; `el-form--label-top` on a plain `<div>`), `LicenseStatistics.vue` (`el-range-editor--x-small`, `el-select--x-small`) | Implies an `x-small` size. Decide whether `fct-*` supports `size="x-small"` or the screens drop it. |
| `.el-*` selectors in add-on CSS | Customer Rights `WithdrawalRequestTable.vue` (table expand, `.el-button`); Pro `saved-payment-methods.scss` (`.el-dialog`) | Move them to `fct-*` classes the components render. |
| `el-alert` classes in PHP markup | Customer Rights `app/Services/Settings.php` (`el-alert el-alert--info is-light` in an `html` settings field) | Not Vue. Switch to `fct-alert fct-alert-info`. |
| `.el-*` selectors in tests | Shipping `tests/js/*Connection.test.js` (`.el-skeleton`), Customer Rights `tests/browser/admin/withdrawals/table.test.mjs` (`.el-table__row`) | Update with the migration. |
| `@element-plus/icons-vue` | Pro `Licenses.vue`, `ViewLicense.vue`, `ActivatedSiteInformation.vue` (bundled, `BUNDLED_PACKAGES`) | Not a core dependency. No add-on uses the icons core registers globally. |
| `$message` / `$notify` / `$confirm` / `ElMessage` | — | No add-on uses them. They use `Notify` and `$confirm` from `@fluent-cart/ui`, which only need new internals at the swap. |

## Findings (not fixed here)

1. Pro writes `varient="p"` on `el-skeleton-item` 22 times (LicenseStatLoader, LicensesLoader, LicensesLoaderMobile,
   SingleLicenseLoader, SitesLoader, SitesLoaderMobile). Element Plus ignores the misspelled prop, so those items
   render the default variant. Fix during migration (`variant="p"`).
2. Pro `resources/admin/app.js`, its `routes`, `Application.vue`, `Components/Dashboard.vue`, `Pieces/*`, and
   `resources/scss/admin.scss` (`vendor.scss`) are built but no PHP file enqueues them. They look like dead code.
3. Pro's main `vite.config.mjs` uses `ElementPlusResolver`, so its own entries (onboarding, and the dead app above)
   bundle their own Element Plus copy.

## Proposed batches

1. **Batch 1, simple controls (built):** `fct-button`, `fct-input`, `fct-select`, `fct-choice`, `fct-switch`,
   `fct-tooltip`, `fct-popover` (with `confirm`), `fct-skeleton`, `fct-progress`. Registered on the admin and the
   portal app. Ships in `FLUENTCART_MODULE_API` 3. Guard test: the registered `fct-*` list may only grow.
2. **Batch 2, heavy (built):** `fct-table` / `fct-table-column`, `fct-dialog` (with `drawer`), `fct-dropdown`,
   `fct-date-picker`, and field props on every input (no form component).
3. **Add-on migration:** one PR per add-on, using the existing "Update FluentCart" fallback for cores below API 3.
4. **Core migration**, screen by screen.
5. **Swap:** rewrite the inside of each `fct-*` component. Keep the `el-*` registration for one or two releases with a
   deprecation warning for third-party plugins, then remove it.

## Batch 1 decisions

- Each `fct-*` component declares the props, events and slots listed above, and nothing else.
- Each component maps its own declared props onto Element Plus and passes nothing else
  (`inheritAttrs: false`). Only `class` and `style` are forwarded, for layout classes (`fct-button` and `fct-input` also pass `data-*` hooks). HTML attributes
  add-ons use are declared props too: `aria-label` (button, input, select, switch, radio group),
  `aria-expanded`/`aria-controls`/`title`/`href`/`target`/`rel` (button), `id`/`autocomplete`/`spellcheck`/
  `maxlength`/`min`/`aria-describedby` (input). An undeclared attribute is ignored.
- `size`: `''`, `small`, and `x-small` on button, input and select. `x-small` maps to core's existing
  `el-*--x-small` styles, since Element Plus has no such size.
- `fct-tooltip` always uses core's `fct-tooltip` popper class; it has no `popper-class` or `effect`.
- No root `fct-*` CSS class yet: `.fct-input`, `.fct-button` and `.fct-tooltip` are already used by
  the block editor and core's tooltips. Pick a free class name when add-on CSS moves off `.el-*`.
- Not exported from `@fluent-cart/ui`: templates resolve the global names, and an export would pull
  Element Plus into the shared `module-ui` entry.

## Batch 2 decisions

- `fct-table` has a `loading` prop instead of the `v-loading` directive. Customer Rights puts `v-loading` on its
  own table wrapper, so it passes `:loading` down to `fct-table`.
- `fct-table-column`: `type` is `''`, `expand` or `selection` (core uses selection columns; add-ons did not). The cell slot gets `{ row, index }` (core reads the row index). A class on the column becomes
  the cells' `class-name`.
- No `fct-form` / `fct-form-item`. Every input (`fct-input`, `fct-select`, `fct-choice`, `fct-switch`,
  `fct-date-picker`) takes the field props core screens use today:
  `label`, `tooltip`, `required` (core's `LabelHint`: label, info-icon tooltip, `*` after the label), `help`
  (a `form-note` line) and `validationErrors` + `fieldKey` (core's `ValidationError`, with the REST error object).
  With none of them set the input renders alone. The label's `for` points at the input (an id is generated
  when the add-on passes none); a radio group gets `aria-labelledby`. Same look as a top-aligned form item:
  14px/22px medium label, 8px below. Inputs no longer take a form-wide `disabled`: set it on each input.
  Pro's `#label` slots that hold a copy button (`LicenseInformation.vue`) are page layout, not a field label;
  they become plain markup when Pro migrates.
- `fct-dropdown` always uses core's `fct-dropdown` popper class (core uses it 38 times); it has no `popper-class`.
- `fct-date-picker` `size="x-small"` maps to `el-range-editor--x-small` (range) or `el-input--x-small` (single date),
  the classes Pro sets by hand today. Its root element is Element Plus's, so Pro's
  `$refs.calendar.$el.querySelector('input')` keeps working.
- `fct-dialog`: Element Plus keeps the focus trap, Esc, focus return, `role="dialog"`, `aria-modal` and the
  title as `aria-label`. A replacement library must do the same.
- CSS hooks: an add-on's own `class` reaches the table root and the dialog box, so Pro's portal dialog and Customer
  Rights' table can style their own class instead of `.el-dialog` / `.el-table__*`. Inner parts (the expand icon)
  have no `fct-*` hook yet.

## Open decisions

- Target library. Its features limit what each `fct-*` API can promise (popover positioning, select search, date
  ranges, table sorting). A CSS-only library such as DaisyUI means core builds that behaviour itself.
- Unknown attributes: warn in dev and drop them, or pass them through to the root element? Passing them through lets
  add-ons depend on Element Plus–only props again. Recommendation: pass through only `id`, `aria-*`, `data-*`,
  `title` and native input attributes; warn on everything else.
- `size`: add-ons use `small` and `x-small` (through classes). Pick the supported set.
- Third-party plugins: they are not in this inventory. The `el-*` grace period covers them.
