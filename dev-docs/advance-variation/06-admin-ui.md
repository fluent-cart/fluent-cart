# Advanced Variations — Admin UI

> Last updated: 2026-06-23

Everything documented here ships in the **free** plugin. There is no Pro gate on the attribute manager, the term editor, the variation selector, or the product-edit variation state.

---

## 1. Attribute Manager route

| Property | Value |
|---|---|
| Path | `/products/attributes` |
| Route name | `product_attributes` |
| Component | `AttrGroups.vue` (`resources/admin/Modules/Attributes/AttrGroups.vue`) |
| `meta.active_menu` | `products` |
| `meta.title` | `Attributes` |
| `meta.permission` | `products/view` |

Registered in `resources/admin/routes.js`. The route renders `AttrGroups` directly (not via the thin `AttributesView.vue` `<router-view>` shell).

---

## 2. Split-pane layout

`AttrGroups.vue` is a two-column page: a group list on the left, the selected group's terms on the right.

### Left sidebar — searchable, infinitely-scrolling group list

| Concern | Implementation |
|---|---|
| Page size | `const PER_PAGE = 10` |
| Endpoint | `Rest.get('options/attr/groups', { per_page, page, search? })` |
| Append on scroll | `onGroupListScroll()` calls `loadMore()` when `scrollHeight - scrollTop - clientHeight < 120` |
| Append vs replace | `fetchGroups(p, append)` — `append=true` concatenates (`groups.value.concat(data)`), `append=false` replaces |
| Search debounce | `watch(search, …)` with a 300ms `setTimeout`; resets to page 1 |
| Anti-stale guard | `fetchVersion` monotonic counter (see below) |
| Manual paging | "Load More" button in the footer, disabled when `!hasMore` |

The search term is pushed to the **server** (`params.search`) so matches on unloaded pages are returned. A defensive client-side `filteredGroups` computed filters the loaded subset on top of the server query to cover the debounce race window.

#### `fetchVersion` anti-stale pattern

Every `fetchGroups` call captures `const myVersion = ++fetchVersion`. The `then` / `catch` / `finally` blocks all early-return with `if (myVersion !== fetchVersion) return`. This discards a slow response (e.g. for search `"co"`) that arrives after a faster newer one (`"color"`), which would otherwise clobber the visible list and the loading flags.

### Right panel — `GroupTermsPanel`

```html
<GroupTermsPanel v-if="selectedGroup" :key="selectedGroup.id" :group="selectedGroup" />
```

Keyed on `selectedGroup.id`, so switching groups **re-mounts** the panel — its term pagination, drafts, and inline-edit state all reset cleanly rather than leaking across groups.

While the initial groups fetch is in flight (`isLoading` and no `selectedGroup` yet) the right pane shows a skeleton; once a group is selected it renders the panel; otherwise it shows the empty state ("Select an attribute to manage its terms").

---

## 3. Anti-jump fix

`groupEditingDone()` deliberately does **NOT** call `reloadGroups()`.

- `EditGroupModal` mutates `props.group.settings` in place after a successful save.
- `selectedGroup` in `AttrGroups.vue` is the **same object reference** as the matching row in `groups.value`.
- So the right panel and the sidebar row reflect the edit immediately, with no refetch.

A reload would reset `page.value = 1`. If the still-selected group lives on a later page it would fall outside the visible window; the post-fetch `stillVisible` reconcile then snaps `selectedGroup` to `groups[0]`, jumping the right panel away from what the user was editing.

**Reloads DO happen** on `add` (`groupCreatingDone` → `reloadGroups()`) and `delete` (`handleDeleteGroup` → `reloadGroups()`), because those genuinely change the result set. On create, `selectedGroup` is pre-seeded with the new group before the reload so the post-fetch reconcile preserves the selection, and `scrollActiveGroupIntoView()` scrolls the sidebar to the top (new groups sort `is_system DESC, created_at DESC`).

---

## 4. Group form

Two modals share the same three fields:

