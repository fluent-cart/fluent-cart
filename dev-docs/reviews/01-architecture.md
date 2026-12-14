# Product Reviews — Architecture Overview

> **Last updated:** 2026-10-01
> See [README.md](README.md) for the full file map.

---

## What the Reviews Module Does

Star ratings and written reviews for FluentCart products, stored in FluentCart's own table `fct_product_reviews` (**not** WordPress comments — see [Stale documentation](#stale-documentation)). A review targets a product (`post_id`) and optionally one variation (`item_id`). Replies live in the same table (`parent_id` set).

Free owns the whole lifecycle: submission, moderation, rating aggregation, settings, emails, blocks, shortcode, JSON-LD. Pro (`fluent-cart-pro/app/Modules/Reviews/`) adds photo uploads, helpful votes, and opt-in threaded customer replies. It does this through hooks that free fires. Pro has no review table of its own except `fct_review_interactions`.

Landed in squash `31ebe39e9e` (2026-09-25) on `develop`. Follow-ups: `365cad1d0e` (palette colour tokens), `406334e61f` (shortcode attribute parity), `145dd26adb` (Write-a-Review button = drawer/modal only), `f60405d76f`/`0cc9790865` (settings icon), `d2ccd07ce1` (settings page layout), `daf7f186ad`/`f0864c52b6` (list loader / empty state), `10d194f3dc` (batched bulk actions), `dca5a372b7`/`0a0f83ce58`/`c42249a915`/`505ac1de3b` (module-switch gating), `edbd637085`/`2b320b68da` (JSON-LD).

---

## Surfaces

| Surface | Entry point | Notes |
|---|---|---|
| Product page (classic theme) | `TemplateActions::renderProductReviews()` on `fluent_cart/product/after_product_content` | Hooked only when `!wp_is_block_theme()`. Calls `ProductReviewRenderer::render()` then `renderForm()` |
| Product page (block theme) | Review blocks placed in the Single Product template | The `after_product_content` listener is not attached |
| Gutenberg blocks | `fluent-cart/product-reviews`, `product-review-list` (+ inner blocks `review-list-count/-filter/-sorting/-pagination`, `review-item` and its `review-item-*` children), `product-review-summary`, `product-review-summary-group`, `product-review-form`, `write-a-review-button`, `product-rating` | Registered in `app/Hooks/actions.php` (see the switch section below) |
| Shortcode | `[fluent_cart_product_reviews]` | `ProductReviewsShortCode` uses the same renderer. Attribute reference: `dev-docs/product-reviews/shortcode.md` |
| Product cards (shop / related) | `ProductCardRender::renderStarRating()` / `renderStarRatingBlock()` | Reads the cached aggregate. Store toggles `show_rating_in_shop` / `show_rating_in_relevant` |
| Order review page | `?fluent-cart=order-review&order_hash=<uuid>` (`WebRoutes`, case `order-review`) or `[fluent_cart_order_review]` on the page chosen as `order_review_page_id` | `OrderReviewRenderer`. The order `uuid` acts as a bearer credential. URL from `Order::getOrderReviewUrl()` / `Order::reviewUrlForHash()` and `{{order.review_url}}` |
| Customer portal "My Reviews" | `resources/public/customer-profile/Vue/MyReviews.vue`; menu item `reviews` in `CustomerProfileHandler` | Two tabs: to-be-reviewed (`type=pending`) and history. Review form fetched as HTML from `customer-profile/reviews/submission-form` |
| Admin list / single / add | `#/reviews`, `#/reviews/:id/view` (`resources/admin/Modules/Reviews/`) | Behind `reviews/manage`. `AddReviewModal.vue` writes admin-authored reviews |
| Admin settings | `#/settings/product-reviews` (`ReviewSettings.vue`) | Saves through `settings/modules` (`is_super_admin`) |
| Products admin | Reviews column (`ProductTable.js`), per-product "disable reviews" checkbox (`ProductStatus.vue`) | Both hidden while the module is off (`0a0f83ce58`) |
| Emails | `review_submitted_admin`, `review_approved_customer`, `review_replied_customer` | Defined in `EmailNotifications::getDefaultNotifications()`; templates `app/Views/emails/review/` |
| JSON-LD | `TemplateActions::renderProductJsonLd()` on `wp_head` → `ProductSchema` | `aggregateRating` + `review[]` only when `ProductSchema::reviewsVisible()`. See `dev-docs/product-schema.md` |

