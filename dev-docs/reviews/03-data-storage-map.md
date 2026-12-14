# Product Reviews — Data Storage Map

> **Last updated:** 2026-10-01
> See [README.md](README.md) for the full file map.

---

## Where Each Piece of Review Data Lives

### Review content and identity

| Data | Table / Key | Written by | Read by |
|---|---|---|---|
| Review row (body, title, rating, status) | `fct_product_reviews` (`parent_id IS NULL`) | `ProductReviewResource::create()` (from `ProductReviewFrontendController::submitReview()`, `ProductReviewController::create()`), `::update()` (admin `update`, customer `updateReview`), `::bulkAction()` (status only) | `ProductReviewResource::get()` (public list), `ReviewFilter` (admin list), `ProductReviewService::getCustomerReviewsPayload()`, `ProductSchema::reviewNodes()`, `ReviewModalRenderer`, `ReviewParser` |
| Store reply | `fct_product_reviews` (`parent_id` set, `is_admin_reply = 1`, `rating NULL`, `status = approved`) | `ProductReviewController::reply()` / `bulkReply()` via `ProductReviewService::buildAdminReplyData()` | `getReplies()` endpoint, `ReviewModalRenderer`, admin `find()` (`replies` eager load) |
| Customer follow-up reply (Pro) | `fct_product_reviews` (`parent_id` set, `is_admin_reply = 0`) | Pro `ReviewThreadController::submitReply()` (author of an approved review only; requires `allow_threaded_replies`) | same as store reply |
| Reviewed variation | `fct_product_reviews.item_id` (`fct_product_variations.id`, `NULL` = product) | submit (only with an order grant for that variation) / admin create, both via `ProductReviewService::resolveReviewItem()` | `scopeToItem()` (duplicate slot), `attachItemLabels()` → `item_label` attribute (name read live from `variation_title`, never copied) |
| Authorising order | `fct_product_reviews.order_id` | `submitReview()` when `resolveOrderGrant()` returned an order | `scopeToIdentity()` for order-keyed slots; `order()` relation in admin |
| Reviewer identity | `user_id`, `customer_id`, `reviewer_name`, `reviewer_email` | `submitReview()` (grant buyer / logged-in user / typed guest), `buildAdminReviewData()` (guest-shaped, `user_id` 0, customer matched by email) | Duplicate guard + slot lock (`effectiveReviewerIdentity()`), My Reviews (`scopeReviewsOfCustomer()`), owner edit (`user_id` match), notifications (`resolveNotificationRecipient()`) |
| Verified-purchase flag | `fct_product_reviews.is_verified` | `submitReview()` via `isVerifiedPurchase()` (an order in `Status::getOrderSuccessStatuses()` containing the product); admin create (modal checkbox); admin `update` (top-level only) | `verified_only` list filter, renderers when `show_verified_badge = yes`, Review Item verified-badge block |
| Submitter IP | `fct_product_reviews.ip_address` | `ProductReviewResource::create()` | Nobody in core (hidden attribute) |
| Reviewer avatar | not stored on the review; usermeta `fc_customer_photo_url` or Gravatar | customer profile upload | `ProductReview::getPhotoAttribute()` → `Helper::getUserAvatarUrl()` |

### Rating aggregates

| Data | Table / Key | Written by | Read by |
|---|---|---|---|
| Average rating | `fct_product_details.other_info.average_rating` | `ProductReviewResource::recalculateProductRatings()` | `ProductReviewService::getProductRatingSummary()` (summary section/blocks, `GET public/reviews/{id}/summary`, `ProductSchema`), `ProductCardRender::renderStarRating()` / `renderStarRatingBlock()`, `ProductRatingBlockEditor` (`minAverageRating`), `ProductController` (`avg_rating`), `ProductReviewController::stats()` (`avg_rating`) |
| Review count | `fct_product_details.other_info.review_count` | same | same readers (`ProductController` → `reviews_count`; rating block `minReviewCount`) |
| Star breakdown | `fct_product_details.other_info.rating_breakdown` | same, plus the one-time backfill in `getProductRatingSummary()` | `getProductRatingSummary()` → summary histogram |
| Combined summary (several products) | sums of `other_info.review_count` and `other_info.rating_breakdown` across the listed products | nothing new; reviewed products missing a breakdown are recalculated first, at most `MAX_SUMMARY_CACHE_REPAIRS` (50) per request | `ProductReviewService::getProductsRatingSummary()` → multi-product summary card, `GET public/reviews/all?include_summary=1` |
| Backfill throttle | transient `fct_rating_backfill_{postId}` (60 s) | `getProductRatingSummary()` | same |
| Status tab counts | not stored — `GROUP BY status` | — | `ProductReviewResource::getStatusCounts()` → `GET reviews/stats` |

