# Admin layout design system — spec

Status: layout components merged (core #3550). `fct-*` controls added in core #3568 (open); see [fct-* components](#fct-components).

## Goal

One small set of layout components that core screens and third-party add-ons both build from,
so an add-on screen looks native without copying our CSS. Today every screen hand-builds the same
patterns under its own class names (58 hand-built setting rows, ~40 list items, ~35 empty states,
two stat-tile systems). The full audit is summarised in [Appendix A](#appendix-a-audit-summary).

## Approach (A + C)

- **A — semantic Vue components.** About ten components exported from `@fluent-cart/ui`. Screens
  compose these; there are no layout primitives (Stack/Box). For layouts we did not foresee,
  use Tailwind utilities inside a component's slots.
- **C — documented class contract.** Every component renders stable `fct-*` classes, listed in
  this spec. Non-Vue screens (PHP, other builds) may write the same markup by hand. Only classes
  listed here are public; anything else a component renders is internal and may change.

## Rules

1. **Contextual classes stay.** A `class` on a component lands on its root (Vue attribute
   fallthrough), next to the generic class: `<ListItem class="payment-method-item">` →
   `class="fct-list-item payment-method-item"`. Use the contextual class for screen-specific
   tweaks; never restyle another screen's contextual class.
2. **Class naming.** BEM with the `fct-` prefix, per the project's Vue rules:
   `fct-<block>`, `fct-<block>__<part>`, `fct-<block>--<modifier>`. Card's older hyphen classes
   (`fct-card-header`, `is-small`) stay as they are, because Pro writes them by hand.
3. **Slots over props.** A prop exists only for plain text or a fixed choice. Anything richer is a
   slot. Fixed choices are one enum prop (`size="sm|md|lg"`), not several booleans.
4. **Props are camelCase** in new components. `Card.Header` keeps its snake_case props
   (`border_bottom`, `title_size`) because 114 core files and Pro use them.
5. **Accessibility is built in**, not left to callers: real heading levels, `<ul>` for lists,
   `<dl>` for key-value and stats, labels wired to controls, sections named by their heading.
6. **All visible default strings go through `translate()`.**
7. **Dark mode** is handled inside each component's SCSS (`dark:` variants), never by callers.
8. **Tokens.** Components read the role-named CSS variables in [Tokens](#tokens). Add-ons that
   need custom pieces use the same variables.

## Names and back-compat

Pro already imports `Card` (23 files), `Empty` (14), `PageHeading` (`licensing/Licenses.vue`),
`Heading` (`licensing/components/CustomerLicenses.vue`) and `ChartTab`. Changing how those look or
behave changes Pro's screens, so **existing exports stay untouched**. What Pro relies on, and must
keep working:

- `Card` stays an object with `Container`, `Header`, `Body`, `Footer`. Pro destructures it:
  `const {Container: CardContainer, Header: CardHeader, Body: CardBody} = Card`
  (`licensing/.../_LicenseStats.vue`).
- `Card.Header` props `title`, `title_size="small"` (24 uses), `border_bottom`; slots `#title`
  and `#action`; a `class` or `id` on any part.
- `Empty` props `icon`, `has-dark`, `text`, plus `class="fct-report-empty-state"`.
- **Card's classes are public already.** Pro writes `<h2 class="fct-card-header-title is-small">`
  by hand in 11 report files, and `summary-item` once (`RebuyInsights.vue`). So `fct-card`,
  `fct-card-header`, `fct-card-header-title`, `is-small`, `fct-card-header-actions`,
  `fct-card-body` and `fct-card-footer` join the class contract and keep their current look.
  `Title` replaces the hand-written ones over time. New components get new
names. Adding names is free; removing or renaming one needs a `FLUENTCART_MODULE_API` bump
(currently `3`, `fluent-cart.php`) and an update to `tests/js/admin-module-import-map.test.js`.

| Export | Status |
|---|---|
| `Card` (`Container`, `Header`, `Body`, `Footer`) | **Kept as is.** Low-level card for custom header/body/footer needs. |
| `PageHeading` | Kept; superseded by `Page`. Deprecate after core migrates. |
| `Heading` (grey bar, h2) | Kept; superseded by `Title`/`Section`. Deprecate after core migrates. |
| `Empty` | Kept; superseded by `EmptyState`. Later becomes a wrapper that renders `EmptyState`. |
| `ContentCard`, `ReportCard`, `Section.vue` (unused), `SectionFul` | Not exported. Core-only; removed once their screens migrate. |
| **New:** `Page`, `Section`, `Title`, `List`, `ListItem`, `KeyValueList`, `KeyValue`, `SettingRow`, `StatGrid`, `StatTile`, `EmptyState`, `DetailLayout` | Added to `resources/admin/shared/module-ui.js`. |
| `Alert`, `FormGroup`, `Tab`, `FluidTab` | **Not exported yet.** `Alert`'s close button is a `<div>` with only a click handler, so keyboard users can't reach it; fix that before it becomes public. |

New components live in `resources/admin/Bits/Components/Layout/` and their styles in one file,
`resources/styles/tailwind/layout.scss`, so the look never depends on which other stylesheet loaded
(today `fct-setting-form-row` is styled in `integration.scss`).

---

## Components

### Page

The screen wrapper: header (breadcrumbs, title, status, actions) plus content. Replaces
`PageHeading` and the hand-built `single-page-header` (~16 screens).

| Prop | Type | Default | Notes |
|---|---|---|---|
| `title` | String | — | Rendered as the page's only `<h1>`. Don't use `Page` for a report: the reports bar is that screen's `<h1>`, so a report's own title is an `<h2>`. |
| `description` | String | — | Muted line under the title. |
| `header` | `'default' \| 'bar'` | `'default'` | `bar`: a white full-width strip with a 16px title, as on settings screens (`Modules/Settings/Parts/SettingsPage.vue` uses it). |
| `breadcrumbs` | Array of `{label, to}` | `[]` | Parent pages, outermost first, inside `<nav aria-label="Breadcrumb">`. The title is the last step. 15 of the 20 hand-built detail headers use this trail. |

| Slot | Use |
|---|---|
| `leading` | Before the heading, outside the `<h1>` (e.g. the settings menu toggle). |
| `title` | Replaces the title text (e.g. title + inline badge). Still inside the `<h1>`. |
| `status` | Badges next to the title. |
| `actions` | Buttons, right-aligned; wraps under `md`. |
| default | Page content. |

```html
<div class="fct-page">
  <div class="fct-page__header">
    <div class="fct-page__heading">
      <nav class="fct-page__breadcrumbs" aria-label="Breadcrumb">
        <a class="fct-page__crumb">Order Bumps</a><i class="fct-page__crumb-separator" aria-hidden="true">…</i>
      </nav>
      <h1 class="fct-page__title">Shipping</h1>
      <div class="fct-page__status">…</div>
      <p class="fct-page__description">…</p>
    </div>
    <div class="fct-page__actions">…</div>
  </div>
  <div class="fct-page__body">…</div>
</div>
```

`Page` provides heading level 1 to its children, so a top-level `Section` renders an `<h2>`.

### Section

The default content block. A top-level `Section` is a card with a header; a `Section` inside
another `Section` is a sub-section with no second card, separated by a divider, and its heading is
one level lower. This is the Polaris rule: nesting decides the level, so callers never pick `h2`
vs `h4` by hand.

| Prop | Type | Default | Notes |
|---|---|---|---|
| `title` | String | — | Heading text. Without a title, no header renders. |
| `description` | String | — | Muted text under the title. |
| `size` | `'md' \| 'sm'` | `'md'` | `sm` for sidebars and dense cards (today's `title_size="small"`). |
| `flush` | Boolean | `false` | Body without padding, for tables and lists that touch the edges. |
| `divided` | Boolean | `false` | A line between header and body (today's `Card.Header border_bottom`, 12 of 18 Settings cards). |

| Slot | Use |
|---|---|
| `title` | Rich title (icon, badge). Still inside the heading element. |
| `description` | Rich description (links). |
| `actions` | Header buttons, right-aligned. |
| default | Body. |
| `footer` | Footer bar (top level only). |

```html
<!-- top level -->
<section class="fct-section fct-card" aria-labelledby="fct-section-3">
  <div class="fct-section__header">
    <div class="fct-section__heading">
      <h2 class="fct-title fct-title--md" id="fct-section-3">Zones</h2>
      <p class="fct-section__description">…</p>
    </div>
    <div class="fct-section__actions">…</div>
  </div>
  <div class="fct-section__body">…</div>
  <div class="fct-section__footer">…</div>
</section>

<!-- nested -->
<section class="fct-section fct-section--nested" aria-labelledby="fct-section-4">
  <div class="fct-section__header"><div class="fct-section__heading">
    <h3 class="fct-title fct-title--sm" id="fct-section-4">Defaults</h3>
  </div></div>
  <div class="fct-section__body">…</div>
</section>
```

- The heading id comes from Vue's `useId()` (Vue 3.5.18 is installed).
- Level = injected parent level + 1, capped at `h4`. With no `Page` above it, a top-level
  `Section` starts at `h2`.
- A `Section` with no `title` renders `<div>`, not `<section>`, because an unnamed `<section>` is not
  a landmark and only adds noise.
- The top-level card reuses `fct-card` so it matches every existing card. `Section` vs `Card`:
  use `Section` unless you need a header layout `Section` can't express; then use `Card`.

### Title

A heading where semantics and looks are separate. Replaces `sidebar-title`,
`*-section__title`, hand-written `h3.text-sm font-semibold`, and raw
`h2.fct-card-header-title` (~25 places).

Named `Title` because `Heading` is already exported with a different look and Pro uses it.

| Prop | Type | Default | Notes |
|---|---|---|---|
| `level` | `1–6` | parent level + 1 (min 2) | Which `<h*>` tag. |
| `size` | `'lg' \| 'md' \| 'sm' \| 'xs'` | from level: 2→`md`, 3→`sm`, 4+→`xs` | How it looks only. |

Default slot is the text. Renders `<hN class="fct-title fct-title--{size}">`.

| Size | Look (current equivalent) |
|---|---|
| `lg` | `text-lg font-semibold` (page-section titles) |
| `md` | `text-base font-medium` (today's `fct-card-header-title`) |
| `sm` | `text-sm font-medium` (today's `fct-card-header-title.is-small`) |
| `xs` | `text-sm font-semibold text-system-mid` (today's `sidebar-title`) |

### List and ListItem

Rows with media, title, meta and actions: payment methods, add-ons, carriers, storage drivers,
recent orders, top products, review threads. Replaces `fct-content-card-list-*`,
`fct-report-sold-product-list`, `fct-thread-item` and similar (~40 places).

`List` renders `<ul class="fct-list">`; no props. Rows are separated by dividers.

`ListItem`:

| Prop | Type | Notes |
|---|---|---|
| `title` | String | Main line. |
| `meta` | String | Muted second line. |
| `to` | Object (route) | Makes the title a router link. |

| Slot | Use |
|---|---|
| `handle` | Before the media: the drag handle a `SortableList` hands each row. |
| `media` | Logo, icon or avatar, left (images are 24px high). |
| `title`, `meta` | Rich versions of the props. `meta` is the 14px muted line under the title (the row's description). |
| `badges` | Status badges inline after the title. |
| `aside` | Right-aligned value (price, count, date), before actions. |
| `actions` | Buttons or dropdown, far right. |
| default | Extra content under the meta line (e.g. a description). |

```html
<ul class="fct-list">
  <li class="fct-list-item">
    <div class="fct-list-item__media">…</div>
    <div class="fct-list-item__content">
      <div class="fct-list-item__title">Stripe</div>
      <div class="fct-list-item__meta">Card payments</div>
    </div>
    <div class="fct-list-item__aside">…</div>
    <div class="fct-list-item__actions">…</div>
  </li>
</ul>
```

Whole-row click is not supported: a row with a link title plus action buttons stays keyboard
accessible; a clickable `<li>` does not.

### SortableList

A list the user can reorder by dragging or with the arrow keys. Extracted from the attribute
groups list; used by attribute groups, payment methods and product options.

| Prop | Type | Default | Notes |
|---|---|---|---|
| `modelValue` | Array | — | `v-model`; a new array is emitted on every move. |
| `itemKey` | String \| Function | `'id'` | A field name, or `(item, index) => key` for items without an id yet. |
| `handleLabel` | Function | generic text | `(item) => ` the handle's accessible name, e.g. "Reorder Stripe — drag, or use arrow up and down keys". |
| `disabled` | Boolean | `false` | No drag, no arrow-key moves; the handle shows as disabled. |
| `filter` | Function | — | `(item) => false` hides an item but keeps it in the order (search). |
| `tag` | String | `'ul'` | `ul` gets the `fct-list` styles; use `div` for card-style rows. |

Emits `reorder` with the new array after each drag or arrow-key move; the screen saves it.

Slot `item` gets `{item, index, handle}`. `handle` is a ready component: put `<component :is="handle"/>`
where the row's grip goes (a `ListItem #handle` slot, or inside custom markup). It's a real
`<button>` (`fct-sortable-list__handle`) with the `handleLabel` name; Arrow Up/Down move the row,
focus stays on the handle, and a polite live region says "Moved to position 2 of 3". Enter, Space
and the arrow keys don't reach a clickable row behind it. A `class` set on `SortableList` lands on
the list element, so `.my-list > .my-row` selectors keep matching.

Not for tables, tag lists or grids (attribute terms, pricing rows, option values, the gallery):
those keep their own drag code.

### KeyValueList and KeyValue

Read-only label/value rows: order summary, UTM details, product status sidebar, customer
details. Replaces `fct-admin-summary-item` (styled in `product.scss`, used by Orders) and the
unused `fct-lists` (~15 places).

`KeyValueList` renders `<dl class="fct-kv-list">`.

| Prop | Type | Default | Notes |
|---|---|---|---|
| `layout` | `'row' \| 'stacked'` | `'row'` | `row`: label left, value right. `stacked`: label above value. |

`KeyValue` renders one `<div class="fct-kv"><dt class="fct-kv__label"/><dd class="fct-kv__value"/></div>`
(a `<div>` group inside `<dl>` is valid HTML).

| Prop | Type | Notes |
|---|---|---|
| `label` | String | |
| `value` | String \| Number | Shown as is. Callers format money with `CurrencyFormatter`. |

Slots `label` and default (value) for rich content. An empty value shows `—`, so rows don't
collapse.

### SettingRow

A setting: label and help on the left, control on the right, stacking under `md`. Replaces
`fct-setting-form-row` / `fct-setting-form-content` / `fct-setting-form-fields` /
`fct-inline-tip` (58 places).

| Prop | Type | Notes |
|---|---|---|
| `label` | String | Required. |
| `description` | String | Help text under the label. |
| `error` | String | Shown under the control; adds `fct-setting-field--error`. |
| `layout` | `'columns' \| 'inline' \| 'toggle'` | `columns`: 300px label column, control beside it. `inline`: a lone switch or number box on the right edge, the label takes the rest of the line. `toggle`: a feature switch before its label, with a line saying what the store does now (Reviews, Multi Currency; Tax next). The label stays first in the DOM. |
| `group` | Boolean | Radio/checkbox groups: the row gets `role="group"` with `aria-labelledby` and `aria-describedby`, instead of a `<label for>`. |

| Slot | Use |
|---|---|
| default | The control. Receives `{ id, describedBy }`. |
| `label`, `description` | Rich versions of the props. |

```vue
<SettingRow :label="translate('Origin country')" :description="translate('Used to calculate rates')"
            v-slot="{ id, describedBy }">
  <fct-select :id="id" :aria-describedby="describedBy" v-model="origin" :options="countries"/>
</SettingRow>
```

```html
<div class="fct-setting-field">
  <div class="fct-setting-field__info">
    <label class="fct-setting-field__label" for="fct-setting-7">Origin country</label>
    <p class="fct-setting-field__description" id="fct-setting-7-description">…</p>
  </div>
  <div class="fct-setting-field__control">
    …
    <p class="fct-setting-field__error" id="fct-setting-7-error" role="alert">…</p>
  </div>
</div>
```

`describedBy` lists the description and error ids that exist. Inside a `SettingRow`, leave the `fct-*` field props unset: the row draws the label. `fct-switch` has no `aria-describedby` (Element Plus 2.14 `el-switch` would put it on its wrapper, not its `<input>`), so a switch gets its name from the label but can't take `describedBy`. The label column is 300px (today's
width).

The class is `fct-setting-field`, not `fct-setting-row`: `.fct-setting-row` (`setting.scss`) is
already used by the payment and storage field renderers (`Settings/PaymentComponet/Renderer.vue`,
`Settings/StorageComponent/Renderer.vue`), which draw every gateway's settings, and gateway add-ons
may output it too.

**Deliberately not added yet** (decided 2026-11-08). Adding a prop later doesn't break add-ons;
removing one does, so each waits for a real, live screen:

| Gap | Today | Add it when |
|---|---|---|
| `required` asterisk | Put `<LabelHint :title :required="true"/>` in the `#label` slot. Only the unmounted Webhook screens use this. | The first live screen needs a required setting. Then add `required` (asterisk plus visually hidden "required" text). |
| Centring the control vertically | Not offered: in `columns`, the control aligns to the top so it stays next to its label when the description is long. `inline` and `toggle` already centre a lone control. | Don't add it for `columns`. |
| A row with no divider when other content follows it | Every row except the last draws a divider under it. "Exchange rates from" on Multi Currency stays hand-built for this reason. | A second or third case appears. Then draw dividers only between two adjacent rows (`.fct-setting-field + .fct-setting-field`) instead of adding a prop. Check every screen first: rows split across wrappers (Reviews puts its rows inside an `Animation` after the toggle row) would lose their divider, and the `:has(+ .fct-section--nested)` rule could go. |

### StatGrid and StatTile

Summary numbers on reports and the dashboard. Replaces `fct-report-order-summary > summary-item`
(15 report files) and `fct-dashboard-stat-widget`.

`StatGrid` renders `<dl class="fct-stat-grid">`.

| Prop | Type | Default | Notes |
|---|---|---|---|
| `columns` | Number | auto-fit | Fixed column count on wide screens; replaces `summary-col-N` and `--avg-grid-cols`. |

`StatTile` renders `<div class="fct-stat">` with `<dt class="fct-stat__label">` and
`<dd class="fct-stat__value">`.

| Prop | Type | Notes |
|---|---|---|
| `label` | String | |
| `value` | String \| Number | Preformatted by the caller (money via `CurrencyFormatter`). |
| `icon` | String | `DynamicIcon` name. |
| `loading` | Boolean | Skeleton inside the same box, so loading and loaded tiles match. |

| Slot | Use |
|---|---|
| `trend` | Change indicator, normally the existing `Fluctuation` component. |
| `footer` | Note or link under the value. |

No `el-statistic`: our values arrive preformatted (currency, percentages), and it adds nothing.

### EmptyState

What a screen or section shows with no data. Replaces 4 different approaches (`Empty`,
`el-empty`, and 7+ bespoke classes such as `fct-vat-empty-state`, `fct-packages-empty`).

| Prop | Type | Default | Notes |
|---|---|---|---|
| `variant` | `'empty' \| 'no-results'` | `'empty'` | `no-results` = data exists but a filter hides it. |
| `title` | String | `no-results`: "No results found" | |
| `text` | String | `no-results`: "Try changing or clearing your filters." | |
| `icon` | String | `variant`-based | `DynamicIcon` name. |
| `size` | `'md' \| 'sm'` | `'md'` | `sm` is a compact row for inside a section or table. |

Slot `actions` for the next step ("Add zone", "Clear filters"). Renders
`<div class="fct-empty-state fct-empty-state--{variant} fct-empty-state--{size}">` with `fct-empty-state__icon`,
`__title` (a `Title`), `__text`, `__actions`. The `sm` size shows no illustration unless `icon` is set. Copy guideline: say what will appear here and how to
add the first one.

### DetailLayout

The two-column detail screen: order, customer, product, coupon, subscription. Replaces per-screen
wrappers (`fct-single-order-wrapper`, `fct-single-customer-wrapper`, …) and raw
`div.fct-admin-sidebar` (~11 screens plus their skeleton loaders).

No props. Slots: default (main) and `sidebar`.

```html
<div class="fct-detail-layout">
  <div class="fct-detail-layout__main">…</div>
  <aside class="fct-detail-layout__sidebar" aria-label="Details">…</aside>
</div>
```

The sidebar stacks under the main column below `lg`. Sidebar content uses `Section size="sm"`.

### CoreUpdateCard

The card an add-on shows in place of a screen when FluentCart is older than the screen needs. It names the
installed FluentCart version, gives site administrators an **Update FluentCart** button (to the Plugins page,
filtered to FluentCart), and tells other users to ask an administrator.

| Prop | Type | Default | Notes |
|---|---|---|---|
| `title` | String | required | "Update FluentCart to manage gift wraps". |
| `text` | String | required | Why, in the add-on's words: "This version of Gift Wrap needs a newer FluentCart." |
| `note` | String | `''` | What keeps working meanwhile ("Customer licenses keep working in the meantime."). Leave it out when nothing does. |

Renders `<section class="fct-core-update">` with `__icon`, `__title` (a `Title`), `__text`, `__button`,
`__version` and `__note`. Put it inside the screen's own `Page` so the title stays.

It ships with module API 3, so an add-on can import it only when it needs **more** than API 3: on an API 3+
FluentCart that is too old for the add-on, load a small fallback bundle that renders `CoreUpdateCard` on the
add-on's routes. For FluentCart before API 3 (2.2.x, 2.3.x) the add-on still carries its own copy, built only
from what FluentCart 2.2.0 exports (Pro `resources/licensing/core-update/`, Customer Rights does the same).

### Not new components

These came up 3+ times across core and Pro, but something we already ship covers them. They go
in the developer docs as recipes, not as new exports:

| Pattern | Copies (core + Pro) | Use |
|---|---|---|
| Chart card with a period/type switch in the header | 41 + 9 (`fct-btn-group sm`) | `Section` with the switch in `#actions`; the switch is `ChartTab` or `fct-choice type="radio" button :options` |
| Segmented toggle | 10 + 4 | `fct-choice type="radio" button :options` |
| Copyable value (license key, API key, URL) | 18 + 5 | `KeyValue` with `CopyToClipboard` in its value slot |
| Progress / share bar | 12 + 5 | `fct-progress` |

Below 3 copies, not extracted: timeline (`el-timeline`, 1 in Pro), plan picker, usage-stats panel.

Selector rule: component styles use exact classes, never prefix selectors such as
`[class^="fct-list"]`. Pro has `fct-lists` and `fct-page-loader-header`, which a prefix selector
would catch by accident.

---

## fct-* components

Core's own names for the form and overlay controls (core #3568, `FLUENTCART_MODULE_API` 3). They wrap Element Plus
today; when the library changes, only their inside changes. Core registers them globally on the admin app and the
customer portal app, so templates write the tag with no import. They are not exported from `@fluent-cart/ui`.
Source: `resources/admin/Bits/Components/Fct/`.

`fct-button`, `fct-input`, `fct-select`, `fct-choice`, `fct-switch`, `fct-date-picker`, `fct-dropdown`,
`fct-tooltip`, `fct-popover`, `fct-dialog`, `fct-table`, `fct-table-column`, `fct-skeleton`, `fct-progress`.

- **Only declared props reach the component**, plus `class`, `style`, and `data-*` on `fct-button` and `fct-input`. Any other attribute is dropped, so an
  Element Plus–only prop does nothing. Removing a name or a prop needs a `FLUENTCART_MODULE_API` bump.
- **Field props, not a form.** `fct-input`, `fct-select`, `fct-choice`, `fct-switch` and `fct-date-picker` take
  `label`, `tooltip`, `required`, `help`, and `validation-errors` + `field-key` (the REST error object). With none
  set the input renders alone. There is no `fct-form`; core's `Field.vue` is internal.
- **One component per kind.** `fct-input type="number"` is the stepper (`:controls="false"` = a plain box);
  `fct-select` and `fct-choice` take `options` (`#option` slot); `fct-dropdown` takes `items` (`#item` slot,
  `@command`); `fct-dialog drawer`; `fct-popover confirm`; `fct-skeleton variant`. The table cell slot gives
  `{ row, index }`.
- **Still `el-*`:** breadcrumb, tag, alert, tabs, icon, empty, timeline, steps, tree-select, upload, color-picker,
  and forms that use Element Plus validation or side labels.

Every prop, event and slot, and the decisions behind them: [fct-components-inventory.md](fct-components-inventory.md).

```vue
<fct-input v-model="apiKey" :label="translate('API key')" required :validation-errors="errors" field-key="api_key"/>
<fct-table :data="rows" :loading="loading">
  <fct-table-column :label="translate('Name')" prop="name" sortable/>
  <fct-table-column :label="translate('Status')" v-slot="{ row }">{{ row.status }}</fct-table-column>
</fct-table>
```

## Tokens

The admin has no shared layout variables today (only feature ones such as `--fct-pv-*`). Define
these on `:root` in `layout.scss`, with dark values in one `.fluent_theme_dark` block (the admin's Tailwind dark selector), and use them inside the
new components:

| Variable | Role |
|---|---|
| `--fct-surface` | Card/section background |
| `--fct-surface-subtle` | Header bars, hover rows |
| `--fct-border` | Dividers and card borders (today `gray-divider` / `dark-500`) |
| `--fct-text` / `--fct-text-muted` | Body text / descriptions and labels |
| `--fct-radius` | Card radius |
| `--fct-space-section` | Section padding (today `p-5`, 20px) |
| `--fct-space-row` | Padding between list rows (16px) |
| `--fct-space-stack` | Gap between sections in `Page` and `DetailLayout` (30px, today's card `mb-7.5`) |

Values are taken from the existing Tailwind theme; nothing changes visually. These names are part
of the public contract.

## Example: a complete add-on screen

```vue
<script setup>
import {Page, Section, SettingRow, List, ListItem, EmptyState, translate} from '@fluent-cart/ui';
</script>

<template>
  <Page :title="translate('My Carrier')" :breadcrumbs="[{label: translate('Shipping'), to: {name: 'shipping'}}]">
    <template #actions><fct-button type="primary">{{ translate('Save') }}</fct-button></template>

    <Section :title="translate('Connection')" :description="translate('API credentials')">
      <SettingRow :label="translate('API key')" v-slot="{id, describedBy}">
        <fct-input :id="id" :aria-describedby="describedBy" v-model="apiKey"/>
      </SettingRow>
    </Section>

    <Section :title="translate('Services')" flush>
      <List v-if="services.length">
        <ListItem v-for="service in services" :key="service.id"
                  :title="service.name" :meta="service.eta" class="my-carrier-service"/>
      </List>
      <EmptyState v-else size="sm" :title="translate('No services yet')"/>
    </Section>
  </Page>
</template>
```

## Testing

Logic only, matching the project's test scope:

- `Section`/`Title`: nesting gives h2 → h3 → h4 and stops at h4; an explicit `level` wins; `size`
  defaults follow the level; `aria-labelledby` matches the heading id; no title → `<div>`.
- `SettingRow`: `for`/`id` match; `describedBy` includes only the ids that exist; `group` renders
  `role="group"` labelled by the label (a `<fieldset>` would need its `<legend>` as first child,
  which breaks the two-column layout).
- `KeyValue`: empty value renders `—`.
- `EmptyState`: `no-results` default copy; props override it.
- Import map: `tests/js/admin-module-import-map.test.js` pins the new names.

Visuals are checked in the browser (light, dark, RTL, mobile width), not in tests.

## Rollout

1. **Core PR 1: components.** The 12 new components, `layout.scss`, tokens, exports, tests, and a
   developer page in `dev-docs/admin-design-system/README.md` with one example per component.
   No screen changes.
2. **One PR per area**, each screen keeping its contextual class next to the new one:
   Settings (the 58 setting rows) → Shipping/Tax/Integrations → Orders/Customers/Subscriptions
   (`DetailLayout`, `KeyValueList`) → Products → Reports/Dashboard (`StatGrid`) → the rest.
   Browser check on each screen before and after.
3. **Pro and add-ons** move after core, and raise their minimum core version to the release that
   ships PR 1.
4. **Cleanup** once nothing uses them: remove `ContentCard`, `ReportCard`, the unused
   `Section.vue`, `SectionFul`, and the duplicated SCSS. Deprecate `Heading`, `PageHeading` and
   `Empty` with a dev-only `console.warn`, keep them for at least one minor release, and remove
   them only with a `FLUENTCART_MODULE_API` bump.
5. **Lint:** a test that fails when a changed file adds one of the legacy layout classes listed in
   Appendix A, so migrated screens don't regress.

## Open questions

1. ~~Name for the new heading.~~ Decided: `Title`.
2. ~~Card margin or gap.~~ Decided: gap. A `Section` has no margin; `Page` and `DetailLayout` space
   their children with `--fct-space-stack`. A `Section` outside those containers needs a parent
   that sets a gap.
3. ~~Pro's admin screens were not audited.~~ Done (2026-11-07, Pro branch
   `fix/einvoice-requires-fluent-pdf`): no new component needed, no name clashes. See Appendix B.

## Appendix A: audit summary

Source: four read-only audits of `resources/admin` (833 Vue files) on 2026-11-07. Counts are grep
matches and approximate.

| Pattern | Copies | Legacy classes |
|---|---|---|
| Setting row | 58 | `fct-setting-form-row`, `-content`, `-fields`, `fct-inline-tip`, `fct-settings-description` |
| List item | ~40 | `fct-content-card-list-*`, `fct-report-sold-product-list`, `fct-thread-item`, `fct-admin-sidebar-item`, `fct-search-result-*` |
| Empty state | ~35 | `fct-empty-text`, `fct-adv-var-empty-state`, `fct-adv-variant-empty`, `fct-vat-empty-state`, `fct-packages-empty`, `fct-mc-table-empty`, `fct-disabled-notice-*`, `cond-empty`, `<el-empty>` |
| Heading / sub-heading | ~25 | `sidebar-title`, `fct-carrier-section__title`, `field-heading`, `fct-onboarding-card-title`, raw `h2.fct-card-header-title` |
| Detail page header | ~16 | `single-page-header`, `single-page-header-title-wrap`, `fct-page__header__actions` |
| Stat tile | ~16 | `fct-report-order-summary`, `summary-item`, `summary-col-N`, `fct-dashboard-stat-widget*` |
| Key-value row | ~15 | `fct-admin-summary-item`, `fct-lists` |
| Detail layout | ~11 | `fct-admin-sidebar`, `fct-single-*-wrapper`, `fct-edit-product-wrapper` |
| Duplicate cards | 3 | `ContentCard`, `ReportCard`, raw `fct-card` divs |

## Appendix B: Pro audit

Source: read-only audit of `fluent-cart-pro/resources` (55 Vue files: reports, licensing, admin)
on 2026-11-07. Counts are grep matches and approximate.

| Pattern | Pro copies | Legacy classes | Spec component |
|---|---|---|---|
| Section heading (raw) | 11 | `h2.fct-card-header-title is-small` | `Title` / `Section` |
| Empty state | 8 | `Empty` + `fct-report-empty-state` | `EmptyState` |
| Key-value row | 8 | `fct-site-detail-item`, `fct-lists` | `KeyValueList` |
| Page header | 6 | `single-page-header`, `fct-page-loader-header` | `Page` |
| List item | 4 | `fct-related-license-content` | `List` / `ListItem` |
| Stat tile | 2 systems | `licenses-stats-card*`, `summary-item` | `StatGrid` / `StatTile` |
| Detail layout | 2 | `fct-view-license-wrap`, `fct-view-site-wrap` | `DetailLayout` |

Pro does not use `fct-setting-form-row`, `fct-content-card-list` or `fct-admin-summary-item`. It
has 41 `el-form-item` lines; how many are setting rows was not checked.