---

## The Module Switch

The on/off switch is `fluent_cart_modules_settings['reviews']['active']` (`yes`/`no`), read through `ModuleSettings::isActive('reviews')`. `ReviewModule::register()` hooks `fluent_cart/module_setting/default_values` to fill `active = 'yes'`, so **reviews are on by default** for a store that never saved the setting. `ProductReviewService::getReviewSettings()` exposes the same value as `reviews_enabled`, so code checks either form.

`ReviewModule` (`app/Modules/Reviews/ReviewModule.php`) is registered unconditionally (`app/Hooks/actions.php:42`). Its `register()` does four things:

| Concern | What it does |
|---|---|
| `fluent_cart/module_setting/fields` | Registers the `reviews` key as a valid module, `hidden => true`. The toggle lives on the dedicated Product Reviews settings page, not the generic module list. The key must stay registered: `ModuleSettingsController::saveSettings()` only keeps `ModuleSettings::validKeys()` |
| `fluent_cart/module_setting/default_values` | Defaults for `active`, `review_permission_mode`, `auto_approve_reviews`, `show_verified_badge`, `enable_star_rating`, `star_rating_required`, `reviews_per_page`. Pro merges its photo/vote keys in `ReviewsProInit` |
| `registerSidebarMenu()` | Adds "↳ Reviews" under Products in the WP sidebar. Gated on module active **and** `reviews/manage` |
| `registerProductPickerOptions()` | Answers `fluent_cart/advanced_filter_options_review_products` (products + variations for the Add Review picker), permission `reviews/manage` |
| `printStarColors()` on `wp_head` | Prints `<style id="fluent-cart-review-star-colors">` only when `fluent_cart/reviews/star_colors` changed the defaults |

### Every place that branches on the switch

| Layer | Location | Behaviour when off |
|---|---|---|
| Review blocks + shortcode registration | `app/Hooks/actions.php:119` | `ProductReviewsBlockEditor`, `WriteAReviewButton…`, `ProductReviewForm…`, `ProductReviewSummary…`, `ProductReviewList…`, `ProductReviewSummaryGroup…`, `ProductReviewsShortCode` not registered |
| Product Rating block | `actions.php:117` (always registered); `ProductRatingBlockEditor` (`inserter`, `reviews_active` editor data, `render()` returns `''`) | Block stays registered so card templates do not show "unsupported block". It is hidden from the inserter and renders nothing (`dca5a372b7`) |
| Product card stars | `ProductCardRender::renderStarRating()` | Returns early |
| Classic product page | `TemplateActions::isReviewModuleAvailable()` | `renderProductReviews()` no-op |
| JSON-LD | `ProductSchema::reviewsVisible()` | No `aggregateRating` / `review[]` |
| Public REST reads/writes | `ProductReviewService::isReviewEnabledForProduct()` (checks `reviews_enabled` first) | `public/reviews/*` → 404/403 |
| Order review page | `OrderReviewRenderer::resolveOrder()` | "unavailable" state |
| Customer portal | `CustomerProfileHandler` (unsets `reviews` menu item); `getReviewsByCustomer()` / `getReviewSubmissionForm()` → 404; `Start.js` route guard | Menu, route and endpoint all go dark |
| Customer portal assets | `AssetLoader` (`loadReviewSubmissionFormAssets()` only when active) | Form assets not enqueued |
| Admin menu (FluentCart top nav) | `AdminHelper` (`children['reviews']`) | Entry hidden |
| WP sidebar | `ReviewModule::registerSidebarMenu()` | Entry hidden |
| Admin SPA route | `resources/admin/routes.js` `reviews.beforeEnter` | Redirects to `dashboard` |
| Products table / editor | `ProductTable.js`, `ProductsTable.vue`, `ProductStatus.vue` (`modules_settings.reviews.active`) | Reviews column and per-product toggle hidden (`0a0f83ce58`) |
| Store Settings fields | `StoreSettings::fields()` (`api/StoreSettings.php:1724`) | Unsets Product Rating grid, "Show Reviews In Single Page" + note, Order Review page selector. Stored values survive (`dca5a372b7`) |
| Pages Setup / dashboard | `Pages::pages()` (`app/CPT/Pages.php:57`) | `order_review` page not offered, not created, not reported missing (`c42249a915`) |
| Email notifications | `EmailNotifications::getNotifications()` (`REVIEW_EVENTS`) | Review notifications neither listed nor sent. Stored config kept by name (`505ac1de3b`) |
| Pro | `ReviewsProInit::register()` returns before routes/hooks; `ProDBMigrator` skips the interactions table | No Pro review routes or hooks |

