# Product Reviews — Hooks & Extension Points

> **Last updated:** 2026-10-15
> See [README.md](README.md) for the full file map.

Source of truth: core `develop` (squash `31ebe39e9e` + follow-ups) and fluent-cart-pro
`origin/develop` (`2511d840`, "photo reviews, helpful votes and replies"). Every
`file:line` below was verified against those trees on 2026-10-01. Pro paths are relative
to `fluent-cart-pro/`; everything else is core.

---

## Lifecycle actions (data written)

| Hook | Args | Fired in | Listeners |
|---|---|---|---|
| `fluent_cart/review/after_submit` | `ProductReview $review, $request` | `ProductReviewFrontendController::submitReview()` `:487` (storefront, after insert, before `ReviewApproved`/`ReviewCreated`); `ProductReviewController::create()` `:125` (admin Add Review — deliberately the same hook) | Pro `ReviewMediaHandler::attachMediaToReview` |
| `fluent_cart/review/admin_store_media` | `['review' => ProductReview, 'files' => File[]]` | `ProductReviewController::create()` `:136`, only when the request carries `files` | Pro `AdminReviewMediaHandler::storeMedia` |
| `fluent_cart/review/after_update` | `array $result` (`['message', 'data' => ProductReview]` envelope from `ProductReviewResource::update()`), `$request` | `ProductReviewFrontendController::updateReview()` `:681` (customer edit only) | Pro `ReviewMediaHandler::attachMediaOnUpdate` (unwraps `data`) |
| `fluent_cart/review/admin_status_changed` | `ProductReview $updated, string $oldStatus, string $newStatus` | `ProductReviewController::update()` `:234`, single-review status change only | none |
| `fluent_cart/review/before_delete` | `ProductReview $review` | `ProductReviewResource::delete()` `:421`; `ProductReviewResource::bulkAction('delete')` `:490` (once per row). **Inside the DB transaction**; not fired for the cascaded replies | Pro `ReviewMediaHandler::cleanupMedia` (captures refs), `ReviewVoteHandler::cleanupVotes` (deletes `fct_review_interactions` rows) |
| `fluent_cart/review/after_delete` | `['reviews' => ProductReview[]]` | `ProductReviewResource::delete()` `:439`; `bulkAction('delete')` `:523` — after commit | Pro `ReviewMediaHandler::cleanupDeletedMedia` (deletes attachments captured in `before_delete`) |

---

## Domain events (`EventDispatcher` → `do_action($hook, toArray())`)

`EventDispatcher::dispatch()` (`app/Events/EventDispatcher.php:15`) runs listeners, then
`afterDispatch()`, then `do_action($this->hook, $this->toArray())`. None of the review
events create activity rows (`shouldCreateActivity()` → `false`).

| Hook | Payload | Dispatched from | Listeners |
|---|---|---|---|
| `fluent_cart/review_created` | `['review', 'product']` | `ProductReviewFrontendController::submitReview()` `:499` — storefront only; **not** admin Add Review, **not** replies | `EmailNotificationMailer` `:153` (admin "review submitted" mail, top-level only) |
| `fluent_cart/review_approved` | `['review', 'product']` | `ReviewApproved::dispatchIfApproved()` (`app/Events/ReviewApproved.php:43`) from: frontend submit `:495`, admin create `ProductReviewController.php:153`, `ProductReviewResource::update()` `:268`, bulk approve `dispatchApprovedEventsForBulk()` `:567`. Transition-only (skips replies, non-approved, already-approved) | none (use `_done`) |
| `fluent_cart/review_replied` | `['reply', 'review', 'product']` | `ReviewReplied::dispatchIfStoreReply()` from `ProductReviewController::reply()` `:375` and `ProductReviewResource::bulkReply()` `:377`. Store replies only (`is_admin_reply`) | none (use `_done`) |
| `fluent_cart/review_approved_async_private_handle` | `['review_id' => int]` | Action Scheduler job queued by `ReviewApproved::afterDispatch()` | `app/Hooks/actions.php:221` → fires `_done` |
| `fluent_cart/review_replied_async_private_handle` | `['reply_id' => int]` | queued by `ReviewReplied::afterDispatch()` | `app/Hooks/actions.php:252` → fires `_done` |
| `fluent_cart/review_approved_done` | `['review', 'product']` | `app/Hooks/actions.php:216` — re-reads the row; fires only if still an approved top-level review | `EmailNotificationMailer` `:173` (customer "review approved", lease-guarded once-only) |
| `fluent_cart/review_replied_done` | `['reply', 'review', 'product']` | `app/Hooks/actions.php:246` — only if reply and parent are both still approved | `EmailNotificationMailer` `:214` (customer "store replied"; skipped when the replier is the reviewer) |

