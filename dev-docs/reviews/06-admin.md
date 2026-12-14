# Product Reviews — Admin Screens

> **Last updated:** 2026-10-01
> See [README.md](README.md) for the full file map.

Covers the admin SPA: the Reviews list, the single-review page, the Add Review modal, the routes and menu entries that reach them, the review controls on the products screens, the shared Vue components, permissions and translations. Settings live in [09-configuration.md](09-configuration.md).

---

## Files

| File | Role |
|---|---|
| `resources/admin/Modules/Reviews/ReviewsRoute.vue` | Parent route shell. `<router-view :key="route.query.post_id \|\| 'default'">` — a change of product filter remounts the list instead of reusing it |
| `resources/admin/Modules/Reviews/AllReviews.vue` | List page: table, row actions, bulk actions, bulk reply dialog, product-filter banner, Add Review button |
| `resources/admin/Modules/Reviews/SingleReview.vue` | One review: thread, reply form, reply status menu, moderation tiles, verified switch, media preview, Pro vote counts |
| `resources/admin/Modules/Reviews/Components/AddReviewModal.vue` | Manual review entry (multipart, attachments ride along) |
| `resources/admin/Modules/Reviews/Components/ReviewsLoader.vue` | Desktop skeleton table (`nextPageCount` rows) |
| `resources/admin/Modules/Reviews/Components/ReviewsLoaderMobile.vue` | Mobile skeleton (5 rows) |
| `resources/admin/Modules/Reviews/Components/ReviewsTableMobile.vue` | Mobile card list; honours the same column toggles |
| `resources/admin/utils/table-new/ReviewTable.js` | `Table` subclass: tabs, columns, sorts, `post_id` scoping, filter lock |
| `app/Http/Controllers/ProductReviewController.php` | Admin REST controller |
| `app/Services/Filter/ReviewFilter.php` | List query: search, tabs, advanced filters, sort |
| `app/Http/Policies/ReviewPolicy.php` | `hasRoutePermissions()` only |
| `resources/admin/Bits/Components/StarRating.vue` / `StarRatingInput.vue` / `UserAvatar.vue` | Shared components (below) |

---

## Routes (`resources/admin/routes.js`)

| Name | Path | Component | `meta.permission` | Notes |
|---|---|---|---|---|
| — (parent) | `/reviews` | `ReviewsRoute` | `reviews/manage` | `beforeEnter` (line 849) redirects to `dashboard` unless `AppConfig.modules_settings.reviews.active === 'yes'`. `active_menu: 'products'` |
| `reviews` | `/reviews` | `AllReviews` | `reviews/manage` | `?post_id=` scopes to one product |
| `view_review` | `/reviews/:review_id(\d+)/view` | `SingleReview` | `reviews/manage` | |
| `product_reviews` | `/settings/product-reviews` | `ReviewSettings` | `reviews/manage` | Child of settings; **not** gated on the module (it holds the module switch) |

The guard reads the `AppConfig` snapshot taken at page load (`MenuHandler.php:615` → `ModuleSettings::getAllSettings()`), not live state — see Known issues.

---

## Menu Entries

| Surface | Where | Gate |
|---|---|---|
| Top menu: Products ▸ Reviews | `AdminHelper::getProductsMenu()` (`app/Helpers/AdminHelper.php:75`), child added at line 117 | `ModuleSettings::isActive('reviews')` + `permission: ['reviews/manage']`. Parent's permission is any-of `['products/view', 'reviews/manage']` so a reviews-only role still sees it |
| WP sidebar `↳ Reviews` | `ReviewModule::registerSidebarMenu()` (`app/Modules/Reviews/ReviewModule.php:214`), on `fluent_cart/admin_submenu_added` priority 1000 | Module active (line 228) + `PermissionManager::hasPermission(['reviews/manage'])`. Slug `fluent_cart_reviews`, URL `admin.php?page=fluent-cart#/reviews`, inserted after `inventory` → `attributes` → `products` |
| Settings nav: Product Reviews | `resources/admin/Modules/Settings/SettingsView.vue:155` | `permission: ['reviews/manage']`, icon `ReviewCard` |

---

## Permissions

| Item | Value |
|---|---|
| Capability key | `reviews/manage` — the only review capability. No `reviews/view` / `reviews/delete` split |
| Label | `PermissionManager::getAllPermissions()` → `'Manage Reviews'` (`app/Services/Permission/PermissionManager.php:225`) |
| Roles | `super_admin` (all), `manager` (line 60). Not in `worker` or `accountant` |
| Non-admin roles | Need Pro — `getUserPermissions()` returns `[]` for non-`manage_options` users when Pro is inactive |
| Policy | `ReviewPolicy::verifyRequest()` → `$this->hasRoutePermissions()` |
| Vue gate | `<UserCan permission="reviews/manage">` wraps `AllReviews` and `SingleReview` |
| Product picker | `advance_filter/get-filter-options?remote_data_key=review_products` — permission resolved by `fluent_cart/advanced_filter_options_permission_review_products` → `reviews/manage` (`ReviewModule::registerProductPickerOptions()`, line 109). Deliberately not `products/view` |

