# Product Reviews — Pro Module

> **Last updated:** 2026-10-01
> See [README.md](README.md) for the full file map.

Source: fluent-cart-pro `origin/develop` (`2511d840` "feat(reviews): photo reviews, helpful
votes and replies"). Read it with `git -C ../fluent-cart-pro show origin/develop:<path>`.
Paths below are relative to `fluent-cart-pro/`; line numbers verified 2026-10-01. Pro's own
`dev-docs/product-reviews.md` is pre-merge and partly stale (it describes a
`fct_review_votes_db_version` self-heal that no longer exists).

---

## What Pro adds

| Feature | Setting (in core `reviews` module settings) | Default |
|---|---|---|
| Photo reviews (form upload zone, gallery, admin attachments) | `enable_photo_reviews` | `no` |
| Photo reviews bypass moderation | `auto_approve_photo_reviews` (needs `auto_approve_reviews` too) | `no` |
| Photos per review | `max_photos_per_review` | `5` |
| Max photo size (MB, fractions allowed) | `max_photo_size_mb` | `1` |
| Allowed types | `allowed_photo_types` | `['jpeg','png','gif','webp']` |
| Helpful / not-helpful votes, "Most Helpful" sort | `enable_helpful_votes` | `yes` |
| Threaded replies (reviewer replies + multiple store replies) | none — `fluent_cart/review/allow_threaded_replies` filter | off |
| Grid / slider / masonry list layouts, flush/backdrop photo styling | none — core gates on `App::isProActive()` (`ProductReviewService::resolveViewMode()`, `isPhotoStylingAllowed()`) | — |

The settings UI lives in **core** (`resources/admin/Modules/Settings/ReviewSettings.vue`);
the Pro switches render `:disabled="!isProActive"`. Pro supplies only the defaults.

---

## File map (`app/Modules/Reviews/`)

| File | Role |
|---|---|
| `ReviewsProInit.php` | Boot: migration hook, defaults, routes, hook files, `admin_app_data` |
| `Database/DBMigrator.php` | `migrate()` / `dropTable()` → `ReviewInteractionsMigrator` |
| `Database/Migrations/ReviewInteractionsMigrator.php` | Creates `fct_review_interactions` |
| `Database/Migrations/DropTable.php` | Trait: `getTableName()`, `dropTable()` |
| `Models/ReviewInteraction.php` | Vote/report rows |
| `Http/reviews-api.php` | 3 public routes |
| `Http/Controllers/ReviewMediaController.php` | `POST …/media/upload` |
| `Http/Controllers/ReviewVoteController.php` | `POST …/vote/{reviewId}` |
| `Http/Controllers/ReviewThreadController.php` | `POST …/{postId}/{reviewId}/reply` |
| `Http/Controllers/Concerns/RateLimitsTrait.php` | `atomicIncrement()`, `getClientIp()` |
| `Hooks/review-actions.php` | Instantiates + `register()`s the four handlers |
| `Hooks/review-filters.php` | Payload filters, threaded-reply bridge, modal footer registration |
| `Hooks/Handlers/ReviewMediaHandler.php` | Storefront photo pipeline |
| `Hooks/Handlers/AdminReviewMediaHandler.php` | Admin Add Review attachments |
| `Hooks/Handlers/ReviewVoteHandler.php` | Helpful sort + vote cleanup |
| `Hooks/Handlers/ReviewAssetHandler.php` | Storefront/editor asset enqueue |
| `Services/ReviewMediaService.php` | Limits, validation, storage, attach, sync, orphan sweep |
| `Services/ReviewService.php` | Threaded-replies switch |
| `Services/ReviewUploadLimiter.php` | Per-file shopper quota |
| `Services/ReviewModalFooterRenderer.php` | Reviewer reply form in thread modal |

Assets: `resources/public/reviews/review-storefront.js` + `.scss` (Pro `vite.config.mjs:58-59`).

---

## Boot — `ReviewsProInit::register($app)`

Called from Pro `boot/app.php:47`.

| Step | Line | Runs when |
|---|---|---|
| `fluent_cart/module/activated/reviews` → `DBMigrator::migrate()` | `:15` | Always registered (core fires it from `ModuleSettingsController` on activation) |
| `fluent_cart/module_setting/default_values` — merges Pro defaults into `reviews` | `:19` | Always (stored values win: `ModuleSettings::getAllSettings()` does `wp_parse_args($saved, $defaults)`) |
| Bail if `!ModuleSettings::isActive('reviews')` | `:38` | — |
| Routes group → `Http/reviews-api.php` | `:49` | Module active |
| `require_once` `Hooks/review-actions.php`, `Hooks/review-filters.php` | `:54-55` | Module active |
| `fluent_cart/admin_app_data` → `review_media` (`enabled`, `max_photos`, `max_size_mb`, `accept`) | `:62` | Module active **and** `reviews/manage` **and** `enable_photo_reviews = yes` |

Core reads `review_media` in `resources/admin/Modules/Reviews/Components/AddReviewModal.vue:439`
(`AppConfig.get('review_media')`); absent → the modal keeps its locked placeholder.

---

## Database

`fct_review_interactions` (`ReviewInteractionsMigrator::migrate()`, `CREATE TABLE` via
`dbDelta` only if the table is missing — no column upgrades):

| Column | Type | Notes |
|---|---|---|
| `id` | BIGINT UNSIGNED PK AI | |
| `review_id` | BIGINT(20) UNSIGNED | `fct_product_reviews.id` (no FK) |
| `user_id` | BIGINT(20) UNSIGNED, default 0 | Voting requires login, so always > 0 for votes |
| `ip_address` | VARCHAR(45) | Forensics only, not identity |
| `type` | VARCHAR(20), default `vote` | `vote` \| `report` (no `report` writer exists) |
| `value` | TINYINT(1) NULL | `1` helpful, `-1` not helpful |
| `note` | TEXT NULL | report reason (unused) |
| `created_at` | TIMESTAMP NULL | Model sets `UPDATED_AT = null` |

Indexes: UNIQUE `{prefix}fct_ri__review_user_type_idx (review_id, user_id, type)`,
`{prefix}fct_ri__review_type_idx (review_id, type)` (double underscore: `$indexPrefix` ends in `_`).

**Migration triggers:** `ProDBMigrator::migrate()` (`app/Database/ProDBMigrator.php:40-42`,
via `fluent_cart/after_migrate`), `ProDBMigrator::maybeMigrateDBChanges()` (`:75-77`,
version-gated on `FLUENTCART_PRO_DB_VERSION`, covers plugin updates), and the
module-activation hook above. All three check `isActive('reviews')`.
`DBMigrator::dropTable()` exists but nothing calls it (no uninstall path).

`Models/ReviewInteraction.php` — scopes `votes`, `reports`, `forReview`, `helpful`,
`notHelpful`; `voteCountsFor($reviewId)` (`:74`); `isVotesRelationAvailable()` (`:91`)
guards against a core/Pro version mismatch, since the `votes()` relation lives in **core**
(`app/Models/ProductReview.php:248`, `hasMany(ReviewInteraction::class)->where('type','vote')`).

Photos are **not** in this table: they are WP attachments referenced from
`fct_product_reviews.other_info['media']` with the denormalised `media_count` column,
written together by `ReviewMediaService::persistMediaItems()` (`:564`).

---

## Routes — `Http/reviews-api.php`

Prefix `public/reviews` under core's `fluent-cart/v2` namespace, policy
`FluentCart\App\Http\Policies\PublicPolicy` (same as core's public reviews group). Every
controller checks `X-WP-Nonce` against `wp_rest` itself.

| Method | Path | Controller | Gate | Rate limit |
|---|---|---|---|---|
| POST | `/public/reviews/{postId}/media/upload` | `ReviewMediaController::upload` (`:16`) | `review_permission_mode` (`verified_buyers` → logged-in + verified purchase; `logged_in`; `anyone`), published `fluent-products`, `enable_photo_reviews` | 20/hour per user (else IP), per file; plus pending-bucket quota = `max_photos_per_review` |
| POST | `/public/reviews/vote/{reviewId}` | `ReviewVoteController::vote` (`:17`) | `enable_helpful_votes`, logged in, approved top-level review on a published product, not own review | 10/min per user |
| POST | `/public/reviews/{postId}/{reviewId}/reply` | `ReviewThreadController::submitReply` (`:26`) | threaded replies on, logged in, published product, own approved top-level review | 10/hour per user |

Vote semantics: same value again toggles the row off; opposite value flips it
(`updateOrCreate` on the unique key). Response: `helpful_count`, `not_helpful_count`,
`user_vote`.

Reply semantics: content `sanitize_textarea_field`, capped at
`ReviewModalFooterRenderer::MAX_LENGTH` (2000); status follows `auto_approve_reviews`;
mirrors the parent's `is_verified`, `customer_id`, `order_id`; `is_admin_reply = 0`;
written through core `ProductReviewResource::create()`; fires
`fluent_cart/review/reviewer_reply_submitted`. Returns `reply_html` (via core
`ReviewModalRenderer::replyHtml()`) only when approved.

Upload endpoint: no in-tree client calls it on `develop` — the storefront form and the
order-review page now send photos as `files[]` on the submit request itself (see below).
It remains reachable and returns `{media: [{id, url, type, name, claim_token}]}` for the
legacy `media_ids` + `media_claim_tokens` claim flow.

### `RateLimitsTrait`

`atomicIncrement($key, $ttl)` (`:16`): `wp_cache_add`/`wp_cache_incr` with a persistent
object cache, otherwise a MySQL `GET_LOCK` around a transient read-increment-write.
Returns `PHP_INT_MAX` (fail closed) when it cannot count. `getClientIp()` (`:53`) uses
`REMOTE_ADDR` only.

---

## Services

| Service | Key methods |
|---|---|
| `ReviewMediaService` | Limits (filterable): `getMaxPhotosPerReview()` `:43`, `getMaxPhotoSizeMb()` `:62`, `getMaxPhotoSizeBytes()` `:75`, `getAllowedPhotoTypes()` `:84`; `ALLOWED_TYPE_MAP` (jpeg/png/gif/webp). `storeUploadedFile()` `:149` — single validation point: `finfo` content-sniffed MIME, then size. `uploadFile()` `:192` — `wp_handle_upload`, attachment, only the `thumbnail` size generated (`keepThumbnailOnly()`), `big_image_size_threshold` off; tags `_fct_pending_review` (+ `_at`, `_bucket`) meta with a claim token. `storeFilesForReview()` `:355` — store-and-attach in one request; de-dupes files per request via `SplObjectStorage` (admin create fires `after_submit` **and** `admin_store_media` with the same files); overflow past the cap reported as `limit`. `attachMediaToReview()` `:450` — validates product + ownership (user match or claim token, `hash_equals`), persists, removes pending meta. `syncMediaForReview()` `:596` — edit flow, deletes dropped attachments after the row saves. `cleanupOrphanedMedia()` `:651` — deletes ≤100 pending uploads older than 24 h. `getMediaForReviews()` `:690` batch read. `buildBucketKey()` `:756`, `getPendingMediaCount()` `:774`. `takeRejectedFiles()` `:319` — reasons `type`, `size`, `limit`, `upload`, `rate_limit`. |
| `ReviewService` | `isThreadedRepliesEnabled()` `:17` (filter `fluent_cart/review/allow_threaded_replies`, default false); `allowMultipleReplies()` `:28` — bridge onto core's `allow_multiple_replies` |
| `ReviewUploadLimiter` | `claimSlot()` `:12` — 20/hour per user (else IP md5); used by `storeFilesForReview(..., $rateLimit = true)` for shoppers only (`!hasPermission('reviews/manage')`) |
| `ReviewModalFooterRenderer` | `register()` `:20` (called from `review-filters.php:199`); `render()` `:29` prints the reply textarea only for the logged-in author when threaded replies are on |

---

## Handlers

| Handler | Hooks → method |
|---|---|
| `ReviewMediaHandler` (`register()` `:17`) | `submit_data` → `injectMediaData` `:36`; `submission_status` → `holdPhotoReviewForModeration` `:110`; `update_status` → `holdPhotoEditForModeration` `:84`; `after_submit` → `attachMediaToReview` `:218` (claims `pending_media_ids`, strips claim keys, then stores `files[]`); `after_update` → `attachMediaOnUpdate` `:268` (kept `media_ids` ∩ existing → sync; new files appended); `submit_response` + `admin_submit_response` → `reportRejectedPhotos` `:323`; `before_delete` → `cleanupMedia` `:339`; `after_delete` → `cleanupDeletedMedia` `:345`; `form_extra_fields` → `renderFormUploadZone` `:361`; `fluent_cart/customer_profile/review_form` → `addDashboardPhotoConfig` `:198` (**dead — core never fires it**); `fluent_cart/scheduler/daily_tasks` → `ReviewMediaService::cleanupOrphanedMedia` |
| `AdminReviewMediaHandler` (`:27`) | `admin_store_media` → `storeMedia` `:35`; refuses when `enable_photo_reviews ≠ yes`; no shopper quota |
| `ReviewVoteHandler` (`:10`) | `sort_options` → `addSortOptions` `:17` (`helpful-DESC` "Most Helpful"); `sort_query` → `handleHelpfulSort` `:28` (`withCount` helpful votes, then `id DESC`); `before_delete` → `cleanupVotes` `:47` (all interaction rows) |
| `ReviewAssetHandler` (`:11`) | `wp_enqueue_scripts` → `maybeEnqueuePublicAssets` `:72` (single product, or singular with `fluent-cart/product-reviews` / `product-review-form` block); `after_section`, `after_form_section`, `submission_form_assets_loaded` → `enqueuePublicAssets` `:89`; `enqueue_block_assets` → `maybeEnqueueEditorStyles` `:46` (admin only, styles only, photo reviews on) |

`review-filters.php`: `public_response` `:11`, `container_data_attrs` `:102`, `js_vars`
`:116`, `customer_reviews_response` `:146`, `admin_single_response` `:175`,
`allow_multiple_replies` `:196`. Full contract in [10-hooks.md](10-hooks.md#the-contract-pro-implements).

---

## Storefront assets

`enqueuePublicAssets()` builds a feature list and returns without enqueueing if it is empty:
`photo_reviews` (setting on), `helpful_votes` (setting on **and** logged in),
`threaded_replies` (filter on **and** logged in). Enqueues handle `fct-review-storefront`
(script in footer + style) and localizes `window.fctReviewsProVars = {features, trans}`.

`review-storefront.js` (`ReviewStorefront` class, boots on `DOMContentLoaded`) injects "With
Photos" (when `photo_reviews`) and "Verified" filter chips into every
`[data-fluent-cart-reviews]`, wires helpful-vote buttons, wires the upload zone on every
`[data-fluent-cart-review-form]` and on forms announced by `fct-review-form-mounted`, appends
picked photos as `files[]` on `fct-review-form-before-submit`, and binds the reply form on
`fct-review-modal-opened` (posts to `/public/reviews/{postId}/{reviewId}/reply`).

### Core's `resources/reviews-pro/reviews-pro.js`

A two-line placeholder in **core** ("Route and tab registrations will be added here when
features are ready"), listed as a Vite entry (`vite.config.mjs:245`). Nothing enqueues it
and it has no relation to Pro's `review-storefront.js`; it builds an empty asset.

---

## Degradation

| State | Behaviour |
|---|---|
| Pro inactive | No `fct_review_interactions` reads/writes, no Pro routes, no photo pipeline. `isMultipleRepliesAllowed()` returns `false` before the filter runs (one store reply, no customer replies). `resolveViewMode()` → `list`; flush/backdrop refused. Pro settings switches disabled in core UI; any stored Pro keys stay in the option and pass through `getReviewSettings()`. Existing photos stay on the rows (`other_info['media']`, `media_count`) but are not shown: `ProductReview` does not append `media` (`$appends = ['content','photo']`), and only Pro's payload filters add it for `ReviewThreadMarkup` to draw. The free `hasMedia` list option still filters on `media_count`. Core `ProductReview::votes()` points at a missing class — only Pro calls it, behind `isVotesRelationAvailable()`. |
| Pro active, `reviews` module off | Only the activation-migration hook and the `default_values` filter are registered; no routes, handlers or filters. Core hides the module surfaces (`TemplateActions::isReviewModuleAvailable()`, `ReviewModule` sidebar, customer-profile tab). |
| Pro active, module on, `enable_photo_reviews = no` | Upload zone not rendered; `submittedFiles()` returns `[]`; admin attachments refused; `media` not added to public/customer payloads; admin single view still shows existing `review_media`; upload endpoint 403. |
| `enable_helpful_votes = no` | No sort option, no counts in payload, vote endpoint 403; stored votes kept. |
| Core/Pro version skew | `isVotesRelationAvailable()` skips vote counts and helpful sort instead of fatalling. |

---

## Known issues (recorded, not fixed)

1. **Dead listener** — `ReviewMediaHandler::addDashboardPhotoConfig` listens on
   `fluent_cart/customer_profile/review_form`, which core never fires; the dashboard now
   fetches the PHP-rendered form, which reaches the upload zone via `form_extra_fields`.
2. **Unused public endpoint** — `POST public/reviews/{postId}/media/upload` has no in-tree
   client but still accepts uploads (rate-limited, swept after 24 h).
3. **Stale comment** — `review-filters.php:182-187` says the admin form attaches photos
   "regardless of the setting"; `AdminReviewMediaHandler::storeMedia()` (`:48`) refuses
   them when `enable_photo_reviews ≠ yes`.
4. **Limit drift** — `fluent_cart/review/max_photos_per_review` changes Pro's upload cap,
   but core `ProductReviewRenderer::maxPhotosPerReview()` (`:1669`) reads the raw setting,
   so the block editor's limit and `mediaVisibleCount()` ignore the filter.
5. **Customer replies notify nobody** — `ReviewThreadController` creates a pending reply
   without any event (`review_created` is storefront-review-only; `review_replied` is
   store-replies-only), so moderators get no email for it.
6. **No uninstall path** — `DBMigrator::dropTable()` is never called; the module's
   `DBMigrator` does not extend Pro's abstract `app/Database/DBMigrator.php`.
7. `maybeEnqueuePublicAssets()` detects only two block names; pages with only the newer
   review blocks (list, write-a-review button) rely on the render-time hooks instead.