**Not gated on the switch:** the REST admin routes under `reviews/*` (only `reviews/manage`), the Product Reviews settings route `#/settings/product-reviews` (it holds the switch), and the `fct_product_reviews` table (always created).

---

## Two Further Switches

| Switch | Storage | Effect |
|---|---|---|
| Per product | `fct_product_details.other_info.reviews_enabled` = `no` | `isReviewEnabledForProduct()` false → no list/form/JSON-LD/REST for that product. **Card stars and the Product Rating block do not check it** (see the "Surprises" list in [03-data-storage-map.md](03-data-storage-map.md)) |
| Product page placement | `fluent_cart_store_settings.show_reviews_in_single_page` + filter `fluent_cart/single_product_page/show_reviews` | `TemplateActions::shouldShowReviewsOnProductPage()`; consulted by `ProductReviewRenderer::isVisibleFor()` only on `is_singular('fluent-products')` |

---

## Key Files — Core (`fluent-cart`)

| File | Role |
|---|---|
| `database/Migrations/ProductReviewsMigrator.php` | `fct_product_reviews` schema |
| `app/Models/ProductReview.php` | ORM model, scopes, relations (incl. Pro `votes()`) |
| `app/Helpers/Status.php` | `REVIEW_*` statuses, permission modes, status sets |
| `app/Modules/Reviews/ReviewModule.php` | Module registration, defaults, sidebar, product picker, star colours |
| `api/Resource/ProductReviewResource.php` | All row writes: `create`, `update`, `delete`, `bulkAction`, `bulkReply`, `recalculateProductRatings`, `getStatusCounts` |
| `app/Services/ProductReviewService.php` | Business rules: permission/grant/duplicate checks, slot lock, identity, settings, rating summary, My Reviews payloads, notice leases |
| `app/Services/ReviewSubmissionLimiter.php` | Per-identity hourly submission counter |
| `app/Http/Controllers/ProductReviewController.php` | Admin REST (`reviews/*`) |
| `app/Http/Controllers/FrontendControllers/ProductReviewFrontendController.php` | Public REST (`public/reviews/*`) + customer portal (`customer-profile/reviews*`) |
| `app/Http/Requests/ReviewRequest.php`, `ReviewCreateRequest.php`, `FrontendRequests/ReviewRequest.php` | Validation / sanitisation |
| `app/Http/Policies/ReviewPolicy.php` | `hasRoutePermissions()` |
| `app/Services/Filter/ReviewFilter.php` | Admin list filter (tabs, search, advanced filters, `fluent_cart/review/sort_query`) |
| `app/Events/ReviewCreated.php`, `ReviewApproved.php`, `ReviewReplied.php` | Domain events; the last two queue `*_async_private_handle` jobs |
| `app/Hooks/actions.php` | Module init, block registration, async handlers → `review_approved_done` / `review_replied_done` |
| `app/Services/Renderer/ProductReviewRenderer.php` | Storefront section, form, summary, CTA, stars, `isVisibleFor()` |
| `app/Services/Renderer/ReviewListRenderer.php` | Server-rendered review rows + pagination (first render and AJAX pages) |
| `app/Services/Renderer/ReviewThreadMarkup.php` | Shared avatar/date/stars/media markup |
| `app/Services/Renderer/ReviewModalRenderer.php` | Thread modal view |
| `app/Services/Renderer/OrderReviewRenderer.php` | Order review page |
| `app/Services/Reviews/LayoutPresets.php` | Block layout presets |
| `app/Hooks/Handlers/BlockEditors/Product*Review*BlockEditor.php`, `ProductRatingBlockEditor.php`, `WriteAReviewButtonBlockEditor.php`, `ProductReviewList/` | Block registration + server render |
| `app/Hooks/Handlers/ShortCodes/ProductReviewsShortCode.php`, `OrderReviewShortCode.php` | Shortcodes |
| `app/Services/Schema/ProductSchema.php` | Product JSON-LD incl. ratings |
| `app/Services/Email/EmailNotifications.php`, `EmailNotificationMailer.php`, `EmailPreviewService.php` | Notification definitions, send listeners, previews |
| `app/Services/ShortCodeParser/Parsers/ReviewParser.php` | `{{review.*}}` smartcodes |
| `app/Views/emails/review/{submitted/admin,approved/customer,replied/customer}.php` | Email bodies |
| `app/Models/Order.php` (`getOrderReviewUrl`, `reviewUrlForHash`), `Product.php` (`reviews()`), `OrderItem.php` (`product_reviews()`) | Model hooks into reviews |
| `resources/public/single-product/Reviews.js`, `ReviewForm.js`, `review-clamp.js`, `review-slider/`, `reviews.scss` | Storefront JS/CSS |
| `resources/public/order-review/order-review.js`, `.scss` | Order review page |
| `resources/admin/Modules/Reviews/*`, `Settings/ReviewSettings.vue`, `utils/table-new/ReviewTable.js` | Admin SPA |
| `resources/reviews-pro/reviews-pro.js` | Free-side shim entry for Pro assets |