`recalculateProductRatings()` is called by: `create()` (approved top-level), `update()` (status or rating changed), `delete()` (deleted row was approved), `bulkAction()` (always, once over all affected products), and the summary backfill. Anything that changes a review's status or rating **without** going through `ProductReviewResource` leaves the cache stale. There is no compatibility seam like the old `ReviewCommentHandler`.

### Media (Pro)

| Data | Table / Key | Written by | Read by |
|---|---|---|---|
| Photo files | `wp_posts` (`post_type = attachment`) + uploads dir | `ReviewMediaService::uploadFile()` (storefront `media/upload`), `AdminReviewMediaHandler` on `fluent_cart/review/admin_store_media` | `wp_get_attachment_url()` |
| Photo references | `fct_product_reviews.other_info.media[]` `{attachment_id, url, type, name, size}` | `ReviewMediaService::persistMediaItems()` (attach on `after_submit` / `after_update`, sync on edit) | `ProductReview::media` accessor, Pro `public_response` / `customer_reviews_response` / `admin_single_response` filters, `submitReview()` response `media` |
| Photo count | `fct_product_reviews.media_count` | same save as `media` | `scopeWithMedia()` (`has_media` filter), Pro gallery query |
| Unclaimed upload marker | postmeta `_fct_pending_review` `{post_id, user_id, claim_token, uploaded_at}`, `_fct_pending_review_at`, `_fct_pending_review_bucket` | `ReviewMediaService::uploadFile()`; deleted on claim | claim check in `attachMediaToReview()`; quota `getPendingMediaCount()`; sweep `cleanupOrphanedMedia()` on `fluent_cart/scheduler/daily_tasks` |
| In-flight attach request | `other_info.pending_media_ids`, `other_info.media_claim_tokens` | Pro `injectMediaData()` via `fluent_cart/review/submit_data` | Pro attach handler, which then unsets both |
| Deleted with the review | attachments + votes | Pro `ReviewMediaHandler` (`before_delete` / `after_delete`), `ReviewVoteHandler::cleanupVotes` | — |

### Votes (Pro)

| Data | Table / Key | Written by | Read by |
|---|---|---|---|
| Helpful / not helpful | `fct_review_interactions` (`type = vote`, `value` ±1) | `ReviewVoteController::vote()` (logged in, not own review, toggle/flip via `updateOrCreate`) | `public_response` filter (`helpful_count`, `not_helpful_count`, `user_vote`), "Most helpful" sort (`ReviewVoteHandler::handleHelpfulSort`), admin `vote_counts` |
| Reports | `fct_review_interactions` (`type = report`, `note`) | **nothing** — constant and scope only | nothing |

### Notifications

| Data | Table / Key | Written by | Read by |
|---|---|---|---|
| Approval email lease | `fct_product_reviews.other_info.approval_notice{,_at,_token,_delivered}` (review row) | `ProductReviewService::claimApprovalNotice()` / `recordApprovalNoticeDeliveries()` / `settleApprovalNotice()` from `EmailNotificationMailer` on `fluent_cart/review_approved_done` | same; `deliveredApprovalNotices()` on retry |
| Reply email lease | `other_info.reply_notice{,_at,_token,_delivered}` (reply row) | `claimReplyNotice()` / … on `fluent_cart/review_replied_done` | same |
| Notification on/off, subject, body | `fct_meta` (`object_type = email_notification`, `meta_key = email_notifications_config`), keys `review_submitted_admin`, `review_approved_customer`, `review_replied_customer` | Email notification settings screen | `EmailNotifications::getNotifications()` (drops `REVIEW_EVENTS` while the module is off) |
| Pending async jobs | Action Scheduler: `fluent_cart/review_approved_async_private_handle` `{review_id}`, `fluent_cart/review_replied_async_private_handle` `{reply_id}`, group `fluent-cart` | `ReviewApproved::afterDispatch()`, `ReviewReplied::afterDispatch()` | handlers in `app/Hooks/actions.php` → `*_done` hooks |

### Settings