**Integrations should hang on the `_done` hooks**, not the raw event hooks — the raw hook
fires before the media hooks settle and may describe a review that is later held back
or deleted (`ReviewApproved::afterDispatch()` docblock).

---

## Moderation & submission filters

| Hook | Args → return | Fired in | Notes / listeners |
|---|---|---|---|
| `fluent_cart/review/can_submit` | `array $canSubmit` (`['can_submit' => bool, 'message' => string]`), `int $postId`, `$request` | `ProductReviewFrontendController::submitReview()` `:296` and again under the slot lock `:466` | Must return an array with `can_submit`; anything else is a 403/409. No listeners |
| `fluent_cart/review/submission_status` | `string $status`, `array $reviewData`, `$request` | `ProductReviewService::applySubmissionStatusFilter()` `:1224`, called from frontend submit `:422` | **Downgrade-only**: only `approved → pending` is honoured; unknown statuses ignored. Pro `holdPhotoReviewForModeration` |
| `fluent_cart/review/submit_data` | `array $reviewData`, `$request`, `int $postId` | `ProductReviewService::applySubmitDataFilter()` `:1271`; called from frontend submit `:430` and admin create `ProductReviewController.php:110` | Trust fields (`post_id`, `item_id`, `status`, `is_verified`, `is_admin_reply`, `user_id`, `customer_id`, `order_id`) are captured before and re-imposed after. Pro `injectMediaData` (stashes `meta.pending_media_ids`/`media_claim_tokens`) |
| `fluent_cart/review/update_data` | `array $updateData`, `$request`, `$postId`, `$reviewId` | `ProductReviewFrontendController::updateReview()` `:654` | Whitelisted to `content`/`rating`/`title` afterwards. No listeners |
| `fluent_cart/review/update_status` | `string $status`, `['data', 'request', 'review']` | `ProductReviewService::applyUpdateStatusFilter()` `:1189`, called from `updateReview()` `:668` | Only runs when status is `approved`; only `pending` is honoured. Pro `holdPhotoEditForModeration` |
| `fluent_cart/review/submit_success_message` | `string $message`, `ProductReview $review` | `submitReview()` `:505` | No listeners |
| `fluent_cart/review/submit_response` | `array $payload` (`message`, `review`, `media`, `can_edit` on create), `$review`, `$request`, `bool $isUpdate` | `submitReview()` `:531` (`false`); `updateReview()` `:693` (`true`) | On update the 2nd arg is the **pre-update** row. Pro `reportRejectedPhotos` (adds `media_rejected`, appends count to `message`) |
| `fluent_cart/review/admin_submit_response` | `array $payload` (`message`, `review`) | `ProductReviewController::create()` `:156` | Pro `reportRejectedPhotos` |
| `fluent_cart/review_duplicate_statuses` | `array` (default `[approved, pending]`) | `Status::getReviewDuplicateStatuses()` `app/Helpers/Status.php:388` | Which statuses block a second review from the same identity. No listeners |
| `fluent_cart/review/allow_multiple_replies` | `bool` (default `false`) | `ProductReviewService::isMultipleRepliesAllowed()` `:102` | **Short-circuits to `false` without Pro** before the filter runs. Pro bridges `fluent_cart/review/allow_threaded_replies` onto it (`review-filters.php:196`) |