| File | Submit | Endpoint |
|---|---|---|
| `AddGroupModal.vue` | "Add Group" | `Rest.post('options/attr/group/', { title, settings })` |
| `EditGroupModal.vue` | "Save changes" | `Rest.put('options/attr/group/' + groupId, { title, settings })` |

Fields:

| Field | Control | Values |
|---|---|---|
| Group Title | `el-input` (required) | free text |
| Attribute Type | `el-select` → `settings.type` | `options` (default), `color`, `image` |
| Styling | `el-select` (clearable) → `settings.styling` | `dropdown`, `button` (default) |

- **No slug field.** The slug is auto-generated server-side from the title.
- Both modals expose `focusTitle()` for the parent's `el-dialog @opened` event — focus must wait until after the open transition, since `el-dialog` traps focus during it.
- Enter-to-submit uses a manual `handleTitleKeyup` key check (not `@keyup.enter`), because Vue's `_withKeys` modifier fails to resolve when `el-input` forwards keyboard events in this Element Plus / Vue combination.
- **System group edit restriction was removed.** Seeded groups (Color, Size, …) are now freely editable from the same Edit modal. `is_system` only affects the seeder's idempotency and the API's writability of the `is_system` flag itself — it does not lock the title/type/styling in the UI.

---

## 5. Term form (`TermForm.vue` / `AddTermModal.vue`)

`AddTermModal.vue` wraps `TermForm.vue` for single-add; `GroupTermsPanel.vue` embeds `TermForm` for inline edit and inline draft creation. The form is **type-aware** on `groupType`:

### `color`

- Preset swatch grid (`COLOR_SWATCHES` from `@/utils/colorPresets`), roving-tabindex / arrow-key navigable
- `el-color-picker` for a custom color
- Hex `el-input` (placeholder `#000000`)
- "Clear" button (resets title + color)
- Typing a known color name into the title auto-suggests a hex (`getSuggestedColor`); picking a swatch auto-fills the title when empty or still a preset name

### `image`

- WP media uploader button — `window.wp.media({ title, multiple: false, library: { type: 'image' } })`, `select` event stores `attachment.url` into `term.settings.image`
- Manual URL `el-input` (placeholder `https://...`)

### `options`

- Title `el-input` only (no color/image controls)

### Bulk-create shape to API

`AddTermModal` and the `GroupTermsPanel` draft flow both POST to `options/attr/group/{groupId}/terms` with a `terms` array:

```js
{
  terms: [
    { title: 'Red', settings: { color: '#ef4444', image: '' } },
    // …up to MAX_DRAFTS (10) rows
  ]
}
```

The endpoint returns `response.data` as an array of created terms. `AddTermModal` pushes the first element up to single-add consumers. 422 errors come back keyed by row (`terms.0.title`, `terms.2.settings.color`, `terms.required`); `TermForm` resolves them via a `fieldKey="terms.N"` prefix.

---

## 6. Term list (`AttrTermsTableBody.vue`)

Renders the saved terms as draggable pills (color dot / image thumbnail / plain title depending on `groupType`).

| Concern | Implementation |
|---|---|
| Drag-reorder | `VueDraggableNext`, `handle=".fct-term-row-handle"`, `:animation="150"`, `ghost-class="fct-term-row--ghost"` |
| On drop | `@end="onDragEnd"` → `emit('reorder', props.rows.map(r => r.id))` (full id sequence) |
| Reorder endpoint | `GroupTermsPanel.handleReorder(ids)` → `Rest.post('options/attr/group/{groupId}/terms/reorder', { ids })` |
| `serial` column | persisted sort key; the seeder assigns `serial` 1..N per group |
| Reorder lock | `disableReorder` (bound to `hasMore`) blocks dragging while later pages are unloaded — posting a truncated id list would corrupt the persisted order. A `role="status"` `aria-live` notice tells the user to load all terms first. |

Inline edit swaps a pill for a `TermForm` via the `#edit-form` slot; save POSTs to `options/attr/group/{groupId}/term/{termId}`.

---

## 7. `VariationSelector.vue` (free, `Bits/Components`)

`resources/admin/Bits/Components/VariationSelector.vue` — a small **presentational, read-only** label component for showing which variant a thing applies to.