| Data | Table / Key | Written by | Read by |
|---|---|---|---|
| Module switch | `wp_options.fluent_cart_modules_settings` → `reviews.active` | `ReviewSettings.vue` → `POST settings/modules` → `ModuleSettingsController::saveSettings()` → `ModuleSettings::saveSettings()` | `ModuleSettings::isActive('reviews')`; `getReviewSettings()['reviews_enabled']` |
| Core review settings | same option, `reviews.{review_permission_mode, auto_approve_reviews, show_verified_badge, enable_star_rating, star_rating_required, reviews_per_page}` | same | `ProductReviewService::getReviewSettings()` (per-request cache, `resetReviewSettingsCache()`) |
| Pro review settings | same option, `reviews.{enable_photo_reviews, auto_approve_photo_reviews, max_photos_per_review, max_photo_size_mb, allowed_photo_types, enable_helpful_votes}` | same | `getReviewSettings()` (merged through), Pro `ReviewMediaService` getters, vote controller |
| Defaults | not stored — `fluent_cart/module_setting/default_values` | `ReviewModule::register()`, `ReviewsProInit::register()` | `ModuleSettings::getAllSettings()` |
| Per-product toggle | `fct_product_details.other_info.reviews_enabled` (`yes`/`no`, absent = yes) | product editor checkbox (`ProductStatus.vue`) → `ProductUpdateRequest` → `ProductDetailResource` (array merge) | `isReviewEnabledForProduct()` / `primeReviewsEnabled()`, `getPendingReviewProducts()` |
| Order review page | `wp_options.fluent_cart_store_settings.order_review_page_id` | Store Settings → Pages Setup; `Pages::createPages()` | `StoreSettings::getOrderReviewPage()` → `Order::reviewUrlForHash()` |
| Show reviews on product page | `fluent_cart_store_settings.show_reviews_in_single_page` | Store Settings → Product Page | `TemplateActions::shouldShowReviewsOnProductPage()` |
| Card rating visibility | `fluent_cart_store_settings.show_rating_in_shop`, `show_rating_in_relevant` | Store Settings → Product Rating | `ProductCardRender::renderStarRating()`, `ProductRatingBlockEditor::render()` |
| Star colours | not stored — filter `fluent_cart/reviews/star_colors` | theme / add-on code | `ProductReviewRenderer::starColors()` → `ReviewModule::printStarColors()` |

### Storefront plumbing

