# Product Reviews — Submission & Moderation

> **Last updated:** 2026-10-01
> See [README.md](README.md) for the full file map.

Covers every way a review row gets written, who may write it, the guards in front of the write, how it is moderated, and how the product's rating cache follows. Source of truth: `develop` (squash `31ebe39e9e` + follow-ups through `2b320b68da`); Pro half on `fluent-cart-pro` `origin/develop` under `app/Modules/Reviews/`.

---

## REST Routes

All under `fluent-cart/v2`.

### Public — `app/Http/Routes/frontend_routes.php:107-115`, prefix `public/reviews`, `PublicPolicy` (always `true`)

| Method | Path | Controller@method (`FrontendControllers\ProductReviewFrontendController`) | Guard in the method |
|---|---|---|---|
| GET | `/{postId}` | `getReviews` (`:41`) | reviews enabled for product + product `publish`; status forced `approved` |
| GET | `/{postId}/summary` | `getRatingSummary` (`:162`) | same gate; returns `can_submit` from `canSubmitReview()` |
| POST | `/{postId}` | `submitReview` (`:191`) | rate limit → product → item/grant → `canSubmitReview()` → slot lock. **No nonce check (deliberate, see below)** |
| PUT | `/{postId}/{reviewId}` | `updateReview` (`:564`) | `X-WP-Nonce` verified; logged in; row must be top-level + `user_id` = current user |
| GET | `/{postId}/{reviewId}/replies` | `getReplies` (`:752`) | parent approved + top-level; approved replies only, `per_page` ≤ 100 |
| GET | `/{postId}/{reviewId}/modal` | `getModalView` (`:710`) | parent approved + top-level; returns server-rendered `ReviewModalRenderer` HTML |

Pro adds to the same prefix + `PublicPolicy` (`app/Modules/Reviews/Http/reviews-api.php`): `POST /{postId}/media/upload` (`ReviewMediaController@upload`), `POST /vote/{reviewId}` (`ReviewVoteController@vote`), `POST /{postId}/{reviewId}/reply` (`ReviewThreadController@submitReply`). All three verify `X-WP-Nonce` in-method.

### Customer — `frontend_routes.php:63`, prefix `customer-profile`, `CustomerFrontendPolicy` (logged in + email verification not pending)

| Method | Path | Controller@method | Notes |
|---|---|---|---|
| GET | `reviews` | `ProductReviewFrontendController@getReviewsByCustomer` (`:876`) | default = history (paginated, `per_page` ≤ 50); `type=pending` = purchased-not-reviewed list + `history_total`. 404 when module off |
| GET | `reviews/submission-form` | `ProductReviewFrontendController@getReviewSubmissionForm` (`:820`) | `post_id`, optional `item_id`; returns `{html}` of a modal/inline `ProductReviewRenderer` form. 404 when module off or product reviews off; 422 on a foreign `item_id` |

### Admin — `app/Http/Routes/api.php:984-1015`, prefix `reviews`, `ReviewPolicy` (`hasRoutePermissions()`), every route `meta(['permissions' => 'reviews/manage'])`

| Method | Path | `ProductReviewController@` | Request class |
|---|---|---|---|
| GET | `/` | `index` (`:17`) | `ReviewRequest` |
| GET | `/stats` | `stats` (`:274`) | `ReviewRequest` |
| GET | `/{id}` | `find` (`:164`) | `ReviewRequest` |
| PUT | `/{id}` | `update` (`:197`) | `ReviewRequest` |
| DELETE | `/{id}` | `delete` (`:241`) | `ReviewRequest` |
| POST | `/bulk-action` | `bulkAction` (`:252`) | `ReviewRequest` |
| POST | `/{id}/reply` | `reply` (`:298`) | `ReviewRequest` |
| DELETE | `/{reviewId}/replies/{replyId}` | `deleteReply` (`:383`) | `ReviewRequest` |
| POST | `/bulk-reply` | `bulkReply` (`:407`) | `ReviewRequest` |
| POST | `/` | `create` (`:63`) | `ReviewCreateRequest` |

`reviews/manage` is granted to `super_admin` (all permissions) and `manager` (`app/Services/Permission/PermissionManager.php:60`). The admin SPA route `/reviews` additionally bounces to the dashboard when `modules_settings.reviews.active !== 'yes'` (`resources/admin/routes.js`, `reviews.beforeEnter`); the REST routes themselves do **not** check the module switch.