---

## Read / payload filters

| Hook | Args → return | Fired in | Listeners |
|---|---|---|---|
| `fluent_cart/review/public_response` | `array $responseData` (`['reviews' => paginator array]`), `$postId` | `ProductReviewService::getPublicReviewsPayload()` `:1386` (REST `getReviews` + server-rendered first page) | Pro `review-filters.php:11` — adds `media`, `photo_gallery` (≤20), `helpful_count`/`not_helpful_count`/`user_vote` |
| `fluent_cart/review/customer_reviews_response` | `array $responseData`, `['customer' => Customer]` | `ProductReviewService::getCustomerReviewsPayload()` `:1635` (customer dashboard "My Reviews") | Pro `review-filters.php:146` — adds `media` |
| `fluent_cart/review/admin_single_response` | `array $responseData` (`review`, `allow_multiple_replies`), `ProductReview $review` | `ProductReviewController::find()` `:192` | Pro `review-filters.php:175` — adds `vote_counts`, `review_media` |
| `fluent_cart/review/advanced_filters` | `Builder $query`, `array $advancedFilters`, `array $params` | `ProductReviewResource::get()` `:62`, only when `filter_type=advanced` | **No listener in core or Pro** (comment claims Pro saved views) |
| `fluent_cart/review/sort_query` | `Builder $query`, `$sortBy`, `$sortOrder` | `ProductReviewResource::get()` `:92` (`$sortBy`, `$sortOrder`); `ReviewFilter::applySort()` `app/Services/Filter/ReviewFilter.php:238` (admin list — raw `sort_by`, `$this->sortType`) | Pro `ReviewVoteHandler::handleHelpfulSort` (`sort_by=helpful`) |
| `fluent_cart/review/sort_options` | `array` (`'created_at-DESC' => label`, …) | `ProductReviewRenderer::renderControls()` `:1569`; `InnerBlocks::sortOptions()` `ProductReviewList/InnerBlocks/InnerBlocks.php:500` | Pro `ReviewVoteHandler::addSortOptions` (`helpful-DESC`, when votes on) |

### Reviewer identity (storefront privacy)

Added in #3170 (`692be019d`). Frontend display only; no setting stores them. Verified 2026-10-15.

| Hook | Args → return | Fired in | Notes |
|---|---|---|---|
| `fluent_cart/review/show_reviewer_name` | `bool true` | `ProductReviewService::showsReviewerName()` `:1716` | `false` drops the name everywhere below; wins over the format filter |
| `fluent_cart/review/show_reviewer_avatar` | `bool true` | `ProductReviewService::showsReviewerAvatar()` `:1725` | `false` drops the avatar **and** `photo` (the Gravatar URL carries an email hash) |
| `fluent_cart/review/reviewer_name_format` | `string 'full'` → `full`\|`first`\|`first_initial`\|`anonymous`\|`masked` | `ProductReviewService::reviewerNameFormat()` `:1736` | Anything else falls back to `full`. "Taylor Smith" → Taylor Smith / Taylor / Taylor S. / Anonymous / Tay***ith. Store replies (`is_admin_reply`) keep their name |
| `fluent_cart/review/reviewer_display_name` | `string $display`, `['name', 'format']` | `ProductReviewService::formatReviewerName()` `:1786` | Runs after the format; for formats the five built-ins don't cover |