| Prop | Type | Notes |
|---|---|---|
| `variant` | `Object` (required) | the variant object |
| `groupOrder` | `Array` (default `null`) | canonical `group_id` order from `attribute_config`; forwarded so the joined label matches the variant table's grouping rather than the server's arbitrary `attr_map` order |

It builds its label with `getVariantLabel(variant, groupOrder)` from `@/utils/variantLabel`, falling back to the variant's `variation_title`. It also renders the variant's `repeat_interval` (if any) and price.

**Used by:** the downloadable file picker, coupons, order bumps, upgrade paths, and refund flows — anywhere admin UI needs to display a variant label.

---

## 8. `ProductEditModel.js` — variation state

`resources/admin/Models/Product/ProductEditModel.js`.

### `default_variation_id` fix

When `setAttribute('default_variation_id', value)` is called, the model stages **both** the value and the detail row id, and flips `hasChange`:

```js
this.data.product_changes.detail['default_variation_id'] = value;
this.data.product_changes.detail['id'] = this.product.detail.id;
this.setHasChange(true);
```

Staging the `detail.id` makes the backend update endpoint PATCH the correct detail row; flipping `hasChange` enables the top "Update" button. Previously only the value was staged, so a picked default rendered in the `el-select` but never persisted.

### `validateComparePrice(variantIndex)`

Called from the variant price-edit paths. Validates that a variant's `compare_price` (when set and `> 0`) is **greater than or equal to** its `item_price`. On failure it sets `validationErrors['variants.{index}.compare_price']` and returns `false`; otherwise it clears that key and returns `true`. A missing/zero compare price is treated as nothing-to-validate (returns `true`).

### `bulkUpdateVariants(updates)`

```js
bulkUpdateVariants(updates) {
  return Rest.post('products/variants/bulk-update', { updates });
}
```

Used by the Advanced Variation editor's bulk action bar; served by `ProductVariationController::bulkUpdate`. Applies price / compare-price / status / stock changes across many variants at once.

---

## 9. Group Bulk Edit

Merchants can update shared fields (price, shipping, tax, stock management, payment type) across all variants in a group at once — without touching each variant individually.

### UX flow

1. In the shared variant drawer, hover over a group header in the left nav list — a pencil icon appears on the right of the header row.
2. Clicking the pencil icon emits `'edit-group'` from `VariantNavList.vue`. `AdvancedVariationTable.vue` catches this, sets `isGroupEditMode = true`, and records `editingGroupData` (group title, count, and variant items).
3. `AdvancedVariationTable.vue` swaps to `GroupBulkEditForm.vue` (in `VariantForm/`) instead of `ProductPricingForm.vue`. It passes the variant IDs of the group as `groupVariantIds`.
4. `GroupBulkEditForm` initialises with a blank form via `makeBlankGroupVariant()` — all fields start empty.
5. The left nav aside panel changes to a group-edit summary (`fct-group-edit-aside`) showing which group is being edited and listing the affected variant names.
6. The save button reads **"Update N variants"** (via `translate('Update %1$s variants', groupVariantIds.length)`).
7. On save, `saveGroupVariant()` calls `buildGroupUpdatePayload()`, validates that at least one field was filled in, then POSTs to `products/variants/group-bulk-update`. On success the drawer closes and the table reloads.

### `makeBlankGroupVariant()` — blank form shape

All text/number fields start as `null` (empty inputs). Toggle and select fields that would otherwise be binary start as the sentinel string `'__unchanged__'`:

```js
{
  item_price: null, compare_price: null, cost_price: null, sku: null,
  manage_stock: '__unchanged__', total_stock: null, fulfillment_type: '__unchanged__',
  other_info: {
    payment_type: '__unchanged__', tax_exempt: '__unchanged__',
    tax_inclusion: '__unchanged__', manage_setup_fee: '__unchanged__',
    // remaining fields: null
  }
}
```

### `'__unchanged__'` sentinel for select fields

Element Plus `el-select` does not match `null` as an option `:value`. Every binary control that is replaced by a select in group mode uses `'__unchanged__'` as the first option so the select renders the label "Unchanged" on open.