| Data | Table / Key | Written by | Read by |
|---|---|---|---|
| Submission slot lock | `wp_options` row `fct_review_lock_{postId}[_i{itemId}]_{u{userId} \| c{customerId} \| e{md5(email)}}`, value `"{timestamp}:{uuid}"`, autoload `no` | `ProductReviewService::claimReviewSlot()` (`INSERT IGNORE`; stale after `REVIEW_LOCK_TTL` 120 s, reclaimed by CAS UPDATE) | `releaseReviewSlot()` (compare-and-delete on the owner value) |
| Submission rate limit | object cache `fluent_cart_reviews:fct_review_rate_{identity}`, else transient `fct_review_rate_{identity}` `{count, expires}` under `GET_LOCK` (1 h) | `ReviewSubmissionLimiter::increment()` — identity `g{orderId}`, `u{userId}` or `ip_{md5}` | `submitReview()` (limit 5, or `grantProductCount + 2` for a grant) |
| Pro rate limits | object cache group `fct_rate_limit` / transients: `fct_review_vote_user_{id}` (10/min), `fct_review_upload_user_{id}` / `fct_review_upload_{md5 ip}` | Pro `RateLimitsTrait::atomicIncrement()`, `ReviewUploadLimiter` | same |
| Review List block composition | `wp_options` row `fct_review_item_composition_{clientId}-{sha256(markup):12}` `{set_at, markup, owner, client_id}`, autoload `no`, retention 30 days; sweep cursor `fct_review_composition_sweep_cursor` | `InnerBlocks::rememberComposition()` on render | `InnerBlocks::composition()` → `ProductReviewListBlockEditor::minRatingOfComposition()` / `savedRowRenderer()` (AJAX pages rebuild the editor's row and `minRating` floor from `client_id`) |
| Order review credential | `fct_orders.uuid` (no separate hash column or meta) | checkout (order creation) | `resolveOrderGrant()`, `OrderReviewRenderer`, `Order::getOrderReviewUrl()`, `{{order.review_url}}` (`OrderParser::getReviewUrl()`) |
| Per-request memos | static properties `$grantCache`, `$orderCache`, `$reviewsEnabledCache`, `$visitorCustomerCache`, `$reviewSettingsCache` | `ProductReviewService` | same; cleared by `resetRuntimeCache()` (tests) |

---

## Derived, Not Stored

| Question | Computed by | Predicate |
|---|---|---|
| Has this order line been reviewed? (order review page) | `OrderReviewRenderer::reviewedSlots()` | `scopeToIdentity(effectiveReviewerIdentity($order))` + `post_id IN` + status in `getReviewDuplicateStatuses()`, keyed `"{post_id}:{item_id}"` |
| Which purchased products still need a review? (My Reviews "To review") | `ProductReviewService::getPendingReviewProducts()` | Customer's last 50 orders, ≤200 candidate lines. Excludes products with any active review by the customer (`activeReviewsOfCustomerQuery()`, **product-level**, any `item_id`), products toggled off, and unpublished products. Any order status counts |
| How many reviews has the customer written? | `countCustomerReviews()` | top-level, `getReviewAuthorVisibleStatuses()`, user id OR customer/account emails |
| Can this visitor submit? | `canSubmitReview()` | product toggle → permission mode (skipped with a grant) → duplicate in `(post_id, item_id)` slot |
| Is this a verified purchase? | `isVerifiedPurchase()` | `fct_order_items.post_id` in an order with a success status for the customer. Snapshot at submit time into `is_verified`; never recomputed |
| Reply count per review (public list) | `getPublicReviewsPayload()` | `withCount` approved replies |
| Item label | `attachItemLabels()` | live `fct_product_variations.variation_title` |

---

## Read Paths Must Agree

These pairs share one predicate on purpose. If you change one side, change the other:

| Pair | Shared predicate |
|---|---|
| Duplicate guard ↔ order-review "reviewed" state ↔ slot lock | `effectiveReviewerIdentity()` + `scopeToIdentity()` + `scopeToItem()` + `getReviewDuplicateStatuses()` |
| My Reviews history ↔ "To review" exclusion | `activeReviewsOfCustomerQuery()` (`scopeReviewsOfCustomer()` + `getReviewAuthorVisibleStatuses()`) |
| Card / summary / admin counts ↔ status tab "approved" | `review_count` = approved top-level, rated or not |
| Add Review picker ↔ write path | `ProductReviewService::itemTypedProductIds()` (via `productHasItems()` / `resolveReviewItem()`) |
| Page reviews ↔ JSON-LD reviews | `ProductReviewRenderer::isVisibleFor()` |

---

## Surprises / Inconsistencies Spotted (Not Fixed)

1. **Per-product toggle not honoured by stars.** `ProductCardRender::renderStarRating()` / `renderStarRatingBlock()` and `ProductRatingBlockEditor::render()` check the module switch and the store toggles, but not `other_info.reviews_enabled`. A product with reviews disabled keeps showing its cached stars on shop and related cards. The product page and JSON-LD hide them.
2. **Possible stale overwrite of the aggregate (not reproduced).** `ProductStatus.vue` edits `product.detail.other_info` as a whole object, and `ProductDetailResource` merges the submitted `other_info` over the stored one with `array_merge`. If the editor payload carries `average_rating` / `review_count` / `rating_breakdown` as loaded, saving a product after a review was approved elsewhere would write the old numbers back. Needs a run to confirm.
3. **Settings page permission mismatch.** The `#/settings/product-reviews` route and its Store Settings card require `reviews/manage` (granted to the Manager role). Load and save go through `settings/modules`, which requires `is_super_admin`. A reviews moderator can open the page but cannot load or save it.
4. **`ReviewInteraction::TYPE_REPORT`** and the `note` column have no writer or reader. The table comment says "vote | report"; only votes exist.
5. **Admin "All" tab includes spam and trash.** `ReviewFilter` and `getStatusCounts()['all']` apply no status exclusion. Trash is a status, never purged.
6. **Granularity mismatch.** The order-review page tracks reviewed state per `(product, item)`. My Reviews "To review" excludes a product once **any** review of it exists, so the two surfaces can disagree about a multi-variation purchase.
7. **No cascade on product delete**, and no data migration from the pre-squash `wp_comments` storage (see [02](02-database-schema.md#migration-and-upgrade-behaviour)).
8. **Model docblock drift** in `ProductReview.php` (`$type` property, media item shape). See [02](02-database-schema.md#model-docblock-drift).
9. **`ReviewModule::registerSidebarMenu()` docblock** says the entry is "Always visible", but the body returns early when the module is off or the user lacks `reviews/manage`.