Applied in one place for rows — `redactReviewerIdentity()` (`:1838`), which blanks or formats `reviewer_name` and blanks `photo` while keeping both keys — called by `getPublicReviewsPayload()` (`:1426`, before `review/public_response`, so listeners see the result) and `ProductReviewFrontendController::getReplies()` (`:885`). Renderers enforce it too: `ReviewListRenderer::__construct()` `:93-94` ANDs the block/shortcode `show_reviewer`/`show_avatar` with the filters, `ReviewModalRenderer::__construct()` `:35-37` reads all three once per thread, and `InnerBlocks::renderAvatar()` `:812` / `renderAuthorName()` `:828` return `''`. Not applied: Product JSON-LD (`ProductSchema` keeps the real name — use `fluent_cart/product/json_ld`), My Reviews, submit/update responses, emails. Tests: `ReviewerIdentityFiltersTest`, `ReviewerNameFormatTest`.

---

## Render hooks (storefront markup)

| Hook | Type | Args | Fired in | Listeners |
|---|---|---|---|---|
| `fluent_cart/review/renderer_options` | filter | `array $options`, `$postId` | `ProductReviewRenderer::__construct()` `:144` | Core `OrderReviewRenderer::injectGrantIntoRenderers()` `:649` (temporarily, injects `orderHash`/`itemId`/`existingReview`) |
| `fluent_cart/review/container_data_attrs` | filter | `array $attrs` (`key => value`, printed as `data-key`), `$postId`, `$options` | `ProductReviewRenderer::render()` `:566` | Pro `review-filters.php:102` (`enable-photos`, `enable-votes`) |
| `fluent_cart/review/after_section` | action | `$postId` | `ProductReviewRenderer::render()` `:726` | Pro `ReviewAssetHandler::enqueuePublicAssets` |
| `fluent_cart/review/form_extra_fields` | action (output buffered) | `$postId`, `int $editableUserId`, `ProductReview\|null $existingReview` | `ProductReviewRenderer::renderForm()` `:895`; skipped when login is required. Non-empty output adds the Photos step | Pro `ReviewMediaHandler::renderFormUploadZone` |
| `fluent_cart/review/after_form_section` | action | `$postId` | `ProductReviewRenderer::renderForm()` `:972` | Pro `ReviewAssetHandler::enqueuePublicAssets` |
| `fluent_cart/review/filter_chips` | action | `int $postId` | `ProductReviewRenderer::renderControls()` `:1579`; `InnerBlocks::renderListFilter()` `InnerBlocks.php:758` | none (Pro injects its chips in JS) |
| `fluent_cart/review/modal_footer` | action | `['review' => ProductReview]` | `ReviewModalRenderer::render()` `app/Services/Renderer/ReviewModalRenderer.php:91` (thread modal, REST `getModalView`) | Pro `ReviewModalFooterRenderer::render` |
| `fluent_cart/review/media_item_html` | filter | `string $html`, `['item', 'context' => 'list'\|'modal', 'hidden' => bool]` | `ReviewThreadMarkup::mediaItemHtml()` `app/Services/Renderer/ReviewThreadMarkup.php:164` | none |
| `fluent_cart/reviews/star_colors` | filter | `['filled' => hex, 'empty' => hex]` | `ProductReviewRenderer::starColors()` `:70`; values run through `sanitize_hex_color()` | Read by `ReviewModule::printStarColors()` (`wp_head` @101) — prints a `<style>` only when changed. Note the plural `reviews/` |
| `fluent_cart/review/submission_form_assets_loaded` | action | `[]` | `AssetLoader::loadReviewSubmissionFormAssets()` `app/Modules/Templating/AssetLoader.php:196` | Pro `ReviewAssetHandler::enqueuePublicAssets` |
| `fluent_cart/review/js_vars` | filter | `array $reviewVars` (`['trans' => …]`) → `window.fluentcart_review_vars` | `AssetLoader::reviewJsVars()` `:252` | Pro `review-filters.php:116` (`can_thread`, `pro.*`, extra `trans`) |
| `fluent_cart/single_product_page/show_reviews` | filter | `bool $show`, `$postId` | `TemplateActions::shouldShowReviewsOnProductPage()` `app/Modules/Templating/TemplateActions.php:379` | none |

### Order-review page (`OrderReviewRenderer`)