## Key Files — Pro (`fluent-cart-pro`, `origin/develop`)

| File | Role |
|---|---|
| `app/Modules/Reviews/ReviewsProInit.php` | Defaults for Pro keys, migration on `fluent_cart/module/activated/reviews`, routes/hooks only while active, `review_media` in admin app data |
| `app/Modules/Reviews/Database/Migrations/ReviewInteractionsMigrator.php` | `fct_review_interactions` (votes; `report` type reserved) |
| `app/Modules/Reviews/Models/ReviewInteraction.php` | Interaction model, vote scopes |
| `app/Modules/Reviews/Http/reviews-api.php` | `public/reviews/{postId}/media/upload`, `public/reviews/vote/{reviewId}`, `public/reviews/{postId}/{reviewId}/reply` |
| `app/Modules/Reviews/Http/Controllers/ReviewMediaController.php`, `ReviewVoteController.php`, `ReviewThreadController.php` | Upload, vote, customer follow-up reply |
| `app/Modules/Reviews/Services/ReviewMediaService.php` | Attachment upload/claim/persist (`other_info.media` + `media_count`), orphan sweep |
| `app/Modules/Reviews/Services/ReviewService.php` | `fluent_cart/review/allow_threaded_replies` → free's `allow_multiple_replies` |
| `app/Modules/Reviews/Hooks/Handlers/*` | Media (submit/update/delete/status), votes (sort + cleanup), admin media, assets |
| `app/Modules/Reviews/Hooks/review-filters.php` | Media/vote enrichment of public, customer and admin payloads |
| `app/Database/ProDBMigrator.php` | Creates the interactions table when the module is active |

---

## Layering

| Layer | Owns | Must not |
|---|---|---|
| **Model** `ProductReview` | Table, casts, scopes, relations, `content`/`photo`/`meta`/`media` accessors | Business rules |
| **Resource** `ProductReviewResource` (static) | Every insert/update/delete of `fct_product_reviews`, trust-field assignment, `other_info` system-key protection, rating recalculation, approval event on update | Permission or grant decisions |
| **Service** `ProductReviewService` (static) | Who may submit, which identity/slot, order grants, item resolution, settings, payload shaping, slot lock, notice leases | Writing review rows directly (it delegates to the Resource; notice leases are the exception — atomic `JSON_MERGE_PATCH` UPDATEs on `other_info`) |
| **Controller** (admin / frontend) | Request parsing, rate limit, orchestration order (create → hooks → re-read → events), response shaping, hiding identity columns | Aggregation, SQL |
| **Renderer** | HTML for storefront, list rows, modal, order page, cards | Writes (except `getProductRatingSummary()` backfill, which it triggers indirectly) |
| **Events** | `review_created`, `review_approved`(+`_done`), `review_replied`(+`_done`) | Sending email synchronously (the `_done` jobs and the mailer do) |