> Changing any of these routes re-pins `tests/smoke/routes.manifest.php` and `tests/permissions/routes.manifest.php` (file:line pinned).

---

## Submission Paths

Every storefront path ends in the same request: `POST public/reviews/{postId}` (create) or `POST … /{postId}/{reviewId}` with `X-HTTP-Method-Override: PUT` (edit), sent by `resources/public/single-product/ReviewForm.js` as **multipart** (`ReviewForm.js:631-660`) so Pro's photos ride in the same request. `item_id` is always sent from controller state, never a form field (`ReviewForm.js:610`).

| # | Path | Entry | Renderer / form | `container` · `layout` | Identity source |
|---|---|---|---|---|---|
| 1 | Product page (template / Product Reviews block / shortcode) | `ProductReviewRenderer::render()` → summary CTA + `renderForm()` | `ProductReviewRenderer` (`app/Services/Renderer/ProductReviewRenderer.php`) | drawer (default) | session or typed |
| 2 | **Write a Review** button block | `WriteAReviewButtonBlockEditor::render()` (`:104`) → `renderWriteReviewCta()` + `renderForm()` | same | `drawer` \| `modal` only (`:129-132`); `layout` `steps` \| `inline` | session or typed |
| 3 | **Review Form** block (standalone) | `ProductReviewFormBlockEditor::render()` (`:114`) | same | `none` (`:148`) — printed in place, shows `renderLoginRequired()` when a login is needed | session or typed |
| 4 | Order review page (emailed link) | `?fluent-cart=order-review&order_hash=` (`WebRoutes.php:288`) or `[fluent_cart_order_review]` (`OrderReviewShortCode`) → `OrderReviewRenderer::render()` (`:105`) | real `fluent-cart/write-a-review-button` block via `render_block()` per line (`renderItemForm()` `:575`) | `modal` · `inline` | order grant (buyer) |
| 5 | Customer portal → My Reviews | `MyReviews.vue` → `GET customer-profile/reviews/submission-form` (`MyReviews.vue:430`), mounts HTML, dispatches `fct-review-form-mount` | `ProductReviewRenderer` | `modal` · `inline` | session |
| 6 | Admin → Reviews → Add Review | `AddReviewModal.vue` → `Rest.upload('reviews', FormData)` → `ProductReviewController@create` | Vue form | — | typed by moderator |

Notes:
- **145dd26adb** removed the button's third container (`link`). A saved `container=link` now falls back to `drawer`; `linkUrl` / `linkTarget` are gone.
- One form per renderer instance (`renderForm()` `$formRendered` guard, `:848`); ids are suffixed with `instanceId` so several forms for one product coexist.
- `renderForm()` decides `needsLogin = !orderGrant && permission_mode !== 'anyone' && !logged_in` — it does **not** pre-check purchase; `verified_buyers` refusal for a logged-in non-buyer comes from the server on submit.
- Edit mode (`data-edit-mode="1"`) is chosen by `existingReviewFor()` (`:271`): top-level, same `(post_id, item slot)`, `user_id` = editable user, status `approved|pending`. A grant that owns the submission forces the editable user to 0 (`editableReviewUserId()` `:1414`), so a forwarded link never opens the visitor's own review.
- After a create with `can_edit === true` the form turns itself into the edit form without reload (`ReviewForm.js` `#becomeEditForm`).

### Order review page (path 4) specifics

| Step | Where | Behaviour |
|---|---|---|
| Resolve | `OrderReviewRenderer::resolveOrder()` (`:191`) | order by `uuid`; module off → "unavailable" notice; filter `fluent_cart/order_review/can_view`; seeds the grant memo via `ProductReviewService::primeOrderGrant()` |
| Rows | `reviewableItems()` (`:338`) | distinct `(post_id, object_id)` lines, skips `fee` / `signup_fee` and unpublished products; variable products get one row per existing variation (item slot), simple products collapse to item 0 |
| Reviewed state | `reviewedSlots()` (`:483`) | `scopeToIdentity(effectiveReviewerIdentity($order))`, statuses `getReviewDuplicateStatuses()` |
| Grant injection | `injectGrantIntoRenderers()` (`:622`) | temporary `fluent_cart/review/renderer_options` filter adds `orderHash`, `itemId`, `existingReview => null`; removed after the loop |
| Hidden field | `renderFields()` (`:1127`) | prints `<input type=hidden name=order_hash>` only when the grant resolves |
| Identity UI | `renderDetailsFields()` (`:1273`) | grant with email → "Posting as {name}", no identity inputs; grant whose customer row is gone → typed name/email fields |
| Robots | `render()` | `wp_robots_no_robots`; 404 status on the query route when no order |