| Hook | Type | Args | Fired in |
|---|---|---|---|
| `fluent_cart/order_review/can_view` | filter | `bool true`, `['order' => Order]` | `OrderReviewRenderer::resolveOrder()` `:214` — after hash + reviews-enabled checks |
| `fluent_cart/order_review/block_attributes` | filter | `array` (`query_type`, `product_id`, `container`, `layout`), `['post_id', 'item_id', 'order']` | `OrderReviewRenderer::renderItemForm()` `:582` — attributes for the `fluent-cart/write-a-review-button` block per line |

### Product JSON-LD (`ProductSchema`)

| Hook | Type | Args | Fired in |
|---|---|---|---|
| `fluent_cart/product/schema_enabled` | filter | `bool true`, `['post_id']` | `ProductSchema::get()` `app/Services/Schema/ProductSchema.php:69` |
| `fluent_cart/product/json_ld` | filter | `array $schema`, `['post_id', 'summary']` | `ProductSchema::get()` `:167` |
| `fluent_cart/review/json_ld` | filter | same | `:170` via `ProductSchema::FILTER_HOOK` (`:45`) — legacy name, kept and run **last** |

### Admin wiring (`ReviewModule`)

`ReviewModule::register()` (`app/Modules/Reviews/ReviewModule.php`), booted unconditionally
from `app/Hooks/actions.php:42`, consumes generic core hooks: `fluent_cart/module_setting/fields`
and `/default_values` (registers the hidden `reviews` module + defaults),
`fluent_cart/advanced_filter_options_review_products` and
`…_permission_review_products` (Add Review product picker, `reviews/manage`), and
`fluent_cart/admin_submenu_added` @1000 (the "↳ Reviews" sidebar item).

---

## The contract Pro implements

Free ships each surface with an empty extension point; Pro (`app/Modules/Reviews/`)
fills it. All listeners are registered only when the `reviews` module is active (see
[12-pro.md](12-pro.md)).

| Capability | Core hook(s) | Pro listener (`fluent-cart-pro/app/Modules/Reviews/…`) |
|---|---|---|
| Photo upload zone in the form | `review/form_extra_fields` | `Hooks/Handlers/ReviewMediaHandler.php:361` `renderFormUploadZone()` |
| Attach photos on submit | `review/submit_data` → `review/after_submit` | `ReviewMediaHandler.php:36` `injectMediaData()`, `:218` `attachMediaToReview()` |
| Hold photo reviews for moderation | `review/submission_status`, `review/update_status` | `ReviewMediaHandler.php:110` / `:84` |
| Photos on edit (keep/remove/append) | `review/after_update` | `ReviewMediaHandler.php:268` `attachMediaOnUpdate()` |
| Report rejected files | `review/submit_response`, `review/admin_submit_response` | `ReviewMediaHandler.php:323` `reportRejectedPhotos()` |
| Delete media with review | `review/before_delete` + `review/after_delete` | `ReviewMediaHandler.php:339` / `:345` |
| Admin Add Review attachments | `review/admin_store_media` | `Hooks/Handlers/AdminReviewMediaHandler.php:35` |
| Admin upload limits | `fluent_cart/admin_app_data` (`review_media` key) | `ReviewsProInit.php:62` |
| Media + votes in payloads | `review/public_response`, `review/customer_reviews_response`, `review/admin_single_response` | `Hooks/review-filters.php:11`, `:146`, `:175` |
| Helpful votes sort | `review/sort_options`, `review/sort_query` | `Hooks/Handlers/ReviewVoteHandler.php:17`, `:28` |
| Vote cleanup | `review/before_delete` | `ReviewVoteHandler.php:47` |
| Threaded replies switch | `review/allow_multiple_replies` | `Services/ReviewService.php:28` (bridges `review/allow_threaded_replies`) |
| Reviewer reply form in modal | `review/modal_footer` | `Services/ReviewModalFooterRenderer.php:29` |
| Storefront assets | `review/after_section`, `review/after_form_section`, `review/submission_form_assets_loaded`, `wp_enqueue_scripts`, `enqueue_block_assets` | `Hooks/Handlers/ReviewAssetHandler.php:89` (`:46` editor styles) |
| Container flags / JS config | `review/container_data_attrs`, `review/js_vars` | `review-filters.php:102`, `:116` |
| Orphan upload sweep | `fluent_cart/scheduler/daily_tasks` | `Services/ReviewMediaService.php:651` `cleanupOrphanedMedia()` |
| Upload rate limit | — (internal) | `Services/ReviewUploadLimiter.php` (20/hour per user or IP) |