---

## Request Flows

### Storefront submit — `POST public/reviews/{postId}` (`ProductReviewFrontendController::submitReview`)

```
1. item_id + order_hash read from request
   → ProductReviewService::resolveOrderGrant(postId, hash, itemId)
       (order by fct_orders.uuid, success status, line for post/variation)
2. Rate limit  → ReviewSubmissionLimiter::increment(identity)
       identity: g<orderId> (limit max(5, grantProductCount+2)) | u<userId> | ip_<md5>  (limit 5/h) → 429
3. Product must be published → 404
4. resolveReviewItem() → null = 422; simple product collapses item to 0; re-resolve grant
   itemId && !grant → 403
5. canSubmitReview()  (product toggle, permission mode unless grant, duplicate in (product,item) slot)
   + filter fluent_cart/review/can_submit                                      → 403
6. Validate: content required, rating required if isStarRatingRequired()      → 422
7. Build row: status = auto_approve ? approved : pending
   identity: grant buyer  |  logged-in user (+customer)  |  typed guest name/email
   is_verified = isVerifiedPurchase() (success-status orders) on grant / logged-in paths
   order_id = grant id when a grant exists
8. applySubmissionStatusFilter()  (fluent_cart/review/submission_status — may only demote approved→pending)
9. applySubmitDataFilter()        (fluent_cart/review/submit_data, trust fields re-imposed after)
10. claimReviewSlot()  — INSERT IGNORE into wp_options `fct_review_lock_…`      → 409
11. canSubmitReview() re-check under the lock                                    → 409
12. ProductReviewResource::create()
       → recalculateProductRatings() if approved top-level
13. releaseReviewSlot() (finally)
14. do_action fluent_cart/review/after_submit   (Pro: attach media, may save other_info)
15. re-read → ReviewApproved::dispatchIfApproved()   → fluent_cart/review_approved
       → afterDispatch queues fluent_cart/review_approved_async_private_handle
16. ReviewCreated->dispatch()                        → fluent_cart/review_created
       → EmailNotificationMailer: review_submitted_admin (top-level only)
17. filter fluent_cart/review/submit_success_message, fluent_cart/review/submit_response
```

On an auto-approved submit, `review_approved` fires **before** `review_created`.

### Approval → customer email

```
admin PUT reviews/{id}  /  bulk-action approve  /  admin POST reviews (status approved)  /  auto-approve submit
  → ReviewApproved::dispatchIfApproved(review, previousStatus)   (skips replies, non-approved, approved→approved)
  → do_action fluent_cart/review_approved
  → as_enqueue_async_action fluent_cart/review_approved_async_private_handle {review_id}
       (job, actions.php) re-reads row; still approved top-level?
  → do_action fluent_cart/review_approved_done {review, product}
       → EmailNotificationMailer: resolveNotificationRecipient()
         → claimApprovalNotice() lease in other_info → send → record/settle
```

The reply flow is the same shape: `ReviewReplied::dispatchIfStoreReply()` (store replies only, after commit) → `review_replied` → job → `review_replied_done` (reply **and** parent still approved) → `review_replied_customer`, with a `reply_notice` lease on the reply row. The mailer skips the send when the replier is the reviewer (same user id or same address).

### Moderation / aggregate recalculation

| Trigger | Recalc? | Events |
|---|---|---|
| `Resource::create()` top-level, status approved | yes | none from Resource (controllers dispatch) |
| `Resource::update()` status or rating changed | yes | `ReviewApproved::dispatchIfApproved($review, $oldStatus)` |
| Admin `update` status changed | via Resource | also `fluent_cart/review/admin_status_changed` |
| `Resource::bulkAction()` (approve/pending/spam/trash/delete, ≤50 ids) | always, batched over affected products | approve → `dispatchApprovedEventsForBulk()`; delete → `before_delete` per row + `after_delete` |
| `Resource::delete()` (review + its replies) | if the deleted row was approved | `before_delete`, `after_delete` |
| `getProductRatingSummary()` with no `rating_breakdown` key | backfill once (transient lock 60 s) | — |
| `getProductsRatingSummary()` over reviewed products with no `rating_breakdown` key | recalculated, at most 50 per request | — |