The page is reachable from `{{order.review_url}}` (see [08-emails.md](08-emails.md)). The order-review WP page is created/required only while the module is on (`app/CPT/Pages.php:57-59`, **c42249a915**).

---

## Eligibility

### Permission modes — `ProductReviewService::canSubmitReview()` (`app/Services/ProductReviewService.php:853`)

Setting `reviews.review_permission_mode` (default `verified_buyers`, `Status::REVIEW_PERMISSION_*`).

| Mode | Without a grant | With a valid order grant |
|---|---|---|
| `verified_buyers` | must be logged in **and** `hasOrderedProduct()` — any order containing the product, **any status** (`:177`) | allowed, guest or not |
| `logged_in` | must be logged in | allowed |
| `anyone` | allowed (guest must type name + valid email) | allowed |

Then (all modes) the **duplicate guard**: one top-level review per `(post_id, item slot)` per identity, counting statuses `approved|pending` (`Status::getReviewDuplicateStatuses()`, filterable via `fluent_cart/review_duplicate_statuses`). Spam/trash do not block a resubmission. Extensions get the last word through `fluent_cart/review/can_submit` (`$canSubmit, $postId, $request`).

### Order grant — `resolveOrderGrant($postId, $orderHash, $itemId)` (`:271`)

| Check | Rule |
|---|---|
| Credential | `fct_orders.uuid` (the `order_hash` query/body param, `maxLength:64`) |
| Order status | must be in `Status::getOrderSuccessStatuses()` — stricter than the logged-in path, because a hash is bearer and exists before payment |
| Product | order must have a line with that `post_id` |
| Item | when `item_id > 0`, a line with `object_id = item_id` (Red ≠ Blue) |
| Memo | per request, keyed `hash:post:item`; `primeOrderGrant()` seeds from an already-loaded order |

`grantOwnsSubmission()` (`:590`): the grant owns the review unless the visitor is signed in **as the order's customer**. When it owns it, the row is filed under the buyer (`orderGrantIdentity()` `:640` — customer `full_name`, else "Verified Buyer"; customer email; buyer's `user_id` if any), never the signed-in stranger.

### Item (variation) slots — `resolveReviewItem()` (`:407`)

| Input | Result |
|---|---|
| `item_id` 0 | 0 (product-level slot, stored `item_id NULL`) |
| variation not of this product | `null` → 422 "That item is not available for review." |
| product without items (`variation_type` empty/`simple`) | 0 whatever was sent |
| otherwise | the variation id |

Storefront: a non-zero item **requires** a grant covering it, else 403 (`ProductReviewFrontendController.php:287-291`). Admin create: no grant needed.

### Verified badge

`is_verified = 1` only when `isVerifiedPurchase($postId, $customerId)` (`:149`) — a line for the product in an order with a success status. Set server-side on the grant and logged-in paths; never from input (trust field). Admin create/update sets it by hand.

### Identity resolution — `effectiveReviewerIdentity()` (`:691`)

| Case | `user_id` | `customer_id` | `emails` | `order_keyed` |
|---|---|---|---|---|
| Grant owns, customer present | buyer's WP user or 0 | buyer | customer email + buyer's WP email | no |
| Grant owns, customer row gone | 0 | 0 | typed email (byline only) | **yes** — slot keyed on `order_id` |
| Logged in | current user | linked customer | WP email + customer email | no |
| Guest | 0 | 0 | typed email | no |

The same identity feeds the duplicate guard (`scopeToIdentity()`), the slot lock, and the order-review page's reviewed state, so they cannot disagree.

---

## Validation

