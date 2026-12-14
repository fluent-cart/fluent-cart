# Pro features whose Vue still lives in free

Audited during the licensing move. In each row every REST endpoint the screen
calls is registered **only in Pro**. Line numbers rot, so re-check them before you act.
`routes.js` means `resources/admin/routes.js`. Pro paths are relative to `fluent-cart-pro/app/`.

Done: **Licensing admin** (`resources/licensing` → Pro `resources/licensing`), core #3156 + Pro #482, merged. Core screens get
`license_table` through the `fluent_cart_admin_components` seam.

## Move to Pro, in this order

| # | Feature | Free Vue | Routes (name `path`) | Endpoints (Pro) | Who enqueues today | Notes |
|---|---|---|---|---|---|---|
| 1 | **Order Bump** | `resources/admin/Modules/OrderBump/*`, `utils/table-new/OrderBumpTable.js`, entry `resources/order-bump/order-bump.js` | `order_bump` `/order_bump`; `view_order_bump` `/order_bump/:id/view` | `order_bump` CRUD (`Modules/Promotional/Http/order-bump-api.php`) | **Pro** `OrderBumpBoot.php:20` enqueues core's bundle | No core screen imports it. Closest mirror of the licensing move. Dry run of this skill found: handle `fluent_cart_order_bump_scripts`; all REST routes and the route use `store/sensitive` (admin-only, correct); the More-menu item (`AdminHelper.php` ~184) has no `permission`; `SavedViewsPolicy` maps `order_bump_table` to `products/view` (should match the routes); `resources/styles/tailwind/order-bump.scss` is shared — `.fct-create-new-order-bump-modal-popover` is also used by core `ProductBundleSelector.vue`; needs `Notify`, `$confirm`, `SaveBar`, `ProductVariationSelector` exported from `@fluent-cart/ui`; `CreateNewOrderBump.vue` uses `useRouter()`. |
| 2 | **Accounting export** (Reports → Export) | `Modules/Reports/AccountingExport.vue`, entry `resources/accounting-export/accounting-export.js` | `reports_export` `reports/export` (child of `reports`) | `data-export/accounting/*` (`Modules/AccountingExport/Http/routes.php`) | **Pro** `AccountingExport.php:27` | `ReportsView.vue` hard-codes the `reports_export` link. It's missing from the lint `$routeFiles`, and `tests/js/export-batches.test.js` reads this file. |
| 3 | **Pro license-key page** (Pro's own updater licence) | `Modules/Settings/Licensing.vue` | `licensing` `settings/licensing` | `settings/license` (`Http/Routes/api.php:28-34`) | core bundle (`routes.js` import) | No in-component gate, so without Pro the route 404s. Register the route from Pro. |
| 4 | **Dynamic Pricing** | `Modules/DynamicPricing/**`, `utils/table-new/PricingRuleTable.js` | `dynamic_pricing` `/dynamic_pricing`; `dynamic_pricing_create` `/dynamic_pricing/create`; `dynamic_pricing_edit` `/dynamic_pricing/:id/edit` | `pricing_rules` (`Modules/DynamicPricing/Http/pricing-rules-api.php`) | core bundle | Leave a free stub route that shows `ProFeatureNotice` (`feature_lock_dynamic_pricing`). Move the 3 `tests/js/dynamic-pricing-*` tests with it. `parts/PricingRuleConditions.vue` (+ `ConditionGroup`, `ConditionRow`, `ConditionCascaderPanel`, `ResourceSelector`) is exported as `ConditionBuilder` in `@fluent-cart/ui` and Pro's checkout fields card settings use it: keep it in core, or Pro ships its own copy before the export goes. |
| 5 | **Advanced Inventory** | `Modules/AdvancedInventory/*`, `utils/table-new/InventoryTable.js` | `product_inventory` `/products/inventory` | `inventory*` (`Modules/AdvancedInventory/Http/Routes/routes.php`) | core bundle | Free stub with `feature_lock_advanced_inventory`. GlobalSearch links `/products/inventory`. The free product-edit stock fields stay. |
| 6 | **Multi-Currency settings** | `Settings/MultiCurrencySettings.vue`, `Settings/MultiCurrency/{McIcon.vue,rateHistory.js}` | `multi_currency` `settings/multi-currency` | `settings/multi-currency*` (`Modules/MultiCurrency/Http/routes.php`) | core bundle | `MultiCurrencyRoute.vue` stays as the free gate and renders the Pro screen through the seam. Tests: `rate-history.test.js`, `multi-currency-pro-gate.test.js`. |
| 7 | **Roles & Permissions** | `Settings/Roles/{RoleSettings,RoleAssignmentModal}.vue` | `roles` `settings/roles` | `roles*` (`Http/Routes/api.php:16-25`) | core bundle | Free stub with `feature_lock_roles_permissions`. |
| 8 | **PDF Templates / e-invoice** | `Settings/PdfTemplate/{PdfTemplateRoute,PdfTemplateIndex,PdfTemplateEdit,PdfTemplateSettings}.vue` | `pdf-template` `settings/pdf-template` + children `pdf-template-list`, `pdf-template-settings`, `edit-pdf-template` | `settings/pdf-templates/*` (`Http/Routes/api.php:54-90`) | core bundle | Pro already has **stale, unused copies** in `resources/admin/Modules/Settings/PdfTemplate/`, and all four differ. Reconcile them first. `PdfTemplateRoute` stays as the free stub. |
| 9 | **Customer-portal Licenses** | `resources/public/customer-profile/Vue/{Licenses,ManageLicense}.vue`, `parts/{LicenseTable,LicenseKey,ActivatedSites}.vue`, `style/scss/license.scss` | portal `licenses` `/licenses`; `manage_license` `/licenses/:license_key/view` (`Start.js`) | `customer-profile/licenses*` (`Modules/Licensing/Http/licensing-api.php:66-71`) | free portal bundle | **Blocked on infrastructure.** The portal is a separate Vue app with no route filter, component seam or import map. Portal `SingleOrder.vue` and `SingleSubscription.vue` hard-import `LicenseTable`. Build those seams first. Gate only until then. |

For a "free stub" row: the route stays in core and shows the upsell when Pro is off. When Pro is
on, Pro supplies the real screen (via `fluent_cart_admin_components`, or by replacing the route's
component in `fluent_cart_routes`).

## Keep in free (Pro gate only)

- Data export dialog (`ExportDialog.vue`, `useExport.js`): shared by the orders, customers and subscriptions lists. Endpoints are Pro, and `feature_lock_data_export` is already in place.
- Saved views and advanced filtering in `utils/table-new/Table.js`: core table infrastructure.
- Upgrade Paths product tab: the CRUD endpoints are free; only the runtime is Pro.
- Email template preview, the product-compare report filter, review photo/vote toggles, and the inline `isProActive` locks in settings: upsells on free screens.

## Not Pro (rule out / housekeeping)

- `resources/withdrawal/withdrawal.js`: belongs to the **fluent-cart-customer-rights** add-on (`AdminPage.php:89`). It could move to that add-on with the same import-map pattern.
- `resources/addon-assets/addon-assets.js`: nothing local enqueues it, and its endpoint is registered nowhere. It's an orphan; ask before touching it.
- `resources/reviews-pro/reviews-pro.js`: an empty placeholder that's still a Vite input.
- `resources/admin/Modules/Coupons/coupons.js`: dead and broken (imports a missing `./components/All_Licenses.vue`). It isn't a Vite input, but it's still listed in `tests/wp-cli/lint/translation-map-integrity.php`.
- `Modules/Tickets/*`: no route anywhere.
- Attributes, Subscriptions and Shipping entries: free features, enqueued by free.

## Add-ons (not Pro)

| Add-on | Today | Workflow | Notes |
|---|---|---|---|
| **fluent-cart-customer-rights** (withdrawals) | Core builds `resources/withdrawal/withdrawal.js`; the add-on enqueues it with core's `Vite::enqueueScript('fctcr_admin', 'withdrawal/withdrawal.js')` (`app/Hooks/Handlers/AdminPage.php`) | **B**, target = the add-on | Menu `orders/view`; REST `orders/view` (read) and `orders/manage` (write). Remove the entry from core's Vite inputs, `translator.js` and the lint route list. |
| **fluentcart-product-feed** | `resources/admin/feed-loader.js` mounts its own Vue app and router inside a core route (`/products/feed/*`) | **A**, migrate | Two Vues; can't use core components. Rebuild the screens as routes against the import map. |
| **addon-assets** (core `resources/addon-assets/`) | Core builds it; nothing local enqueues it | Ask first | Likely used on fluentcart.com only. Find the owner before moving. |

