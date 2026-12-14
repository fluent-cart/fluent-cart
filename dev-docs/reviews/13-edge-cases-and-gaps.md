# Product Reviews — Edge Cases & Known Gaps

> **Last updated:** 2026-10-15
> See [README.md](README.md) for the full file map.

Everything below was checked against `develop` @ `d42784fa59` (free) and `origin/develop` @ `54126989` (pro, reviews code unchanged since `2511d840`). Every `file:line` was re-read on 2026-10-01. Pro paths are relative to `fluent-cart-pro/` and were read with `git show origin/develop:<path>`.

---

## Acknowledged & Handled

Abbreviations: **FC** = `app/Http/Controllers/FrontendControllers/ProductReviewFrontendController.php`, **PRS** = `app/Services/ProductReviewService.php`, **PRR** = `api/Resource/ProductReviewResource.php`, **AC** = `app/Http/Controllers/ProductReviewController.php`.

### Visibility & module switch

| # | Case | Handling | Where |
|---|---|---|---|
| 1 | Reviews off globally, or per product | `isReviewEnabledForProduct()` checks the module flag first, then `fct_product_details.other_info.reviews_enabled`. A product with no detail row counts as enabled | PRS:187, `primeReviewsEnabled()` PRS:211 |
| 2 | Public reads while reviews are off | List, summary, modal and replies return 404 "Product not found". This closes round-2 audit #3 | FC:46, FC:166, FC:716, FC:760 |
| 3 | Draft / unpublished product | 404 on read and submit | FC:46, FC:255 |
| 4 | Module switched off | Review blocks and shortcode are not registered. Product Rating stays registered, but is hidden from the inserter and renders nothing. Settings rows, the order-review page requirement, the three emails, the admin submenu and the products-table column all drop out. Stored values survive | `ProductRatingBlockEditor.php:20,100`; `api/StoreSettings.php:1724`; `app/CPT/Pages.php:57`; `app/Services/Email/EmailNotifications.php:32`; `app/Modules/Reviews/ReviewModule.php:228` |
| 5 | Customer portal `/reviews` URL while the module is off | The route guard redirects (the menu item is already hidden) | `resources/public/customer-profile/Start.js:117` |
| 6 | Grid / slider / masonry view or photo flush/backdrop without Pro | One gate each: the view falls back to `list`; photo styling is refused at render, not at save, so the stored intent survives | PRS:127 (`resolveViewMode`), PRS:144 (`isPhotoStylingAllowed`) |
| 7 | Write a Review block saved with the dropped `container=link` | Falls back to `drawer`; the stored URL is not printed | `app/Services/Renderer/ProductReviewRenderer.php:1369` |
| 8 | Shortcode column count out of range | Clamped to `MIN_COLUMNS`..`MAX_COLUMNS` | `app/Hooks/Handlers/ShortCodes/ProductReviewsShortCode.php:211` |
| 9 | `min_rating` from the query string | Ignored. The floor comes only from the block's composition token, so a visitor cannot request the 1-star reviews a store hid. The shortcode attribute was removed for this reason | FC:86; `ProductReviewsShortCode.php:138` |
| 10 | Page-size / word-limit abuse | `MAX_REVIEWS_PER_PAGE = 100`, `MAX_REVIEW_WORDS = 500`. Note the public request class rejects `per_page` > 50 with 422 first, so the 100 cap is unreachable; see [04](04-submission-and-moderation.md) Known Gaps #1 | FC:33, FC:39 |

### Submission & identity