| Request | Used by | Key rules |
|---|---|---|
| `app/Http/Requests/FrontendRequests/ReviewRequest.php` | `getReviews`, `submitReview`, `updateReview` | `rating` `numeric|min:1|max:5`; `title` ≤ 192; `content` ≤ 5000 (`sanitize_textarea_field`); `reviewer_name` ≤ 100; `reviewer_email` `email` ≤ 192; `order_hash` ≤ 64; `item_id` numeric; `per_page` `min:1|max:50`; ~25 display flags bounded to 0/1 |
| `app/Http/Requests/ReviewRequest.php` | every admin route except create | `rating` `0..5`; `status` text ≤ 50 (controller checks it is in `getReviewStatuses()`); `per_page` `1..150`; `review_ids` array of numerics; `advanced_filters` ≤ 5000 |
| `app/Http/Requests/ReviewCreateRequest.php` | admin `create` | `post_id` required; `content` required ≤ 5000; `reviewer_name` required ≤ 100; `reviewer_email` optional `email`; `status` `in:approved,pending,spam,trash`; `rating` becomes `required|min:1|max:5` when `isStarRatingRequired()`. `beforeValidation()` sanitizes `content`/`reviewer_name`/`title` first so a markup-only body cannot pass `required` |

Controller-level checks on top of the request class (storefront create): content non-empty after trim (422); rating clamped by `clampRating()` (0–5) and required when `isStarRatingRequired()` (`enable_star_rating` **and** `star_rating_required`, both default `yes`, `:1168`); guest name required + `is_email()` (422).

Client-side `maxlength` is tighter than the server: title 80, content 1500 (`renderDetailsFields()`).

---

## Anti-Abuse

### Rate limit — `ReviewSubmissionLimiter::increment($identity)` (`app/Services/ReviewSubmissionLimiter.php`)

Called in `submitReview` **before** the product, validation-of-content and permission checks (`ProductReviewFrontendController.php:229-253`).

| Identity bucket | Key | Limit / hour |
|---|---|---|
| Valid grant | `g{orderId}` | `max(5, grantProductCount($hash) + 2)` — distinct **products** on the order |
| Logged in | `u{userId}` | 5 |
| Guest | `ip_{md5(REMOTE_ADDR)}` | 5 |
| No usable IP | — | 400 "Unable to verify identity." |

Storage: object cache (`wp_cache_incr`, group `fluent_cart_reviews`) when external cache is on; otherwise a transient guarded by MySQL `GET_LOCK`. Any storage failure returns `PHP_INT_MAX` → 429 (fail closed). Over limit → 429 "Too many submissions."

### Slot lock — `claimReviewSlot()` (`:989`) / `releaseReviewSlot()` (`:1076`)

Closes the check-then-insert race. `INSERT IGNORE` into `wp_options` with name `fct_review_lock_{postId}[_i{itemId}]_{u|c|e}{id}`, value `"{time}:{uuid4}"`. Canonical identity: WP user (resolved from email if needed) → customer id → md5(email); the grant-without-customer case locks on the synthetic `order-{id}@review-slot.invalid` (`slotLockEmail()`). Stale after `REVIEW_LOCK_TTL = 120` s → reclaimed by compare-and-swap; release is compare-and-delete on the owner value. Lock held → 409. Inside the lock `canSubmitReview()` + `can_submit` filter run again (409 on refusal) before `ProductReviewResource::create()`.

### CSRF

`submitReview` deliberately skips the nonce (cached pages outlive it); a nonce-less cross-site POST is demoted to user 0 by WP's `rest_cookie_check_errors()` and lands on the guest path. `updateReview` verifies `X-WP-Nonce` (`:567`).

### Turnstile

**Not applied to reviews.** Cloudflare Turnstile validates checkout only (`app/Modules/Turnstile/TurnstileValidator.php`, widget on `fluent_cart/before_payment_methods`). The reviews squash touched `TurnstileInit` only to defer the module boot to `init` priority 1, so `ModuleSettings::getAllSettings()` is not memoized before the reviews module registers its defaults (otherwise `reviews` would read as permanently inactive).

### Trust fields

`applySubmitDataFilter()` (`:1255`) captures `post_id, item_id, status, is_verified, is_admin_reply (0), user_id, customer_id, order_id`, runs `fluent_cart/review/submit_data`, then re-imposes them. `ProductReview::$guarded` (`app/Models/ProductReview.php:79`) also blocks mass assignment of those columns; `ProductReviewResource::create()` assigns them directly. `other_info` keys `media*`, `approval_notice*`, `reply_notice*` are system-owned and cannot be set or erased from request `meta` (`ProductReviewResource::SYSTEM_OTHER_INFO_PREFIXES`).

---

## Auto-Approval