### Hooks Pro itself fires

| Hook | Type | Args | Fired in |
|---|---|---|---|
| `fluent_cart/review/allow_threaded_replies` | filter | `bool false` | `Services/ReviewService.php:19` — the public opt-in for threaded replies |
| `fluent_cart/review/max_photos_per_review` | filter | `int` (setting, default 5), `[]` | `ReviewMediaService::getMaxPhotosPerReview()` `:46`; floored at 1 |
| `fluent_cart/review/max_photo_size` | filter | `float` MB (default 1), `[]` | `ReviewMediaService::getMaxPhotoSizeMb()` `:65`; floored at 0.001 |
| `fluent_cart/review/allowed_photo_types` | filter | `array` type keys, `[]` | `ReviewMediaService::getAllowedPhotoTypes()` `:87`; intersected with `ALLOWED_TYPE_MAP` (jpeg/png/gif/webp) |
| `fluent_cart/review/reviewer_reply_submitted` | action | `ProductReview $reply, ProductReview $review, $request` | `ReviewThreadController::submitReply()` `:135`. No listeners |

### Storefront JS events (`document` / form `CustomEvent`s)

| Event | Target | `detail` | Dispatched in | Pro listener |
|---|---|---|---|---|
| `fct-review-form-mounted` | `document` | `{container}` | `resources/public/single-product/ReviewForm.js:858` | `review-storefront.js:34` |
| `fct-review-form-before-submit` | form | `{formData, data}` | `ReviewForm.js:648` | `review-storefront.js:343` (appends `files[]`) |
| `fct-review-form-saved` | form | `{review, media}` | `ReviewForm.js:723` | `review-storefront.js:353` |
| `fct-review-submitted` | `document` | `{postId, itemId, response}` | `ReviewForm.js:704`, `:731` | `review-storefront.js:370`; core `Reviews.js`, `MyReviews.vue`, `order-review.js` |
| `fct-review-modal-opened` | `document` | `{overlay, review, reviewId, container}` | `resources/public/single-product/Reviews.js:782` | `review-storefront.js:46` |

---

## Deprecated / removed

| Hook | Status | Use instead |
|---|---|---|
| `fluent_cart/review/created` (action, bare model) | Removed pre-release — never shipped | `fluent_cart/review_created` (array payload) |
| `fluent_cart/review/json_ld` | Live, legacy name retained (`ProductSchema::FILTER_HOOK`) | `fluent_cart/product/json_ld` (runs first) |

---

## Known gaps (recorded, not fixed)

- `fluent_cart/review/advanced_filters` has no listener anywhere; the comment at
  `ProductReviewResource.php:55` says Pro saved views use it.
- Bulk `pending`/`spam`/`trash` (`ProductReviewResource::bulkAction()`) fire no
  status hook; `admin_status_changed` is single-review only.
- `fluent_cart/review_created` never fires for admin-added reviews or customer
  replies (Pro `ReviewThreadController`), so a pending customer reply notifies nobody.
- Pro listens to `fluent_cart/customer_profile/review_form`
  (`ReviewMediaHandler.php:32`), which core never fires — dead listener.
- `fluent_cart/review/sort_query`'s 2nd/3rd args differ by caller (column vs raw
  `sort_by`; `sortOrder` vs `sortType`).
