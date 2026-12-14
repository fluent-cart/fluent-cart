# Product Reviews — Database Schema

> **Last updated:** 2026-10-01
> See [README.md](README.md) for the full file map.
> All timestamps are UTC. Table names below omit the WP prefix (`wp_fct_product_reviews` on a default install).

---

## Overview

| Table / store | Owner | Created by | Purpose |
|---|---|---|---|
| `fct_product_reviews` | free | `ProductReviewsMigrator` | Reviews **and** replies (one table, `parent_id` distinguishes) |
| `fct_review_interactions` | pro | `ReviewInteractionsMigrator` | Helpful/not-helpful votes (`type = 'vote'`); `report` type reserved |
| `fct_product_details.other_info` (JSON) | free (existing table) | — | Rating aggregate cache + per-product reviews toggle |
| `fct_orders.uuid` | free (existing column) | — | The order-review "hash" — no dedicated column |
| `wp_options`, `wp_posts`, `wp_postmeta`, `fct_meta`, transients | — | — | Settings, locks, compositions, photo attachments. See [03-data-storage-map.md](03-data-storage-map.md) |

There is **no** review column or meta on `fct_orders`, `fct_order_items`, `fct_order_meta`, `fct_customers` or `fct_customer_meta`. Whether a line item is reviewed is computed at read time (see [03](03-data-storage-map.md#derived-not-stored)).

---

## `fct_product_reviews`

Schema: `database/Migrations/ProductReviewsMigrator.php` (`$tableName = 'fct_product_reviews'`).

| Column | Type | Nullable | Default | Notes |
|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | NO | AUTO_INCREMENT | PK |
| `parent_id` | BIGINT UNSIGNED | YES | NULL | `NULL` = review; set = reply to that review's `id`. Free only ever writes replies to a top-level row (`ProductReviewController::reply()` refuses nesting) |
| `post_id` | BIGINT UNSIGNED | NO | | Product `wp_posts.ID`. Replies copy the parent's |
| `item_id` | BIGINT UNSIGNED | YES | NULL | `fct_product_variations.id` for an item-level review; `NULL` = product level. Never stored as `0` (`create()` writes `$itemId ?: null`). Replies inherit the parent's |
| `order_id` | BIGINT UNSIGNED | YES | NULL | Set when an order grant (hash) authorised the submission. `NULL` for admin-written reviews and plain logged-in/guest submissions |
| `customer_id` | BIGINT UNSIGNED | YES | NULL | `fct_customers.id` — grant buyer, logged-in visitor's customer row, or (admin path) customer matched by email |
| `user_id` | BIGINT UNSIGNED | YES | NULL | WP user. Grant path: the **buyer's** user id, not the visitor's. Admin-written reviews: always `NULL` (guest-shaped). Admin replies: the replying admin |
| `reviewer_name` | VARCHAR(192) | NO | `''` | Byline. Grant with a nameless customer → `"Verified Buyer"` |
| `reviewer_email` | VARCHAR(192) | NO | `''` | Identity + notification address. Hidden from public payloads |
| `title` | VARCHAR(192) | YES | NULL | Admin replies write `''` |
| `review` | LONGTEXT | YES | NULL | Body. Exposed as the `content` attribute |
| `rating` | TINYINT UNSIGNED | YES | NULL | 0–5 for reviews (`clampRating()`); `NULL` for replies. `0` = unrated (allowed when `star_rating_required` is off) |
| `status` | VARCHAR(20) | NO | `'pending'` | `approved` \| `pending` \| `spam` \| `trash` (`Status::REVIEW_*`) |
| `is_verified` | TINYINT(1) | NO | 0 | Verified-purchase badge. Top-level only |
| `is_admin_reply` | TINYINT(1) | NO | 0 | 1 = store reply; 0 on a reply = customer follow-up (Pro threaded replies) |
| `media_count` | TINYINT UNSIGNED | NO | 0 | Denormalised `count(other_info.media)`. Written by Pro `ReviewMediaService::persistMediaItems()` in the same save as `media` |
| `ip_address` | VARCHAR(45) | YES | NULL | `REMOTE_ADDR` at create (`''` when absent). Hidden |
| `other_info` | JSON | YES | NULL | Media refs, notice leases, request `meta`. Shape below. Hidden |
| `created_at` | DATETIME | YES | NULL | ORM timestamp |
| `updated_at` | DATETIME | YES | NULL | ORM timestamp |

### Indexes

Index names are `{wp_prefix}fct_prev_` + `_<name>` (note the double underscore, e.g. `wp_fct_prev__post_parent_status_idx`).

| Index | Columns | Serves |
|---|---|---|
| PRIMARY | `id` | |
| `_post_parent_status_idx` | `post_id, parent_id, status` | Public list (`ofProduct` + `topLevel` + `approved`), `getStatusCounts`, aggregate recalc |
| `_post_media_idx` | `post_id, media_count` | "With photos" filter (`scopeWithMedia`), Pro photo gallery |
| `_customer_id_idx` | `customer_id` | Identity lookups (`scopeToIdentity`), customer sidebar |
| `_user_parent_created_idx` | `user_id, parent_id, created_at` | My Reviews history, owner edit lookup |
| `_parent_status_id_idx` | `parent_id, status, id` | Replies of a review, reply counts, one-reply check |
| `_email_created_idx` | `reviewer_email, created_at` | Identity-by-email (duplicate guard, My Reviews). Equality on the ci collation, never `LOWER()` |
| `_post_item_parent_status_idx` | `post_id, item_id, parent_id, status` | (product, item) slot duplicate check (`scopeToItem`) |

No foreign keys and no unique constraint. "One review per identity per (product, item)" is enforced in code: `canSubmitReview()`, the `claimReviewSlot()` lock, and a re-check under the lock. "One store reply per review" (free) is enforced with a `lockForUpdate()` on the parent row.

### `other_info` JSON shape

```json
{
  "media": [
    { "attachment_id": 812, "url": "https://…/review-1.jpg", "type": "image", "name": "review-1.jpg", "size": 48213 }
  ],
  "approval_notice": "sent",
  "approval_notice_at": "2026-09-30 10:12:44",
  "approval_notice_token": null,
  "approval_notice_delivered": ["review_approved_customer"],
  "reply_notice": "sending",
  "reply_notice_at": "2026-09-30 10:15:02",
  "reply_notice_token": "aB3…16chars",
  "pending_media_ids": [812],
  "media_claim_tokens": { "812": "uuid" }
}
```

| Key | Row type | Writer | Notes |
|---|---|---|---|
| `media` | review (and reply, if Pro allows) | Pro `ReviewMediaService::persistMediaItems()` | Items `{attachment_id, url, type, name, size}`. Files are `wp_posts` attachments. Read via the `media` accessor |
| `approval_notice`, `_at`, `_token`, `_delivered` | review | `ProductReviewService::claimNoticeOnce()` / `recordNoticeDeliveries()` / `settleNotice()` | Lease states: absent → `sending` → `sent`. A `sending` older than `NOTICE_LEASE_SECONDS` (15 min) can be taken over. Written with atomic `JSON_MERGE_PATCH` UPDATEs |
| `reply_notice`, `_at`, `_token`, `_delivered` | store reply | same | One lease per reply row |
| `pending_media_ids`, `media_claim_tokens` | review | Pro `ReviewMediaHandler::injectMediaData()` via `fluent_cart/review/submit_data` → `meta` | Transient: removed by the Pro handler once the media is attached |
| anything else | review | request `meta` via `ProductReviewResource::buildOtherInfo()` | Extension data. Exposed by the `meta` accessor (minus `media`) |

`ProductReviewResource::SYSTEM_OTHER_INFO_PREFIXES = ['media', 'approval_notice', 'reply_notice']`. `buildOtherInfo()` drops any request key equal to or prefixed by these (`approval_notice_*`), and carries the stored values over unchanged. Request data can neither forge nor erase them.

---

## Model — `app/Models/ProductReview.php`

| Aspect | Value |
|---|---|
| Table | `fct_product_reviews` |
| Traits | `CanSearch` |
| `$fillable` | `parent_id`, `post_id`, `item_id`, `reviewer_name`, `reviewer_email`, `title`, `review`, `rating`, `ip_address`, `other_info` |
| `$guarded` | `id`, `user_id`, `customer_id`, `order_id`, `status`, `is_verified`, `is_admin_reply`, `media_count`. Trust fields are assigned as properties by `ProductReviewResource::create()`/`update()` |
| `$casts` | integer: `parent_id`, `post_id`, `item_id`, `order_id`, `customer_id`, `user_id`, `rating`, `is_verified`, `is_admin_reply`, `media_count`; array: `other_info` |
| `$hidden` | `review`, `ip_address`, `other_info` |
| `$appends` | `content`, `photo` |

Public controllers additionally `makeHidden(['reviewer_email', 'user_id', 'customer_id', 'order_id', 'meta'])` on every row they return. This covers `getPublicReviewsPayload()`, `getCustomerReviewsPayload()`, `getReplies()` and the `submitReview()` response.

### Accessors

| Attribute | Source |
|---|---|
| `content` (get/set) | `review` column |
| `photo` | `Helper::getUserAvatarUrl($user_id, $reviewer_email)`: `fc_customer_photo_url` usermeta, else Gravatar with `default=404`; `''` when avatars are off |
| `meta` | `other_info` minus `media`; `null` when empty |
| `media` | `other_info.media` or `[]` |

### Scopes

| Scope | Predicate |
|---|---|
| `topLevel()` | `parent_id IS NULL` |
| `ofStatus($s)` | `status = $s`; no-op for empty/`all` |
| `approved()` | `status = 'approved'` |
| `ofProduct($postId)` | `post_id = (int)`; no-op when empty |
| `ofRating($r)` | `rating = $r` (star chip: exactly this star) |
| `minRating($r)` | `rating >= $r`, only for 1–5 (list block's `minRating` floor) |
| `withMedia()` | `media_count > 0` |
| `hasReplies()` / `withoutReplies()` | `has('replies')` / `doesntHave('replies')` |

Service-level query helpers (not model scopes): `ProductReviewService::scopeToItem()` (`item_id = ?` or `IS NULL` for item 0) and `scopeToIdentity()` (user id OR customer id OR emails OR, for an order-keyed grant, order id).

### Relations

| Relation | Type | Target |
|---|---|---|
| `product()` | belongsTo | `Product` (`post_id` → `ID`) |
| `replies()` | hasMany | `ProductReview` (`parent_id`) — all statuses |
| `customer()` | belongsTo | `Customer` |
| `order()` | belongsTo | `Order` |
| `votes()` | hasMany | `FluentCartPro\App\Modules\Reviews\Models\ReviewInteraction` (`review_id`), `where type = 'vote'`. Only usable with Pro; Pro guards with `ReviewInteraction::isVotesRelationAvailable()` |

Inverse relations added by the squash:

| Model | Relation | Definition |
|---|---|---|
| `Product` | `reviews()` | hasMany `ProductReview` on `post_id`, `parent_id IS NULL`, `status = approved` |
| `OrderItem` | `product_reviews()` | hasMany `ProductReview` on `post_id` = `post_id` (product-wide, not per line or variation) |

### Statuses and constants — `app/Helpers/Status.php`

| Constant / method | Value |
|---|---|
| `REVIEW_APPROVED` / `REVIEW_PENDING` / `REVIEW_SPAM` / `REVIEW_TRASH` | `approved` / `pending` / `spam` / `trash` |
| `REVIEW_PERMISSION_VERIFIED_BUYERS` / `_LOGGED_IN` / `_ANYONE` | `verified_buyers` / `logged_in` / `anyone` |
| `getReviewStatuses()` | all four |
| `getReviewDuplicateStatuses()` | `approved`, `pending` — filterable via `fluent_cart/review_duplicate_statuses`. Spam/trash do not block a new submission |
| `getReviewAuthorVisibleStatuses()` | all minus spam/trash (My Reviews history). Deliberately separate from the duplicate set |

Other constants: `ProductReviewService::NOTICE_LEASE_SECONDS` (15 min), `ProductReviewService::REVIEW_LOCK_TTL` (120 s), `ProductReviewFrontendController::MAX_REVIEWS_PER_PAGE` (100), `MAX_REVIEW_WORDS` (500).

### Status lifecycle

| From → To | Path |
|---|---|
| (new) → `pending` / `approved` | storefront submit (`auto_approve_reviews`, then `fluent_cart/review/submission_status`, which may only demote) |
| (new) → any of the four | admin Add Review (`ReviewCreateRequest`; default `approved`) |
| (new) → `approved` | admin reply (`buildAdminReplyData()`) |
| `approved` → `pending` | customer edit when auto-approve is off; `fluent_cart/review/update_status` may demote only |
| any → any | admin `PUT reviews/{id}` (validated against `getReviewStatuses()`), `bulk-action` (`approve`/`pending`/`spam`/`trash`) |
| any → deleted | admin delete / bulk delete — hard `DELETE` of the row **and its replies**. `trash` is only a status; nothing purges it |

---

## `fct_review_interactions` (Pro)

Schema: `fluent-cart-pro/app/Modules/Reviews/Database/Migrations/ReviewInteractionsMigrator.php` (via `dbDelta`, charset from `$wpdb->get_charset_collate()`).

| Column | Type | Nullable | Default | Notes |
|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | NO | AUTO_INCREMENT | PK |
| `review_id` | BIGINT(20) UNSIGNED | NO | | `fct_product_reviews.id` |
| `user_id` | BIGINT(20) UNSIGNED | NO | 0 | Voter. Voting requires login, so always > 0 in practice |
| `ip_address` | VARCHAR(45) | NO | `''` | Forensics only, not identity |
| `type` | VARCHAR(20) | NO | `'vote'` | `vote` \| `report` |
| `value` | TINYINT(1) | YES | NULL | `1` helpful, `-1` not helpful (`ReviewInteraction::VALUE_*`) |
| `note` | TEXT | YES | NULL | Report reason |
| `created_at` | TIMESTAMP | YES | NULL | Model sets `UPDATED_AT = null`; no `updated_at` column |

| Index | Columns |
|---|---|
| `{prefix}fct_ri__review_user_type_idx` | UNIQUE `review_id, user_id, type` — one vote per user per review |
| `{prefix}fct_ri__review_type_idx` | `review_id, type` |

Model `ReviewInteraction`: fillable `review_id, user_id, ip_address, type, value, note`. Scopes `votes()`, `reports()`, `forReview()`, `helpful()`, `notHelpful()`. Helper `voteCountsFor($id)`. Rows are deleted on `fluent_cart/review/before_delete` (`ReviewVoteHandler::cleanupVotes`). No code writes `type = 'report'`.

---

## `fct_product_details.other_info` — review keys

| Key | Type | Writer | Notes |
|---|---|---|---|
| `average_rating` | float (2 dp) | `ProductReviewResource::recalculateProductRatings()` | Mean over approved top-level reviews with `rating` 1–5. `0` when none |
| `review_count` | int | same | **All** approved top-level reviews, rated or not. Matches `getStatusCounts()['approved']` |
| `rating_breakdown` | `{"5":n,"4":n,"3":n,"2":n,"1":n}` | same | Per star, approved top-level |
| `reviews_enabled` | `yes` \| `no` | product editor (`ProductUpdateRequest` → `ProductDetailResource` merge) | Absent = enabled. A product with no detail row is treated as enabled |

`recalculateProductRatings()` writes the three aggregate keys in one `JSON_MERGE_PATCH(…, JSON_OBJECT(…))` UPDATE per product. The patch is built from `JSON_OBJECT()` because WPFluent rewrites every `"` in a compiled query to a backtick, and MariaDB lacks `CAST(… AS JSON)`. Products with no `fct_product_details` row are skipped.

---

## Migration and Upgrade Behaviour

| Event | What runs |
|---|---|
| Fresh install / activation | `DBMigrator::run_migrate()` → `migrate()` iterates `$migrators` (includes `ProductReviewsMigrator`, `database/DBMigrator.php:74`) → `Schema::createTableIfNotExist()` → `do_action('fluent_cart/after_migrate')` |
| Plugin update | `DBMigrator::maybeMigrateDBChanges()` when `_fluent_cart_db_version` < `FLUENTCART_DB_VERSION` (now `1.0.53`), behind an advisory lock → `ProductReviewsMigrator::migrate()` (`database/DBMigrator.php:190`, "2026-09-07") |
| Pro, on activation / free `after_migrate` | `ProDBMigrator::migrate()` → reviews `DBMigrator::migrate()` **only if** `ModuleSettings::isActive('reviews')` |
| Pro, on update | `ProDBMigrator::maybeMigrateDBChanges()` when `_fluentcart_pro_db_version` < `FLUENTCART_PRO_DB_VERSION` (`1.0.1`), same module gate |
| Pro, module toggled on | `fluent_cart/module/activated/reviews` → reviews `DBMigrator::migrate()` |
| Existing products, first summary read | `getProductRatingSummary()` backfills a missing `rating_breakdown` by calling `recalculateProductRatings()` once, throttled by the transient `fct_rating_backfill_{postId}` (60 s) |

Caveats:

- `ProductReviewsMigrator` is create-if-missing only. It has no `migrated()` hook and no `addColumnIfNotExists()` steps. A table created by a pre-squash feature-branch build with an older column set is **not** altered. Any future column needs an explicit `addColumnIfNotExists()` + version bump.
- Turning the module off drops nothing. No uninstall path removes `fct_product_reviews`. Pro's `DBMigrator::dropTable()` exists but nothing in Pro calls it.
- Deleting a product does not delete its review rows. No product-deletion path references `ProductReview`.
- Pre-squash data in `wp_comments` (`comment_type = 'fct_product_review'`, per the old feature-branch doc) has **no** migrator into `fct_product_reviews` on `develop`.

---

## Model Docblock Drift

`ProductReview.php` docblocks disagree with the code in two places:

| Docblock | Reality |
|---|---|
| `@property string $type` | No `type` column in `fct_product_reviews` |
| `getMediaAttribute()`: "`[{id, type, order}, ...]`" | Stored items are `{attachment_id, url, type, name, size}` (Pro `ReviewMediaService`) |