| Step | Where | Rule |
|---|---|---|
| Store rule | `submitReview` | `auto_approve_reviews === 'yes'` → `approved`, else `pending` (default `no`) |
| Downgrade filter | `applySubmissionStatusFilter()` (`:1220`) → `fluent_cart/review/submission_status` | one-way: may turn `approved` → `pending`; never publishes, never sets spam/trash; unknown values ignored |
| Pro photo rule | `ReviewMediaHandler::holdPhotoReviewForModeration()` (pro `Hooks/Handlers/ReviewMediaHandler.php:110`) | when `enable_photo_reviews = yes` and `auto_approve_photo_reviews != yes`, a submission carrying `media_ids` or `files[]` is held `pending` |
| Edit | `updateReview` | an `approved` review is re-queued to `pending` when `auto_approve_reviews != yes`; then `applyUpdateStatusFilter()` (`:1183`) → `fluent_cart/review/update_status` may only downgrade `approved` → `pending` (Pro `holdPhotoEditForModeration`) |
| Admin create | `create` | status chosen in the modal (default `approved`); no auto-approve logic |
| Pro customer thread reply | `ReviewThreadController@submitReply` | `auto_approve_reviews` decides `approved`/`pending` |

A review born approved fires `ReviewApproved` (after the after-submit hooks, on a re-read row — `ProductReviewFrontendController.php:493-496`), so the reviewer gets the "approved" email straight away. See [08-emails.md](08-emails.md).

---

## Create Sequence (storefront)

```
POST public/reviews/{postId}
 ├─ resolveOrderGrant(post, hash, item)          ← rate-limit bucket choice
 ├─ ReviewSubmissionLimiter::increment()          → 429
 ├─ product published?                            → 404
 ├─ resolveReviewItem() / re-resolve grant        → 422
 ├─ item without grant                            → 403
 ├─ canSubmitReview() + filter can_submit         → 403
 ├─ content / rating / guest identity checks      → 422
 ├─ applySubmissionStatusFilter()                 (status)
 ├─ applySubmitDataFilter()                       (trust fields re-imposed)
 ├─ claimReviewSlot()                             → 409
 │   ├─ canSubmitReview() again                   → 409
 │   └─ ProductReviewResource::create()           (recalc ratings if approved)
 ├─ releaseReviewSlot()
 ├─ do_action fluent_cart/review/after_submit     (Pro media attach)
 ├─ ReviewApproved::dispatchIfApproved(re-read)
 ├─ (new ReviewCreated)->dispatch()               → admin email
 └─ filter fluent_cart/review/submit_response     → {message, review, media, can_edit}
```

The response hides `reviewer_email, user_id, customer_id, order_id, meta`.

---

## Editing Own Review

`updateReview` (`ProductReviewFrontendController.php:564`):

| Rule | Detail |
|---|---|
| Who | logged-in user whose `user_id` is on the row; top-level only (`whereNull('parent_id')`). Guest and grant-only reviews (`user_id` 0/NULL) cannot be edited — `getCustomerReviewsPayload()` exposes `can_edit` accordingly |
| Fields | only those sent: `content` (non-empty), `rating` (falls back to stored), `title`; then `fluent_cart/review/update_data`, then whitelisted to `content, rating, title` |
| Status | see Auto-Approval; message tells the reviewer when it went back to pending |
| Hooks | `fluent_cart/review/after_update` (Pro media add/remove), `fluent_cart/review/submit_response` with `$isUpdate = true` |
| Status filter | not on status: a spam/trash row the user still owns can be edited and stays spam/trash |

Customer portal edit: History tab rows with `can_edit` call `openReviewForm({post_id, item_id})`; the `item_id` makes the renderer find the review in its item slot so it opens in edit mode.

---

## Admin Add Review

`ProductReviewController@create` (`:63`) → `buildAdminReviewData()` (`ProductReviewService.php:1302`):

- No permission mode, duplicate guard, rate limit or slot lock — `reviews/manage` is the authorisation.
- Row is guest-shaped: `user_id = 0` always; `customer_id` linked when a customer has that email; `order_id NULL`; `is_verified` and `status` as chosen.
- `item_id` resolved with `resolveReviewItem()`; foreign variation → 422 field map `{item_id: {invalid: …}}`.
- Fires `fluent_cart/review/after_submit` (same as storefront), then `fluent_cart/review/admin_store_media` with `files[]` (Pro `AdminReviewMediaHandler::storeMedia`, not gated on `enable_photo_reviews`), then `ReviewApproved::dispatchIfApproved()`.
- **No `ReviewCreated`** — the store is not mailed about a review it typed.
- Response through `fluent_cart/review/admin_submit_response` (Pro adds rejected-photo report).