---

## Admin REST Routes (`app/Http/Routes/api.php:984`)

Prefix `reviews`, `withPolicy('ReviewPolicy')`, every route `meta(['permissions' => 'reviews/manage'])`. None of them check the module switch.

| Method | Route | Controller method | Notes |
|---|---|---|---|
| GET | `reviews` | `index()` (line 17) | `ReviewFilter::make($args)->paginate()`; `with` forced to `['product','customer']`; `per_page` default 15; legacy `status` param maps to `active_view`; `attachItemLabels()` adds `item_label` |
| GET | `reviews/stats` | `stats()` (line 274) | Status counts + `avg_rating` from `fct_product_details.other_info`. **No caller in the admin SPA** |
| GET | `reviews/{id}` | `find()` (line 164) | Appends `product.view_url`, `allow_multiple_replies`; filtered by `fluent_cart/review/admin_single_response` (Pro adds `vote_counts`, `review_media`) |
| PUT | `reviews/{id}` | `update()` (line 197) | Allow-list `status,title,content,rating,is_verified`, only keys present in the request. Fires `fluent_cart/review/admin_status_changed` on a status change. Also used for **reply** status (reply id) |
| DELETE | `reviews/{id}` | `delete()` (line 241) | Deletes the review and its replies |
| POST | `reviews/bulk-action` | `bulkAction()` (line 252) | `action_type` ∈ `approve,pending,spam,trash,delete`; resource caps at 50 ids; returns `data.affected` |
| POST | `reviews/{id}/reply` | `reply()` (line 298) | 422 on a reply-to-reply; one store reply unless `isMultipleRepliesAllowed()`; row-locked transaction; returns created `reply` |
| DELETE | `reviews/{reviewId}/replies/{replyId}` | `deleteReply()` (line 383) | Reply must belong to the review |
| POST | `reviews/bulk-reply` | `bulkReply()` (line 407) | Caps at 50 ids (controller + resource); returns `data.replied`, `data.skipped` |
| POST | `reviews` | `create()` (line 63) | `ReviewCreateRequest`; multipart, `files[]` → `fluent_cart/review/admin_store_media`; dispatches `ReviewApproved::dispatchIfApproved()`; **no** `ReviewCreated` event |

---

## Reviews List (`AllReviews.vue`)

**Columns** (`ReviewTable::getToggleableColumns()`): `reviewer`, `rating`, `content` (header label "Review"), `status`, `date`, `actions`. ID column (always on) shows `#id`, product title, `item_label`. Every cell is a `RouteCell` to `view_review`.

**Row actions dropdown** (`handleCommand`, line 424): View, Approve / Pending / Spam / Trash (the current status is hidden), Delete (confirm). Status changes call `PUT reviews/{id}` with `approve → approved`.

**Product scope** (`?post_id=`):
- `ReviewTable` sends `post_id`; `ReviewFilter::customQuery()` applies it.
- Banner "Showing reviews for: {title}" resolves from the first row (`watchProductFilterResolution`, line 378); falls back to `Product #{id}` on an empty page. "Clear filter" does `router.replace` without `post_id`.
- `shouldDisableFilters()` (ReviewTable.js:29) hides search, advanced filter and saved views; `setupInitialData()` (line 51) resets any restored search/advanced/saved view and writes the default view back to storage and URL.
- Entry points: products table Reviews column, single-review breadcrumb.

**Add Review**: header button opens `AddReviewModal` with `:product-id="reviewTable.getPostId()"`; `v-model:saving` keeps the button locked until the request settles; `@created` refetches.

### Bulk actions (after `10d194f3dc`)

| Step | Behaviour |
|---|---|
| Options | Approve, Pending, Mark as Spam, Move to Trash, Delete Permanently, Reply |
| Batching | `BULK_BATCH_SIZE = 20` (line 349); `processBulkBatches()` (line 498) sends batches **sequentially**, continuing past a failed batch |
| Progress | `bulkProgress {current,total}` drives the Confirm/Send label (`Processing %1$s of %2$s`) and an `el-progress` bar ("Processing batch …") |
| Counting | Per review, not per batch: `data.affected ?? data.replied ?? batch.length` processed, `data.skipped` skipped |
| Result toast | `notifyBulkResult()` (line 528): success `"%s review(s) updated."` / `"Replied to %s review(s)."` + `"%s skipped: already replied."`; any failure → error toast `"%s review(s) were not processed and are still selected. Try again."` |
| Recovery | Failed ids go to `reselectAfterFetch`; a watcher on the table ref (line 360) re-selects them via `toggleRowSelection` once the table remounts after `fetch()` |
| Reply dialog | `submitBulkReply()` (line 546) — on partial failure the dialog stays open with its text, so the same reply can be re-sent to the still-selected rows |
| Delete | Confirm dialog first; `performBulkAction()` (line 574) guarded against double-run |
| Locks | Select/Confirm disabled while the table loads or a bulk run is in flight |