### Admin add review — `POST reviews` (`ProductReviewController::create`)

`resolveReviewItem()` (422 on foreign variation) → `buildAdminReviewData()` (guest-shaped: `user_id` 0, `customer_id` matched by email, `order_id` null, admin picks status + verified) → `applySubmitDataFilter()` → `Resource::create()` → `fluent_cart/review/after_submit` → `fluent_cart/review/admin_store_media` (if files) → re-read → `ReviewApproved::dispatchIfApproved()`. **No** permission mode, duplicate check, rate limit, slot lock, or `ReviewCreated`.

### Customer edit — `PUT public/reviews/{postId}/{reviewId}`

Nonce required; logged-in owner of a top-level row only (`user_id` match). Whitelist `content`/`rating`/`title` (after `fluent_cart/review/update_data`). An approved review goes back to `pending` unless auto-approve. Then `applyUpdateStatusFilter()` runs (`fluent_cart/review/update_status`, approved → pending only). Then `Resource::update()` → `fluent_cart/review/after_update`.

---

## REST Routes

| Method | Route | Handler | Gate |
|---|---|---|---|
| GET | `reviews` | `ProductReviewController::index` | `ReviewPolicy` + `reviews/manage` |
| POST | `reviews` | `create` | same |
| GET | `reviews/stats` | `stats` | same |
| GET/PUT/DELETE | `reviews/{id}` | `find` / `update` / `delete` | same |
| POST | `reviews/bulk-action` | `bulkAction` | same |
| POST | `reviews/{id}/reply` | `reply` | same |
| DELETE | `reviews/{reviewId}/replies/{replyId}` | `deleteReply` | same |
| POST | `reviews/bulk-reply` | `bulkReply` | same |
| GET | `public/reviews/{postId}` | `ProductReviewFrontendController::getReviews` | `PublicPolicy` |
| GET | `public/reviews/{postId}/summary` | `getRatingSummary` | `PublicPolicy` |
| POST | `public/reviews/{postId}` | `submitReview` | `PublicPolicy` (no nonce check, by design) |
| PUT | `public/reviews/{postId}/{reviewId}` | `updateReview` | `PublicPolicy` + `X-WP-Nonce` |
| GET | `public/reviews/{postId}/{reviewId}/replies` | `getReplies` | `PublicPolicy` |
| GET | `public/reviews/{postId}/{reviewId}/modal` | `getModalView` | `PublicPolicy` |
| GET | `customer-profile/reviews` (`?type=pending`) | `getReviewsByCustomer` | `CustomerFrontendPolicy` |
| GET | `customer-profile/reviews/submission-form` | `getReviewSubmissionForm` | `CustomerFrontendPolicy` |
| POST | `public/reviews/{postId}/media/upload` | Pro `ReviewMediaController::upload` | `PublicPolicy` |
| POST | `public/reviews/vote/{reviewId}` | Pro `ReviewVoteController::vote` | `PublicPolicy` + nonce, logged-in only |
| POST | `public/reviews/{postId}/{reviewId}/reply` | Pro `ReviewThreadController::submitReply` | `PublicPolicy`; requires `allow_threaded_replies` |
| GET | `settings/modules`, POST `settings/modules` | `ModuleSettingsController` | `StoreSettingsPolicy` + `is_super_admin` |

Admin routes: `app/Http/Routes/api.php:984`. Public: `frontend_routes.php:107`. Customer: `frontend_routes.php:102-103`.

---

## Free / Pro Boundary

| Capability | Free | Pro |
|---|---|---|
| Replies per review | One store reply (`isMultipleRepliesAllowed()` is hard `false` without Pro) | `fluent_cart/review/allow_threaded_replies` (default `false`) → multiple + customer follow-ups |
| View modes | `list` only (`resolveViewMode()`) | `grid`, `slider`, `masonry` |
| Photo styling (flush/backdrop) | no (`isPhotoStylingAllowed()`) | yes |
| Photos | no upload pipeline; admin `admin_store_media` action is a no-op | upload, claim, attach, auto-approve rules |
| Helpful votes / "Most helpful" sort | relation stub `ProductReview::votes()` | `fct_review_interactions`, vote endpoint |