---

## Replies

| Path | Endpoint | Rules |
|---|---|---|
| Admin single reply | `POST reviews/{id}/reply` → `reply()` | parent must be top-level (422 otherwise); content required; built by `buildAdminReplyData()` (`:1108`): `status approved`, `is_admin_reply 1`, author = current WP user. Transaction + `lockForUpdate()` on the parent; when `isMultipleRepliesAllowed()` is false and a reply exists → 422. `ReviewReplied::dispatchIfStoreReply()` **after** commit |
| Admin bulk reply | `POST reviews/bulk-reply` → `ProductReviewResource::bulkReply()` | ≤ 50 ids (controller + resource both slice); top-level only; locks all parents; already-replied parents skipped (all skipped → 422); one `ReviewReplied` per created reply after commit; returns `{replied, skipped}` |
| Delete reply | `DELETE reviews/{reviewId}/replies/{replyId}` | reply must have that parent; goes through `ProductReviewResource::delete()` |
| Reply status | `PUT reviews/{replyId}` with `status` | `SingleReview.vue` status dropdown on each reply |
| Customer follow-up (Pro) | `POST public/reviews/{postId}/{reviewId}/reply` | threaded replies enabled, nonce, logged in **as the review's author**, parent approved; `is_admin_reply 0`; status by `auto_approve_reviews`; no `ReviewReplied` |

`isMultipleRepliesAllowed()` (`:96`) is hard `false` without Pro; with Pro it reads `fluent_cart/review/allow_multiple_replies`, which Pro's `ReviewService::allowMultipleReplies` bridges from `fluent_cart/review/allow_threaded_replies`. Free contract: **one store reply per review**. Replies inherit the parent's `item_id` and are stored with `rating NULL`.

---

## Status Lifecycle

Statuses: `approved | pending | spam | trash` (`Status::REVIEW_*`, `app/Helpers/Status.php:36-39`).

| Set | Members | Used by |
|---|---|---|
| `getReviewStatuses()` | all four | admin status validation, create request |
| `getReviewDuplicateStatuses()` | approved, pending (filterable) | duplicate guard, reviewed slots, order-review page |
| `getReviewAuthorVisibleStatuses()` | approved, pending | My Reviews history |
| Public | approved only | list, summary, replies, modal |

```
storefront create ──► pending ──(moderator approve)──► approved ──► ReviewApproved
          │  auto-approve (& no photo hold)            ▲   │
          └──────────────────────────────────────────┘   │ owner edit, auto-approve off
                                                          ▼
                                                       pending
   any ──► spam / trash  (moderation; frees the duplicate slot)
   any ──► deleted       (permanent, cascades replies)
```

No transition is restricted server-side: `PUT reviews/{id}` accepts any of the four from any state. `ReviewApproved` fires on every transition **into** `approved` (not approved→approved), never for replies.

---

## Admin Moderation

### Single review — `PUT reviews/{id}` → `ProductReviewController@update` (`:197`)

- Whitelist `status, title, content, rating, is_verified`, and only keys present in the request (`$request->exists()`).
- Invalid status → 400.
- `ProductReviewResource::update()` (`:209`): `rating` and `is_verified` ignored on replies; ratings recalculated when status or rating changed; `ReviewApproved::dispatchIfApproved($review, $oldStatus)`.
- Then `do_action('fluent_cart/review/admin_status_changed', $review, $old, $new)` when status changed.

### Bulk — `POST reviews/bulk-action` → `ProductReviewResource::bulkAction()` (`:451`)

| `action_type` | Effect |
|---|---|
| `approve` / `pending` / `spam` / `trash` | one `UPDATE … SET status` for the matched ids (replies untouched) |
| `delete` | `before_delete` per row, then one `DELETE` of ids + their replies; `after_delete` with all rows post-commit |

Server side: ≤ 50 ids (`array_slice`), ids re-resolved through the model, one transaction, one `recalculateProductRatings()` for all affected products. `approve` dispatches `ReviewApproved` only for top-level rows that were not already approved (`dispatchApprovedEventsForBulk()` `:550`, product eager-loaded once). Bulk status changes do **not** fire `fluent_cart/review/admin_status_changed`.