---

## Filters, Search, Sort, Tabs (`ReviewFilter`)

| Concern | Implementation |
|---|---|
| Base predicate | `customQuery()` (line 251): `whereNull('parent_id')` (replies never listed), plus legacy `post_id` / `rating` args |
| Tabs | `ReviewTable::getTabs()`: All, Approved, Pending, Spam, Trash → `tabsMap()` maps each to `status`. No per-tab counts are rendered |
| Simple search | `applySimpleFilter()` (line 12): LIKE on `reviewer_name`, `reviewer_email`, `title`, `review`, or product `post_title` (`orWhereHas('product')`); `%`/`_` escaped. Operator syntax via `getSearchableFields()` — `id` only |
| Advanced filters | `advanceFilterOptions()` (line 117): Star Rating (`=,!=,>,<,>=,<=`, 1–5), Verified Purchase (yes/no), Has Admin Reply (`hasReplies()` / `withoutReplies()`), Review Date (`created_at`), Reviewer Name, Reviewer Email. Exposed as `review_table.filters` via `MenuHandler.php:500/514` |
| Sort | `parseSortBy()` (line 215) allow-list: `id`, `created_at`, `reviewer_name`, `rating`; default `id`. `rating` adds an `id` tie-breaker. `fluent_cart/review/sort_query` filter runs first with the raw `sort_by` |
| `with` | `allowedWiths()`: `product`, `customer` only |
| Scopes | `applyScopes()` is a no-op (blocks `scopes[]` injection) |

---

## Single Review (`SingleReview.vue`)

| Area | Behaviour |
|---|---|
| Header | Breadcrumb Reviews ▸ product (→ list filtered by `post_id`) ▸ reviewer name (email tooltip, "Go to Customer" pill when `review.customer`). Status `Badge`. More Actions: Approve / Mark as Spam / Mark as Pending / Move to Trash / Delete Permanently |
| Thread | Original review (Customer review / Guest / Verified Purchase tags, title, text, media thumbs), then `review.replies` |
| Reply status | Each reply's status badge is a dropdown (Pending / Approved / Spam / Trash) → `PUT reviews/{reply.id}` (`updateReplyStatus`, line 515) |
| Reply form | Shown while `canReply` (line 545): `allow_multiple_replies` or no reply yet. `POST reviews/{id}/reply`; the returned reply is pushed in place. Delete reply → `DELETE reviews/{id}/replies/{replyId}`, removed in place |
| Sidebar card "About the Reviews" | Product thumb/title/`item_label` + storefront link; reviewer row (`view_customer` link or "No account") |
| Verified switch | `updateVerified()` (line 612) → `PUT {is_verified: 0\|1}`; model written only after success |
| Moderation tiles | `moderationActions` (line 480): the three statuses the review is not in (`.slice(0,3)`) |
| Helpful Votes (Pro) | Card only when the response carries `vote_counts` |
| Media (Pro) | `review_media` thumbs → preview dialog, ←/→ keys |

---

## Add Review Modal (`AddReviewModal.vue`)

| Field | Rule |
|---|---|
| Product | Shown only without `productId`. Remote select over `review_products`; variable products render as an option group of variations (key `"postId:variationId"`), simple products as one option |
| Variation | Shown only with `productId` when `loadVariations()` (line 596) returns variations; optional ("Whole product") |
| Rating | Only when `enable_star_rating === 'yes'`; required mark when `star_rating_required === 'yes'`. Starts at 0 |
| Title / Review / Name / Email | Max 192 / 5000 / 100 / 192. Review and Name required |
| Status | Approved (default) or Pending |
| Verified | Shown only when `show_verified_badge` is absent or `'yes'` |
| Attachments | Row only when `enable_photo_reviews === 'yes'`. Uploadable only when Pro publishes `AppConfig.review_media` (`ReviewsProInit` `fluent_cart/admin_app_data`); otherwise a locked button with "Upgrade to Pro" or "Update FluentCart Pro …". Client checks count, size and MIME |

Settings are read from `AppConfig.modules_settings.reviews` (line 345). Submit (line 731) builds `FormData` and calls `Rest.upload('reviews', payload)`; 422 field maps land under each field via `ValidationError`, other errors under `general`. `media_rejected` in the response shows an error toast. Ctrl/Cmd+Enter submits; backdrop/Escape blocked while saving.