Sub-components that swap their control when `isGroupMode` is true:

| Component | Field | Normal control | Group-mode control |
|---|---|---|---|
| `VariantPrice.vue` | `payment_type` | `el-switch` | `el-select` (Unchanged / Subscription / One-time) |
| `VariantPrice.vue` | `tax_inclusion` | `el-select` (incl. Store default) | `el-select` (Unchanged / Tax included / Tax excluded) |
| `VariantPrice.vue` | `manage_setup_fee` | `el-switch` | `el-select` (Unchanged / Setup fee: Yes / No) |
| `VariantInventory.vue` | `manage_stock` | `el-switch` | `el-select` (Unchanged / Manage stock / Don't manage) |
| `ProductShipping.vue` | `fulfillment_type` | `el-switch` | `el-select` (Unchanged / Physical / Digital) |
| `VariationTaxClass.vue` | `tax_exempt` | `el-checkbox` | `el-select` (Unchanged / Charge tax / Tax exempt) |

All group-mode `el-select` elements use `popper-class="fct-group-select-popper"` for consistent spacing. CSS rule in `shared-variant-modal.scss`.

Additional group-mode behaviour in sub-components:
- `VariantInventory.vue`: stock grid and SKU collapse are hidden (`v-if="!isGroupMode"`)
- `VariantPrice.vue`: price and compare-at-price inputs show placeholder "Unchanged" instead of "Price" / "Compare at price"; required asterisk is hidden
- `VariantTitleMedia.vue`: not rendered at all by `GroupBulkEditForm` — each variant keeps its own image

### `buildGroupUpdatePayload()` — PATCH semantics

Strips every field that is `null`, `undefined`, `''`, or `'__unchanged__'` before sending. Only the fields the merchant explicitly touched are included in the request body, so untouched variants are not overwritten.

### API endpoint

`POST /fluent-cart/v2/products/variants/group-bulk-update`

| Field | Type | Notes |
|---|---|---|
| `variant_ids` | `array` (required) | IDs of variants to update; max 500; validated by `GroupBulkUpdateVariantRequest` |
| `item_price` | `numeric` | optional; decimal dollars converted to cents |
| `compare_price` | `numeric` | optional |
| `cost_price` | `numeric` | optional |
| `sku` | `string` | optional |
| `manage_stock` | `string` | `"1"` or `"0"` |
| `total_stock` | `int` | optional |
| `fulfillment_type` | `string` | `"physical"` or `"digital"` |
| `other_info` | `object` | merged into each variant's `other_info` JSON |

Controller: `ProductVariationController::groupBulkUpdate()`. Wraps the loop in a DB transaction with `lockForUpdate()`. Returns updated variant data.

Route is registered **before** `{variantId}` to prevent the literal `group-bulk-update` being captured as a variant ID parameter.

---

## 10. Admin menu

Attributes appears under **Products** in the WP admin left sidebar, labelled `↳ Attributes`, sitting above the `↳ Inventory` child. It is **hidden by default** and only shown on FluentCart product routes.

`AttributesHandler.php` wires this in two parts:

1. **Submenu insertion** — `fluent_cart/admin_submenu_added` (priority `999`, so it lands after Inventory) inserts the entry into `$submenu['fluent-cart']` right after the `products` item, pointing at `admin.php?page=fluent-cart#/attributes` with CSS class `fluent_cart_attributes`.
2. **Inline-CSS hide** — `admin_enqueue_scripts` injects inline style hiding `.toplevel_page_fluent-cart li.fluent_cart_attributes` by default.
3. **JS re-show** — `resources/admin/mixin/useNavigationMenuUpdateService.js` runs on every Vue route change (`router.afterEach`). Its `groupedSubMenus` maps `fluent_cart_products` → `[fluent_cart_inventory, fluent_cart_attributes]`; `toggleSubmenus(activeMenu)` calls jQuery `.show()` on those children when the active route's `meta.active_menu === 'products'`, `.hide()` otherwise. The attributes route declares `active_menu: 'products'`, so it stays visible across all product screens.