### Client batching — `resources/admin/Modules/Reviews/AllReviews.vue` (**10d194f3dc**)

| Behaviour | Detail |
|---|---|
| Batch size | `BULK_BATCH_SIZE = 20` (`:349`), sequential requests via `processBulkBatches()` (`:498`) |
| Progress | `bulkProgress` → "Processing batch N of M" + `el-progress`; the Confirm / Send Reply button shows "Processing N of M"; controls disabled while running |
| Counting | sums `data.affected` / `data.replied` and `data.skipped` from each response, falls back to batch length |
| Failure | a failed batch does not stop the run; its ids collect in `failedIds` |
| Recover | `notifyBulkResult()` (`:528`) reports "N review(s) were not processed and are still selected. Try again."; `reselectAfterFetch` re-selects exactly those rows once the table re-mounts after `fetch()`; a failed bulk reply keeps the dialog and its text |

---

## Deletion Safety

`ProductReviewResource::delete()` (`:404`) and bulk `delete`:

1. `fluent_cart/review/before_delete` inside the transaction — Pro `ReviewMediaHandler::cleanupMedia` only **captures** the media refs.
2. One `DELETE WHERE id = ? OR parent_id = ?` (bulk: `IN`), commit. Failure → rollback, `WP_Error` 500, nothing removed.
3. `fluent_cart/review/after_delete` with `['reviews' => [...]]` **after** commit — Pro `cleanupDeletedMedia` calls `wp_delete_attachment(…, true)`.
4. Ratings recalculated (single: only when the deleted row was approved; bulk: always).

So a failed DB delete never orphans a row without its files and vice versa — covered by `tests/codeception/IntegrationPro/Reviews/ReviewDeletionSafetyTest.php` (single + bulk, simulated `DELETE` failure). Admin delete has a confirm dialog; there is no undo (use `trash` for that).

---

## Rating Recalculation — `ProductReviewResource::recalculateProductRatings($postIds)` (`:670`)

| Trigger | Condition |
|---|---|
| `create()` | top-level and `approved` |
| `update()` | status or rating changed |
| `delete()` | deleted row was `approved` |
| `bulkAction()` | always, once for all affected products |

Two grouped queries over top-level approved reviews (per-star counts for `rating BETWEEN 1 AND 5`; total count regardless of rating), then one atomic `JSON_MERGE_PATCH` per product writing only `average_rating` (2 dp, rated reviews only), `review_count` (all approved top-level, matches `getStatusCounts().approved`) and `rating_breakdown` into `fct_product_details.other_info`. Built with `JSON_OBJECT()` because WPFluent rewrites double quotes to backticks. Products without a detail row are skipped. Replies never trigger it.

---

## Hooks Fired Here

| Hook | Type | Args |
|---|---|---|
| `fluent_cart/review/can_submit` | filter | `$canSubmit, $postId, $request` |
| `fluent_cart/review/submission_status` | filter | `$status, $reviewData, $request` (downgrade-only) |
| `fluent_cart/review/submit_data` | filter | `$reviewData, $request, $postId` (trust fields re-imposed) |
| `fluent_cart/review/after_submit` | action | `$review, $request` (storefront + admin create) |
| `fluent_cart/review/submit_success_message` | filter | `$message, $review` |
| `fluent_cart/review/submit_response` | filter | `$payload, $review, $request, $isUpdate` |
| `fluent_cart/review/update_data` | filter | `$updateData, $request, $postId, $reviewId` |
| `fluent_cart/review/update_status` | filter | `$status, ['data','request','review']` (downgrade-only) |
| `fluent_cart/review/after_update` | action | `$review, $request` |
| `fluent_cart/review/admin_store_media` | action | `['review','files']` |
| `fluent_cart/review/admin_submit_response` | filter | `$payload` |
| `fluent_cart/review/admin_status_changed` | action | `$review, $oldStatus, $newStatus` (single update only) |
| `fluent_cart/review/admin_single_response` | filter | `$responseData, $review` |
| `fluent_cart/review/before_delete` / `after_delete` | action | `$review` / `['reviews' => [...]]` |
| `fluent_cart/review/allow_multiple_replies` | filter | `false` (Pro only) |
| `fluent_cart/review_duplicate_statuses` | filter | `['approved','pending']` |
| `fluent_cart/order_review/can_view` | filter | `true, ['order']` |
| `fluent_cart/order_review/block_attributes` | filter | `$attrs, ['post_id','item_id','order']` |
| `fluent_cart/review/renderer_options` | filter | `$options, $postId` |
| `fluent_cart/review_created` / `review_approved` / `review_replied` (+ `_done`) | action | see [08-emails.md](08-emails.md) |