| # | Case | Handling | Where |
|---|---|---|---|
| 11 | Page cached for longer than a nonce lives | `submitReview` deliberately skips the nonce check; the REST cookie check drops identity on a bad cookie nonce. **Other storefront calls still send `X-WP-Nonce`; see gap G1** | FC:193 |
| 12 | Submission flood | 5 per hour per identity (user first, then IP); no usable identity → 400 | FC:229 |
| 13 | Order-review link with many items | Rate bucket raised to the order's product count + 2; grant submissions are exempt from the per-IP cap | FC:233 |
| 14 | Limiter counter cannot persist | Fails closed (`PHP_INT_MAX`); the transient path is serialised with `GET_LOCK` and uses a fixed window | `app/Services/ReviewSubmissionLimiter.php` |
| 15 | Order hash for an unpaid or abandoned order | Grant requires `Status::getOrderSuccessStatuses()`. Viewing the page still works; only the form needs the grant | PRS:296 |
| 16 | Hash for order A used to review a product not on it / a variation not bought | Grant narrows to an order line with that `object_id` | PRS:302 |
| 17 | `item_id` that does not belong to the product | 422. A simple product files at product level | FC:269 |
| 18 | `item_id` without a grant | 403, never silently downgraded to a product-level review | FC:284 |
| 19 | Forwarded order link opened by a signed-in stranger | Review filed under the order's buyer (`effectiveReviewerIdentity()`), not the visitor | FC:341 |
| 20 | Guest identity typed while signed in | `user_id` forced to 0 | FC:406 |
| 21 | `verified_buyers` mode: who may submit vs who gets the badge | Any order unlocks the form (`hasOrderedProduct`); the Verified badge needs a successful order | PRS:885 vs PRS:164 |
| 22 | `logged_in` mode, guest visitor | Refused with a log-in message | PRS:891 |
| 23 | One review per identity per (product, item) | Duplicate check over `approved` and `pending` (filterable via `fluent_cart/review_duplicate_statuses`), so spam or trash reopens the slot | PRS:920; `app/Helpers/Status.php:386` |
| 24 | Two concurrent submissions for the same slot | Slot lock via `INSERT IGNORE` into `wp_options` (`REVIEW_LOCK_TTL = 120`, compare-and-swap reclaim, owner-token release), then the guard runs again under the lock | PRS:945, PRS:1038; FC:442 |
| 25 | `can_submit` recheck under the lock returns a non-array | Shape-checked; falls back to the duplicate message | FC:467 |
| 26 | Escalating trust fields through `fluent_cart/review/submit_data` | Trust fields are captured before the filter and merged back after it; `is_admin_reply` forced to 0 | PRS:1257 |
| 27 | Rating out of range / missing / content empty | `clampRating()` 0–5; 422 when content is empty or a rating is required and missing | PRS:1137; FC:308 |
| 28 | Drawer closed mid-submit, second draft typed | `#submitToken` generation counter: a stale response refreshes the list but leaves the form alone | `resources/public/single-product/ReviewForm.js:47` |

### Editing, moderation & storage