Server side: `ReviewCreateRequest` (rating `required|min:1` when `isStarRatingRequired()`), `ProductReviewService::resolveReviewItem()` (422 `item_id` on a foreign variation), `buildAdminReviewData()`, `applySubmitDataFilter()`.

---

## Products Screens

| Control | File | Gate |
|---|---|---|
| Reviews column (stars + count, links to `reviews?post_id=`) | `resources/admin/Modules/Products/parts/ProductsTable.vue:278` | `reviewsModuleActive && isColumnVisible('reviews')` (line 21) — a stored column preference cannot bring it back while the module is off |
| Column toggle entry | `resources/admin/utils/table-new/ProductTable.js:30` | Only offered while the module is active |
| Data | `ProductController` list (lines 66/70) | `avg_rating` / `reviews_count` copied from `detail.other_info.average_rating` / `review_count` when the keys exist |
| "Disable reviews for this product" | `resources/admin/Modules/Products/parts/ProductStatus.vue:301` | `v-if="reviewsModuleActive"` (line 13). Inverted checkbox: checked writes `reviews_enabled: 'no'`. Default `reviews_enabled: 'yes'` back-filled into `other_info` (line 111) |

Test: `tests/js/products-reviews-column-follows-module.test.js`.

---

## Customer and Order Screens

The squash swapped raw `<img :src="photo">` avatars for `UserAvatar` (icon fallback on a missing or 404 Gravatar):

| File |
|---|
| `resources/admin/Modules/Customers/Components/CustomersTable.vue` |
| `resources/admin/Modules/Customers/Components/CustomersTableMobile.vue` |
| `resources/admin/Modules/Customers/parts/CustomerInformation.vue` |
| `resources/admin/Modules/GlobalSearch/ListItems/Customer.vue` |
| `resources/admin/Modules/Orders/OrderCustomerInformation.vue` |

No review list is embedded in the customer or order screens; the link runs the other way (single review → `view_customer`).

---

## Shared Components

| Component | Props | Notes |
|---|---|---|
| `StarRating.vue` | `rating` (Number), `size` `small\|medium\|large` | Read-only; half star at ≥ .5; `role="img"`, label `"%s out of 5 stars"` |
| `StarRatingInput.vue` | `v-model` (Number), `size`, `label`, `disabled` | `role="radiogroup"` of 5 `role="radio"` buttons, roving tabindex, arrow keys move+select, clicking the chosen star clears to 0. Badge words Poor / Average / Good / Very Good / Excellent |
| `UserAvatar.vue` | `name`, `url`, `decorative` (default `true`) | Image with `@error` fallback to the `User` icon; resets on `url` change |

Also added: icons `FlagIcon`, `ThumbUp`, `ThumbDown`, `User`, `ReviewCard`; `Badge.vue` review statuses (`approved` → success, `trash` → danger, `spam` → warning); `Rest.get()` gained an `options` arg (used for `AbortController` in the product search).

---

## Translations

- Admin strings: `app/Services/Translations/admin-translation.php` (exact-match map). All 159 `translate()` literals in `Modules/Reviews/*`, `ReviewTable.js`, `ReviewSettings.vue` and the star components are registered (checked 2026-10-01).
- Portal strings: `customer-profile-translation.php` — see [07-customer-portal.md](07-customer-portal.md).
- Placeholders are numbered (`%1$s`) except a few legacy `%s` keys (`'Reply to %s reviews'`, `'%s review(s) updated.'`).

---

## Known Issues (recorded, not fixed)

| # | Issue |
|---|---|
| A1 | Module-switch gates in the SPA (`/reviews` `beforeEnter`, products column, Disable-reviews checkbox, Add Review settings) read the page-load `AppConfig` snapshot. After flipping **Enable Product Reviews** on the settings page, the SPA keeps the old state until a full reload (e.g. enabling, then clicking a Reviews link → redirected to dashboard) |
| A2 | Admin `reviews/*` REST routes are not gated on the module; only the SPA route redirects |
| A3 | `GET reviews/stats` has no admin caller |
| A4 | Sidebar card title reads "About the Reviews" on a single-review page |
| A5 | `ReviewModule::registerSidebarMenu()` docblock says "Always visible"; the body hides it when the module is off |
| A6 | Bulk status actions report `data.affected` from the UPDATE row count — rows already in the target status count as 0, so "N review(s) updated" can be lower than the selection |
| A7 | `processBulkBatches()` swallows the batch error; the server message (e.g. 404 "Reviews not found") is never shown |
| A8 | Pro's `admin_single_response` comment says the admin add-review form attaches photos "regardless of the setting"; `AddReviewModal` hides the row and Pro withholds `review_media` when `enable_photo_reviews !== 'yes'` |