---

## Tests

| Area | File |
|---|---|
| Order grant / item slots | `tests/codeception/Integration/Services/ProductReviewOrderGrantTest.php`, `…/ProductReviewItemStorageTest.php`, `tests/codeception/Functional/Frontend/Reviews/OrderHashReviewCest.php` |
| Admin add / variation / verified | `tests/codeception/Functional/Rest/Reviews/AddReviewCest.php`, `AdminReviewVariationCest.php`, `MarkReviewVerifiedCest.php` |
| Edit own / portal form | `…/Rest/Reviews/EditOwnReviewCest.php`, `CustomerReviewFormCest.php` |
| Single reply lock | `tests/codeception/Integration/Http/ReviewSingleReplyTest.php` |
| Photo auto-approval | `tests/codeception/IntegrationPro/Reviews/PhotoReviewAutoApprovalTest.php` |
| Deletion safety | `tests/codeception/IntegrationPro/Reviews/ReviewDeletionSafetyTest.php` |
| Page length | `tests/codeception/Integration/Http/ReviewsPageLengthTest.php` |

---

## Known Gaps / Inconsistencies (recorded, not fixed)

| # | Finding | Where |
|---|---|---|
| 1 | Public list `per_page` is validated `max:50` by the request class, but the controller caps at `MAX_REVIEWS_PER_PAGE = 100` — values 51–100 answer **422** (probed: `per_page=60` → 422 `"The per_page may not be greater than 50."`). `ReviewsPageLengthTest::test_anAbsurdPageLengthIsCapped` expects `per_page=100000` → 200; not run here | `FrontendRequests/ReviewRequest.php` vs `ProductReviewFrontendController.php:33,73` |
| 2 | Grant rate-limit allowance counts distinct **products** (`grantProductCount()`), but grant slots are per **item**: an order with 6+ variations of one product hits 429 on the 6th review from the emailed link | `ProductReviewFrontendController.php:233`, `ProductReviewService.php:560` |
| 3 | The rate-limit counter is incremented before validation, so failed attempts (missing name, bad email, duplicate) burn the guest's 5/hour | `ProductReviewFrontendController.php:247` |
| 4 | `resolveOrderGrant()` is called twice with identical args in `submitReview` (`:227`, `:267`) — memoised, harmless | same |
| 5 | `verified_buyers` accepts an order in **any** status on the logged-in path (`hasOrderedProduct`) but requires a success status on the grant path; documented as intentional, but an abandoned/failed checkout unlocks the form for a logged-in customer | `ProductReviewService.php:177` vs `:271` |
| 6 | Bulk status changes skip `fluent_cart/review/admin_status_changed`, which the single update fires | `ProductReviewResource::bulkAction()` |
| 7 | A bulk-reply batch that returns 422 "All selected reviews already have a reply" is counted as failed and re-selected for retry — retrying can never succeed | `AllReviews.vue:498-526` + `ProductReviewResource.php:326-331` |
| 8 | `OrderReviewRenderer::reviewableItems()` re-implements the "has items" predicate with a literal `'simple'` instead of calling `itemTypedProductIds()`, which the service docblock says must not be duplicated; its comment also names a non-existent `reviewedProductIds()` | `OrderReviewRenderer.php` `reviewableItems()`, `injectGrantIntoRenderers()` |
| 9 | Admin REST routes don't check the module switch (only the SPA route guard does) | `api.php:984` |
| 10 | Pro registers `fluent_cart/customer_profile/review_form` (`ReviewMediaHandler::addDashboardPhotoConfig`) but free never applies that filter | pro `ReviewMediaHandler.php:32` |
| 11 | Misplaced docblocks in `ProductReviewRenderer` (`formContainer` doc sits above `isDefaultStarColor`; `orderGrant` doc above `loginRedirectUrl`) | `ProductReviewRenderer.php` ~`:1347-1423` |