| # | Case | Handling | Where |
|---|---|---|---|
| 29 | Customer edits a reply, or someone else's review | Nonce + login required; `whereNull('parent_id')` + `user_id` ownership | FC:567, FC:579, FC:600 |
| 30 | Customer edits an approved review | Field whitelist `content`/`rating`/`title`. Goes back to pending unless the store auto-approves | FC:658, FC:664 |
| 31 | Create / reply response leaking PII | `makeHidden(['reviewer_email','user_id','customer_id','order_id','meta'])`. **Not on the update path; see gap G7** | FC:517, FC:790 |
| 32 | Admin replies to a reply, or adds a second store reply | 422 "You can only reply to a review."; parent locked with `lockForUpdate`. Pro lifts the limit via `fluent_cart/review/allow_multiple_replies` | AC:312, AC:339; PRS:96 |
| 33 | Admin mass-assignment | `update()` whitelist `status,title,content,rating,is_verified`; `is_verified` is guarded on the model and assigned directly | AC:203; `app/Models/ProductReview.php:79` |
| 34 | Single reply delete skipping the delete hooks | `deleteReply()` delegates to `ProductReviewResource::delete()`, which fires `fluent_cart/review/before_delete` (round-1 audit #6) | AC:383 → PRR:421 |
| 35 | Delete rolled back after media unlinked | `before_delete` only records media refs inside the transaction; Pro unlinks files on `after_delete`, after commit (round-2 #10) | PRR:421, PRR:439, PRR:490, PRR:523; pro `ReviewMediaHandler.php:26` |
| 36 | Bulk run larger than the server cap | Admin UI sends batches of 20 and reports per review (`10d194f3dc`). **The server still slices at 50 without reporting; see gap G10** | `resources/admin/Modules/Reviews/AllReviews.vue:349`; PRR:467 |
| 37 | Bulk approve fires the event for rows that were already approved | Approved event only for rows whose status changed, and never for replies | PRR:550 |
| 38 | Recalculation storm on bulk | One batched `recalculateProductRatings()` per operation; there are no per-row hooks (the comment-hook guard of round-1 #4 no longer exists) | PRR:531 |
| 39 | Rating aggregate correctness | Average uses approved top-level reviews rated 1–5. Unrated reviews count toward `review_count` but not the average. A product with no detail row is skipped | PRR:689 |
| 40 | WPFluent rewrites `"` to `` ` `` in compiled SQL | Summary patch built with `JSON_MERGE_PATCH(…, JSON_OBJECT(…))` and bound numbers, with no double quotes (round-1 #12) | PRR:766, PRR:768 |
| 41 | A request writing system-owned `other_info` keys | `media`, `approval_notice` and `reply_notice` are stripped from input and carried forward from storage | PRR:581 (`SYSTEM_OTHER_INFO_PREFIXES`) |
| 42 | Approval / reply email sent twice, or after the review was un-approved | `_done` hook fires from a queued job that re-reads the row; a 15-minute lease on `other_info` with an owner token; delivery counted only on `wp_mail_succeeded` | PRS:66 (`NOTICE_LEASE_SECONDS`); spec in `tests/codeception/Cases/reviews.md` "Settled decisions" |
| 43 | Reply announced inside a transaction that later rolls back | `ReviewReplied` dispatched only after `commit()` | `ReviewRepliedEventTest` cases 60/62 |
| 44 | Test process caching review settings | `$reviewSettingsCache` + `resetReviewSettingsCache()` (TESTABILITY-DEBT #14, resolved) | PRS:1407 |

### Pro (media, votes, threads)

| # | Case | Handling | Where (pro) |
|---|---|---|---|
| 45 | Vote by guest / on own review / on a reply / feature off / flood | 401 / 403 / 404 (`approved()->whereNull('parent_id')`) / 403 / 10 per minute, user-keyed | `Http/Controllers/ReviewVoteController.php:36-41`, `:51` |
| 46 | Concurrent duplicate vote | Catches `\Exception`; succeeds only if the requested value is now stored (round-2 #9) | `ReviewVoteController.php:97` |
| 47 | Upload type spoofing | finfo MIME sniff fails closed; jpeg/png/gif/webp only; SVG excluded | `Services/ReviewMediaService.php:16` (`ALLOWED_TYPE_MAP`) |
| 48 | Duplicate `media_ids` | Deduped before the per-review cap and again in `attachMediaToReview()` (round-1 #8) | `Hooks/Handlers/ReviewMediaHandler.php:53` |
| 49 | Photo review auto-approval | Separate `auto_approve_photo_reviews` switch on `fluent_cart/review/submission_status`, applied before free captures status as a trust field | `PhotoReviewAutoApprovalTest` (IntegrationPro) |
| 50 | Public route group without a policy | `PublicPolicy` attached as a deliberate-public annotation (round-1 #9) | `Http/reviews-api.php:15-16` |

---

## Audit Status — Round 1 (2026-08-24)

All 12 were marked fixed pre-merge. The storage moved from `wp_comments` to `fct_product_reviews`, and the pro vote table was redesigned, so several fixes were **superseded** rather than carried forward.

| # | Finding | Verdict now | How verified |
|---|---|---|---|
| 1 | Pro photo uploads never attach | SUPERSEDED | `syncClaimTokensInput` is gone; photos go up as `files[]` on the review submission (pro `review-storefront.js`); claim tokens remain server-side only (`ReviewMediaHandler.php`) |
| 2 | Rate limiter IP-first | FIXED | User first, IP only as the guest fallback (pro `ReviewMediaController.php`); votes are user-only |
| 3 | Guest votes collide on a shared IP | SUPERSEDED | Guests cannot vote (401, `ReviewVoteController.php:36-41`); no `voter_key` |
| 4 | Bulk moderation recalculates N× | SUPERSEDED | No comment hooks; one batched recalculation (PRR:531); `beginReviewMutation` no longer exists |
| 5 | Two review-creation hooks | FIXED | `fluent_cart/review/created` appears only in a comment (PRR:202); `fluent_cart/review_created` event remains |
| 6 | `deleteReply()` skips `before_delete` | FIXED | AC:383 delegates to PRR `delete()` → PRR:421 |
| 7 | Drawer close/reopen race | FIXED | `#submitToken` at `ReviewForm.js:47` |
| 8 | Duplicate `media_ids` | FIXED | pro `ReviewMediaHandler.php:53` |
| 9 | Pro public group lacks `PublicPolicy` | FIXED | pro `reviews-api.php:15-16` |
| 10 | Vote migration bypasses central pipeline | FIXED | Table is now `fct_review_interactions`, migrated via `ProDBMigrator` |
| 11 | A11y gaps | FIXED | `aria-haspopup="dialog"`, `role="alert"` notices, labelled mobile "View" links (grep-verified) |
| 12 | Rating JSON write fails on every call | FIXED | `JSON_OBJECT` at PRR:768 |

---

## Audit Status — Round 2 (2026-08-25)

Current status:

| # | Sev | Finding (short) | Verdict | How verified / where now |
|---|---|---|---|---|
| 1 | HIGH | Storefront always sends `X-WP-Nonce`; a cached page with a stale nonce 403s guests | **OPEN** | `Helper::getRestInfo()` mints a nonce for everyone (`app/Helpers/Helper.php:165`); sent unconditionally at `Reviews.js:475,756,1043`, `ReviewForm.js:654`, pro `review-storefront.js:105,563`. No omit-for-guests or retry-on-`rest_cookie_invalid_nonce` anywhere (grep) |
| 2 | HIGH | Admin `translate()` literals missing from `admin-translation.php` | FIXED | Every literal in `Modules/Reviews/*`, `ReviewSettings.vue` and `ReviewTable.js` was checked against the map by script; `Approve`/`Spam`/`Trash`/`Send Reply` present |
| 3 | MED | Public reads ignore reviews-disabled | FIXED | FC:46, FC:166, FC:716, FC:760 |
| 4 | MED | `SingleReview.vue` does not refetch when `review_id` changes | **OPEN** | `ReviewsRoute.vue:3` keys `<router-view>` on `route.query.post_id` only; `SingleReview.vue:708` fetches in `onMounted` only, with no watcher on `route.params.review_id` |
| 5 | MED | ReviewSettings gated `reviews/manage` but its API needs `is_super_admin` | **OPEN** | `resources/admin/routes.js:527` vs `app/Http/Routes/api.php:475,478` (`settings/modules` GET/POST); the page calls them at `ReviewSettings.vue:273,292` |
| 6 | MED | Pager offers 120/150, request caps 100 | FIXED | `app/Http/Requests/ReviewRequest.php:34` → `max:150` |
| 7 | MED | Bulk silently truncated at 50 | FIXED in UI (`10d194f3dc`, #2953) | Batches of 20 (`AllReviews.vue:349`). Server cap unchanged (PRR:279, PRR:467); see G10 |
| 8 | MED | Product-scoped view restores `current_page` from storage | **OPEN** (mitigated) | `resources/admin/utils/table-new/Table.js:110-115` restores; `ReviewTable` does not override it. A post-fetch clamp to `last_page` keeps the page from being blank, but it does not reset to 1 |
| 9 | MED | Pro dead catch on duplicate vote | FIXED | pro `ReviewVoteController.php:97` |
| 10 | MED | Media unlinked before commit | FIXED | Item 35 above |
| 11 | MED | Lightbox renders video as a broken image | FIXED | Album built from `[data-media-type="image"]` only (`Reviews.js:837`); video plays in place |
| 12 | MED | JS translation key mismatches | PARTIAL | Every key read is now localized (`AssetLoader.php:208`). Two English-only fallbacks remain: `'Review submitted successfully!'` (`ReviewForm.js:712`) and `'Something went wrong'` (`:766`) |
| 13 | LOW | Batch-deleted replies never fire `before_delete` | OPEN (residual) | Only parents get the hook (PRR:490); replies go by `parent_id`. Little impact now: replies can't be voted on (#14) and can't carry media. Only top-level reviews reach the media hooks (`after_submit`; `after_update` behind `whereNull('parent_id')`; Pro threaded replies post `content` only). Becomes a real cleanup gap if replies ever accept photos |
| 14 | LOW | Votes accept replies | FIXED | pro `ReviewVoteController.php:51` |
| 15 | LOW | `updateReview` response serialises `reviewer_email`/`customer_id`/`order_id` | **OPEN** | FC:695 returns the bare model; `ProductReview::$hidden` (`app/Models/ProductReview.php:95`) lacks those fields; compare FC:517, FC:790 |
| 16 | LOW | Unknown `sort_by` gets no ORDER BY while Pro is active | **OPEN** | PRR:103 skips the `id` fallback whenever any `sort_query` filter exists; pro `ReviewVoteHandler` always registers one. The public endpoint passes `sort_by` unvalidated. The admin path (`ReviewFilter::parseSortBy`) is fine |
| 17 | LOW | `post-trashed` tab | MOOT | No such status in the custom table; `ReviewFilter.php:45` tabs = approved/pending/spam/trash |
| 18 | LOW | Non-transactional `update_comment_meta` | MOOT | No comment meta; a failed `save()` returns before recalculating (PRR:209) |
| 19 | LOW | `bulkReply` rollback vs object cache | MOOT | No comment cache; parents locked, events after commit |
| 20 | LOW | Non-atomic reply rate limit | FIXED | Free has no public reply route; pro `ReviewThreadController` uses the atomic counter |
| 21 | LOW | `can_submit` filter return not shape-checked | PARTIAL | Recheck path is safe (FC:467). First path (FC:296-298) still reads `$canSubmit['message']` when the filter returns a non-array or an array without `message` → PHP warning |
| 22 | LOW | Duplicate `ProductDetail` / existing-review queries per page | PARTIAL | Existing-review lookup memoised (`ProductReviewRenderer.php:254` `$existingReviewMemo`); `getProductRatingSummary()` still queries `ProductDetail` on every call (PRS:1450) |
| 23 | LOW | Pro upload limiter comment vs code | FIXED | Each attempt reserves a count; comment matches |
| 24 | LOW | Pro transient rate-limit expiry slides on every rejected attempt | **OPEN** | pro `Concerns/RateLimitsTrait.php:41` `set_transient($key, $newCount, $ttl)` on every increment. Affects sites without an object cache |
| 25 | LOW | Pro `cleanupOrphanedMedia` docblock contradicts code | **OPEN** | Docblock says "filter by date in PHP" (pro `ReviewMediaService.php:649`); the SQL filters on `meta_value` |
| 26 | LOW | A11y: media thumbs, star radiogroup, hardcoded upload copy | PARTIAL | Thumbs fixed (`ReviewThreadMarkup.php:150` `role="button" tabindex="0"`). Still open: the radiogroup (`ProductReviewRenderer.php:1251`) has no roving tabindex, and the copy hardcodes "Up to 5 images — JPG, PNG, or WEBP" (`ProductReviewRenderer.php:1171`), ignoring the Pro settings |
| 27 | LOW | `#escapeHtml` misses `"` | MOOT | Helper gone; rows arrive server-rendered |
| 28 | LOW | No confirm on bulk Spam/Trash; overflow drops; duplicate drops | PARTIAL | Overflow now reported (pro). Bulk Spam/Trash still have no `$confirm` (only delete, `AllReviews.vue:474-475`); duplicate file drops not deduped (pro `review-storefront.js`) |
| 29 | LOW | Deleted scoped product banner; settings re-entrancy; modal listener leak | PARTIAL | Modal leak fixed. `saveSettings()` guards on `loading`, not `saving` (`ReviewSettings.vue:289-291`), so a double Cmd+S posts twice, and there is no unsaved-changes guard. The banner needs `data[0].product` (`AllReviews.vue:387`), which is null for a deleted product (see G9) |
| 30 | INFO | No admin menu entry for All Reviews | FIXED | `app/Helpers/AdminHelper.php:117`; `ReviewModule.php:228` |
| 31 | INFO | Pro `run_migrate()` stamps version before `maybeMigrateDBChanges()` | **OPEN** (info) | pro `app/Database/ProDBMigrator.php:21-22` |
| 32 | INFO | Doubled underscore in index names | **OPEN** (cosmetic) | pro `ReviewInteractionsMigrator.php:17` (`fct_ri_` + `_review…`); same pattern in free `ProductReviewsMigrator.php:11` (`fct_prev_` + `_post…`) |

**Tally:** 7 open (#1, #4, #5, #8, #15, #16, #24), 3 open info/cosmetic/residual (#13, #31, #32), 1 open docblock-only (#25), 6 partial (#12, #21, #22, #26, #28, #29), 11 fixed, 4 moot.

---

## Known Gaps (Not Yet Fixed)

Open audit items are summarised here with new gaps found while verifying.

| # | Gap | Severity | Source | Evidence |
|---|---|---|---|---|
| G1 | Stale `X-WP-Nonce` on long-cached pages 403s guest reads, submits, votes and uploads | HIGH | R2 #1 | See R2 #1 |
| G2 | Review Settings unusable for non-super-admin `reviews/manage` roles | MED | R2 #5 | See R2 #5 |
| G3 | Single Review screen shows the previous review after in-app navigation; moderation buttons act on the wrong row | MED | R2 #4 | See R2 #4 |
| G4 | Product-scoped review list keeps the stored page number | MED | R2 #8 | See R2 #8 |
| G5 | Unstable public pagination for an unknown `sort_by` with Pro active | LOW | R2 #16 | See R2 #16 |
| G6 | Pro transient rate-limit lockout can extend indefinitely | LOW | R2 #24 | See R2 #24 |
| G7 | Owner-only PII in the `updateReview` response | LOW | R2 #15 | See R2 #15 |
| G8 | `can_submit` filter returning a non-array triggers a PHP warning | LOW | R2 #21 | FC:296-298 |
| G9 | **Deleting a product leaves its `fct_product_reviews` rows** (no cascade). They are hidden from the storefront because reads require a published product, but they stay in admin with `product` null and orphan any Pro media and interactions | MED | new (planning PRD promised a cascade) | `ProductResource::delete()` (`api/Resource/ProductResource.php:511`) has no review reference (grep `review` → 0 hits); no listener in `ReviewModule` or `actions.php` |
| G10 | Bulk API silently truncates at 50 for non-UI callers; the response does not report the dropped IDs | LOW | R2 #7 residual | PRR:279 (`bulkReply`), PRR:467 (`bulkAction`) |
| G11 | Item label empty when the reviewed variation is deleted; the planned `other_info.item_title` snapshot was never built | LOW | item-level-reviews-plan D10 | `attachItemLabels()` PRS:508 reads `variation_title` only; `item_title` has no hits in `app/` |
| G12 | Upload-step copy hardcodes count and types; the star radiogroup has 5 tab stops | LOW | R2 #26 | See R2 #26 |
| G13 | Bulk Spam/Trash have no confirm dialog; settings double-save | LOW | R2 #28, #29 | See R2 #28/#29 |
| G14 | Two English-only JS fallbacks | LOW | R2 #12 | See R2 #12 |
| G15 | Gate: the `product` / `customer_product` smoke resolvers take `Product::query()->first()` with no publish filter. On a store whose first product is a draft (this one: ID 2647), three review GETs return 404 "Product not found" | test infra | new | `tests/lib/resolvers.php:111`, `:226`; S1 smoke failures 21–23 on 2026-10-01 |
| G16 | Gate: Phase 18 fails with "expected 20 PUBLIC-EXEMPT, got 19". The pin and its comment still count three public review mutations (`'108:POST','109:PUT','111:POST'`); only two exist (`111:POST`, `112:PUT`). It has failed this way since the merge (noted in `406334e61f`) and is not in `tests/FIX-PLAN.md` | test infra | new | `tests/public/inventory.php` (`permission_public_exempt_total => 20`); `tests/permissions/routes.manifest.php` review `$exempt` loop |
| G17 | Model docblock still declares `@property string $type`; the column does not exist (`parent_id` distinguishes replies) | doc | new | `app/Models/ProductReview.php:21` |
| G18 | No PHP test for the order-review page markup (item list, reviewed state, not-found) | test gap | `Cases/reviews.md` "Not yet covered" | — |
| G19 | **Logged-in reviewer's public name is WordPress `display_name`**, sent as a hidden field the customer never sees. WordPress sets it to the username for accounts created without a first/last name, so a checkout customer with no name (username = email local part, `AuthService::createUserNameFromStrings()`), a `wp-login.php` registrant, or a user who picked their username as display name publishes it. The order-grant path already avoids this ("Verified Buyer"). Fix: prefer the customer's name, never `display_name` equal to `user_login` | MED | store-owner feedback 2026-10-15 | FC:463; `ProductReviewRenderer.php:1379` |
| G20 | With `fluent_cart/review/show_reviewer_name` off, a **store reply loses its name** too — nothing else marks a reply as the store's. The format filter already exempts `is_admin_reply` rows; the hide filter does not | LOW | #3170 review | `redactReviewerIdentity()` PRS:1797; `ReviewModalRenderer::renderAuthorRow()` `:157` |
| G21 | Gutenberg Review List preview ignores the reviewer name/avatar filters: inner blocks draw `sampleReview.js` data, so names and avatars show in the editor while the storefront hides them, and the block's Show reviewer/avatar toggles look dead | LOW | #3170 review | `resources/admin/BlockEditor/ProductReviewList/InnerBlocks/ReviewAuthorNameBlock.jsx:10` |
| G22 | A fixed row draws an empty header box when name, avatar, rating, date and badge are all absent (possible with ratings optional and the reviewer filters on) | LOW | #3170 review | `ReviewListRenderer.php:317-323` |
| G23 | No jump link to the reviews section: none of the review blocks supports an HTML anchor (no `anchor` in `supports()`), and Product Rating stars don't link anywhere | LOW | store-owner feedback 2026-10-15 | `ProductReviewsBlockEditor`, `ProductReviewListBlockEditor`, `ProductReviewSummaryGroupBlockEditor` `supports()` |

---

## Roadmap Items Not Built

From the pre-merge planning set in `dev-docs/product-reviews/` (feature-matrix, prd, kanban, item-level-reviews-plan, custom-table-plan), compared with the code.

| Item | Source | Status | Evidence |
|---|---|---|---|
| Customer deletes own review | feature-matrix #4 | NOT BUILT | No delete route in `frontend_routes.php:107-114`; edit only |
| Customer-facing review search | feature-matrix #28 | NOT BUILT | Search exists only in the admin list (PRR) |
| Review reporting (flag abuse) | feature-matrix #27, custom-table-plan | SCHEMA ONLY | pro `ReviewInteraction::TYPE_REPORT` and the `note` column exist; no route in pro `reviews-api.php` |
| Video reviews | feature-matrix #16 | NOT BUILT | Pro `ALLOWED_TYPE_MAP` is images only; storefront JS tolerates `data-media-type="video"` |
| Moderation-outcome email (rejected / spam) | feature-matrix #13 | NOT BUILT | Only `submitted/admin`, `approved/customer`, `replied/customer` templates |
| "Review received" email to the customer | product-reviews/README | NOT BUILT | Same |
| Review request automation / reminders / analytics | feature-matrix #18-23 | PARTIAL | Manual only: `{{order.review_url}}` smartcode (`OrderParser.php:59`) + the order-review page |
| Import / export (incl. WooCommerce) | feature-matrix #14, prd OQ1 | NOT BUILT | — |
| Q&A | feature-matrix #29, custom-table-plan | NOT BUILT | No `type` column |
| Criteria ratings (`fct_review_criteria_values`) | feature-matrix #30-35, custom-table-plan | NOT BUILT | — |
| Featured / pinned reviews | feature-matrix #37 | NOT BUILT | — |
| Ratings in cart / checkout | feature-matrix #40 | NOT BUILT | — |
| Integration triggers (FluentCRM, webhooks) | feature-matrix #59 | NOT BUILT | Only the `fluent_cart/review_*` / `*_done` actions |
| Rewards, AI summaries, sentiment, auto-moderation | feature-matrix #41-55 | NOT BUILT | — |

**Built beyond the plan, or in a different tier:** merchant reply and reply email in **free** (matrix said Pro); variant-level reviews in free via the order-review page; card ratings in free; a separate Pro auto-approve switch for photo reviews; admin Add Review with photos; masonry view; Product JSON-LD.

**Dropped on purpose:** shortcode `min_rating` (`406334e61f`); Write a Review `link` container (`145dd26adb`); guest helpful votes (pro ships logged-in only).

---

## Stale Planning Docs

| Doc | Stale on |
|---|---|
| `shortcode.md` | Attribute table is accurate; branch header stale |
| pro `dev-docs/product-reviews.md` | Names `ReviewVote` / `ReviewVotesMigrator` / `voter_key` cookie; `max_photo_size_kb` (the setting is `max_photo_size_mb`); omits `ReviewThreadController`, `auto_approve_photo_reviews`, `AdminReviewMediaHandler`, `ReviewUploadLimiter` and the reply route |
| pro `.claude/skills/workflow-product-ratings-reviews.md` | Same vote-table / guest-cookie description |
