# Product Reviews — Emails

> **Last updated:** 2026-10-01
> See [README.md](README.md) for the full file map.

Three transactional emails, three domain events, two queued "done" hooks, a once-only send lease, a `{{review.*}}` smartcode parser and one new `{{order.*}}` code. All core (free); Pro adds nothing to the email path.

---

## The Three Notifications

Registered in `EmailNotifications::getDefaultNotifications()` (`app/Services/Email/EmailNotifications.php:652-719`), group `review`, label "Review Actions", all `is_async => false`, all default `active => yes`, all `smartcode_groups => []`.

| Name | Event (mailer listens on) | Recipient | `to` | Template (`app/Views/emails/…`) | Default subject | Pre-header |
|---|---|---|---|---|---|---|
| `review_submitted_admin` | `review_created` → `fluent_cart/review_created` | `admin` | — (mail settings `admin_email`, then `fluent_cart/admin_email/notification_recipient`) | `review/submitted/admin.php` | "New Review Submitted" | "A new product review has been submitted." |
| `review_approved_customer` | `review_approved_done` → `fluent_cart/review_approved_done` | `customer` | `{{review.recipient_email}}` | `review/approved/customer.php` | "Your review of {{review.product_title}} is now live" | "Your review is now live." |
| `review_replied_customer` | `review_replied_done` → `fluent_cart/review_replied_done` | `customer` | `{{review.recipient_email}}` | `review/replied/customer.php` | "{{settings.store_name}} replied to your review of {{review.product_title}}" | "The store has replied to your review." |

The customer notifications declare their own `to` because the built-in `customer` recipient maps to `{{order.customer.email}}` (`EMAIL_RECIPIENT_MAP`), and a review has no order. `resolveRecipientTemplate()` returns a declared `to` verbatim; `parseEmailContent()` then runs it through the smartcode parser.

---

## Events

| Event class | Hook | Payload (`toArray()`) | Dispatched from | Async follow-up |
|---|---|---|---|---|
| `app/Events/ReviewCreated.php` | `fluent_cart/review_created` | `review`, `product` (`load('product')`) | `ProductReviewFrontendController::submitReview()` only — **not** admin create, not Pro customer replies | none |
| `app/Events/ReviewApproved.php` | `fluent_cart/review_approved` | `review`, `product` (`loadMissing`) | `ReviewApproved::dispatchIfApproved()` (`:43`) from: storefront create (born approved), admin create, `ProductReviewResource::update()`, `dispatchApprovedEventsForBulk()` | `afterDispatch()` (`:96`) enqueues `fluent_cart/review_approved_async_private_handle` `{review_id}` (Action Scheduler, group `fluent-cart`) |
| `app/Events/ReviewReplied.php` | `fluent_cart/review_replied` | `reply`, `review` (parent), `product` | `ReviewReplied::dispatchIfStoreReply()` (`:60`) from `ProductReviewController::reply()` and `ProductReviewResource::bulkReply()`, both **after** commit | `afterDispatch()` (`:104`) enqueues `fluent_cart/review_replied_async_private_handle` `{reply_id}` |

`dispatchIfApproved()` returns early for a reply, a non-approved row, or a previous status already `approved` — the event is the **transition**. `dispatchIfStoreReply()` requires `parent_id` and `is_admin_reply`. All three set `shouldCreateActivity() = false`. `EventDispatcher::dispatch()` runs `afterDispatch()` before `do_action($hook)`.

### Settled ("done") hooks — `app/Hooks/actions.php:199-252`

| Async action | Handler re-checks | Fires |
|---|---|---|
| `fluent_cart/review_approved_async_private_handle` (`:203`, registered `:221`) | row exists, top-level, still `approved` | `fluent_cart/review_approved_done` `['review','product']` |
| `fluent_cart/review_replied_async_private_handle` (`:227`, registered `:252`) | reply exists, is a store reply, `approved`; parent exists, top-level, `approved` | `fluent_cart/review_replied_done` `['reply','review','product']` |

Same split as `order_paid` / `order_paid_done`: integrations should hang on the `_done` hooks. If Action Scheduler is not loaded (`as_enqueue_async_action` missing), `afterDispatch()` returns and **no `_done` hook — and so no customer email — ever fires**.

### Timing per path

| Path | Admin "submitted" email | Customer "approved" email | Customer "replied" email |
|---|---|---|---|
| Storefront submit, moderated | sync, in the request | later, when a moderator approves | — |
| Storefront submit, auto-approved | sync | queued immediately (`ReviewApproved` fires before `ReviewCreated`) | — |
| Admin Add Review (approved) | none | queued | — |
| Single / bulk approve | — | queued per newly approved row | — |
| Admin reply / bulk reply | — | — | queued per reply |
| Pro customer follow-up reply | none (`ReviewCreated` not dispatched) | — | none |

---

## Mailer — `app/Services/Email/EmailNotificationMailer.php`

Registered in `register()` (wired from `app/Hooks/actions.php:20`), all at priority 999:

| Listener | Line | Behaviour |
|---|---|---|
| `fluent_cart/review_created` | `:153` | top-level only → `mailEmailsOfEvent('review_created', $data)` (plain send, no lease) |
| `fluent_cart/review_approved_done` | `:173` | top-level `ProductReview` → `activeNotificationNamesOfEvent()` (none → return) → `resolveNotificationRecipient()` empty → return **without** leasing → `claimApprovalNotice()` → `sendUnderNoticeLease()` |
| `fluent_cart/review_replied_done` | `:214` | needs `reply` + top-level `review` → active names → recipient → skip when the reply's author **is** the reviewer (same `user_id`, or same address case-insensitively) → `claimReplyNotice()` → `sendUnderNoticeLease()` |

### Send lease — `sendUnderNoticeLease()` (`:289`)

Delivery is judged by the transport: `wp_mail_succeeded` must fire and `wp_mail_failed` must not, both watched only for this send. Per notification name, in order:

1. skip names already delivered under an earlier lease (`deliveredApprovalNotices()` / `deliveredReplyNotices()`),
2. `mailByEmailName($name, $data)` (`:457`),
3. on success record the delivered set immediately (`record…NoticeDeliveries()`), on failure stop,
4. `finally` settle: all delivered → `sent`; otherwise release the lease, keeping the delivered names.

Lease storage — `ProductReviewService` (`app/Services/ProductReviewService.php`), on the row's `other_info` JSON:

| Key | Values |
|---|---|
| `approval_notice` (review row) / `reply_notice` (reply row) | absent = claimable · `sending` · `sent` (final) |
| `…_at` | GMT time of the claim / send |
| `…_token` | holder token (`wp_generate_password(16)`) — settle/record only match it |
| `…_delivered` | JSON array of notification names delivered under a released lease |

`claimNoticeOnce()` (`:1984`) is a single conditional `UPDATE … JSON_MERGE_PATCH` — exactly one caller wins. A `sending` lease older than `NOTICE_LEASE_SECONDS = 15 min` (`:66`) is treated as abandoned and may be re-claimed. Semantics: once per row; at-least-once only if a worker dies between the transport accepting a message and the one `UPDATE` recording it. These keys are system-owned — request `meta` cannot set or erase them (`ProductReviewResource::SYSTEM_OTHER_INFO_PREFIXES`). A second store reply to the same review gets its own lease (it sits on the reply row).

### Recipient — `ProductReviewService::resolveNotificationRecipient()` (`:1817`)

First `is_email()`-valid candidate of: `reviewer_email` → the WP user's `user_email` (`user_id`) → the customer's `email` (`customer_id`). Never the order's email. Empty → no send, no lease. A reply notifies the author of the **parent** review.

---

## Module Switch — **505ac1de3b**

`EmailNotifications::getNotifications()` (`:25`) applies `fluent_cart/email_notifications`, then, when `ModuleSettings::isActive('reviews')` is false, drops every notification whose `event` is in `REVIEW_EVENTS = ['review_created', 'review_approved_done', 'review_replied_done']` (`:23`).

| Effect while the module is off | Why |
|---|---|
| Settings → Email Notifications hides the "Review Actions" group | screen lists `getNotifications()` |
| Nothing sends | `getNotificationsOfEvent()` / `activeNotificationNamesOfEvent()` read the same list |
| Preview of a `review.*` template → 422 "Invalid or missing template" | `previewDefaultTemplate()` validates against `getNotifications()` template paths |
| Stored per-notification config is kept | config lives in `fct_meta` `email_notifications_config.notification_config.{name}`, keyed by name, untouched; merged back on when the module returns |
| Add-on notifications on these three events are filtered too | the filter runs after `fluent_cart/email_notifications`, matched by `event` |

Test: `tests/codeception/Integration/Services/ReviewSettingsFollowModuleTest.php::test_the_review_notifications_leave_the_email_settings_while_the_module_is_off` (`:111`). Sibling module-switch fixes: **dca5a372b7** (settings + rating block), **0a0f83ce58** (products screens), **c42249a915** (order-review page).

The events themselves still dispatch while the module is off (nothing in `ReviewApproved`/`ReviewReplied`/`ReviewCreated` checks it); only the notifications are gone.

---

## Templates — `app/Views/emails/review/`

Rendered through `TemplateService::getTemplateByPathName()` with the event payload as view data, then wrapped by `emails.general_template` in `parseEmailContent()` (`EmailNotificationMailer.php:530`). The order header (`emails.parts.order_header`) is rendered only when `$data['order']` is an `Order` model — never for review mail.

| Template | Vars | Content |
|---|---|---|
| `submitted/admin.php` | `$review`, `$product` | Returns early unless `$review instanceof ProductReview`. "{name} has submitted a new review of {product (item)}"; pending/live sentence; card: stars + "N out of 5", title, `nl2br(esc_html(content))`; facts row: name · email, "Verified purchase", "N photo(s)" (`media_count`), Pending/Approved pill; button "Moderate review" / "View review" → `admin.php?page=fluent-cart#/reviews/{id}/view` |
| `approved/customer.php` | `$review`, `$product` | "Hello {name}," → "Your review of {product (item)} has been approved…"; same card; footer "Verified purchase · {product}"; button "See your review" → `get_permalink($product->ID ?: $review->post_id)` (omitted when none) |
| `replied/customer.php` | `$reply`, `$review`, `$product` | "{store} has replied to your review of {product (item)}"; "Your review" card; reply card with left accent "Reply from {store}"; button "See the reply" → product permalink. Store name = `StoreSettings::get('store_name')`, falling back to `get_bloginfo('name')` |

Common rules:
- Item label: each template clones `$review` and runs `ProductReviewService::attachItemLabels()` on the copy (the label is an attribute that must not be saved back), appending "(Variation)" to the product title.
- Stars: `&#9733;`/`&#9734;` glyphs coloured by `ProductReviewRenderer::starColors()` (filter `fluent_cart/reviews/star_colors`, **365cad1d0e**; previously hard-coded `#f59e0b` / `#d1d5db`) plus the number in words, so the rating reads without colour.
- Body text escaped with `esc_html()` then `nl2br()`.
- `is_default_body = yes` uses these files; a custom body (`email_body`) replaces them and is parsed with smartcodes (Pro block-email path via `fluent_cart/parse_email_block_content`).

---

## Smartcodes

### `{{review.*}}` — `app/Services/ShortCodeParser/Parsers/ReviewParser.php`

Registered as `'review' => Parsers\ReviewParser::class` in `config/shortcode.php`, resolved by `SmartCodeParser` (used by `ShortcodeTemplateBuilder::make()` for body, subject and `to`). Reads `review`, `product`, `reply` from the payload; works on a model or its array form.

| Code | Returns |
|---|---|
| `{{review.reviewer_name}}` | `esc_html` name |
| `{{review.reviewer_email}}` | `esc_html` stored email |
| `{{review.recipient_email}}` | **raw** address from `resolveNotificationRecipient()` (model) or `is_email()`-checked `reviewer_email` (array); `''` if none |
| `{{review.title}}` | `esc_html` |
| `{{review.content}}` | `wp_kses_post` of the `content` accessor (column is `review`) |
| `{{review.rating}}` | integer string |
| `{{review.rating_stars}}` | 5 glyphs, `&#9733;` × rating + `&#9734;` × rest |
| `{{review.status}}` | `esc_html` status |
| `{{review.product_title}}` | `$product->post_title`, else `get_post_field('post_title', review.post_id)` |
| `{{review.product_url}}` | `esc_url(get_permalink(product ID ?: review.post_id))` |
| `{{review.reply_content}}` | `wp_kses_post` of the reply's content, `''` without a reply |
| `{{review.replier_name}}` | `esc_html` reply author name, `''` without a reply |
| anything else | `null` → falls through to the parser's fallback filter (no blank over a typo) |

No review in the payload → every code renders `''`.

### `{{order.review_url}}` — added to the order parser

| Piece | Location | Behaviour |
|---|---|---|
| `OrderParser::$methodMap['review_url'] => 'getReviewUrl'` | `Parsers/OrderParser.php:59`, method `:376` | `Order::reviewUrlForHash(uuid)`; falls back to loading the order by `id` → `getOrderReviewUrl()`; returns the raw code when no order |
| Editor picker | `app/Helpers/EditorShortCodeHelper.php:223` | "Order Review Link" |
| URL builder | `app/Models/Order.php` `reviewUrlForHash()` / `getOrderReviewUrl()` | store's Order Review page (`StoreSettings::getOrderReviewPage()`) + `?order_hash=`; when no page is set, `home_url('?fluent-cart=order-review&order_hash=…')`. Never wrapped in `wp_login_url()` — the uuid is the credential (see [04-submission-and-moderation.md](04-submission-and-moderation.md#order-review-page-path-4-specifics)) |

No core notification uses `{{order.review_url}}` by default; it is for store-edited order emails (best after fulfilment — the grant only works for success-status orders).

---

## Preview — `EmailPreviewService::getPreviewData()` (`app/Services/Email/EmailPreviewService.php:14`)

Endpoint `POST email-notification/preview-default-template` (`EmailNotificationController::previewDefaultTemplate()`, `StoreSensitivePolicy`). For any `template` starting `review.` (`:49-60`):

| Key | Value |
|---|---|
| `product` | newest published product (`getPreviewProduct()` `:95`), or `(object) ['ID' => 0, 'post_title' => 'Sample Product']` — then no button |
| `review` | unsaved `ProductReview` (`getDummyReview()` `:112`): John Doe, `john.doe@example.com`, 5★, approved, `id = 0` |
| `reply` | for `review.replied.*` only (`getDummyReply()` `:128`): "The Store Team", `is_admin_reply = 1` |
| `order`, `transaction` | forced `null`, so no order header |

Add-ons can still adjust with `fluent_cart/email/preview_data`. Test: `tests/codeception/Integration/Services/EmailPreviewServiceTest.php`.

---

## Hooks

| Hook | Type | Payload | Use |
|---|---|---|---|
| `fluent_cart/review_created` | action | `['review','product']` | admin email; sync, in the submit request |
| `fluent_cart/review_approved` | action | `['review','product']` | transition, in-request |
| `fluent_cart/review_approved_done` | action | `['review','product']` | settled; approval email; **recommended for integrations** |
| `fluent_cart/review_replied` | action | `['reply','review','product']` | transition, post-commit |
| `fluent_cart/review_replied_done` | action | `['reply','review','product']` | settled; reply email; **recommended** |
| `fluent_cart/email_notifications` | filter | registry | add/modify notifications (review ones still drop when module off) |
| `fluent_cart/email_notification/mailer` | filter | `Mailer, ['event','mail_name','recipient','notification','data']` | last-chance mailer edit |
| `fluent_cart/admin_email/notification_recipient` | filter | `$to, …` | reroute `review_submitted_admin` |
| `fluent_cart/reviews/star_colors` | filter | `['filled','empty']` | star colours in all three templates |
| `fluent_cart/email/preview_data` | filter | `$data, ['template']` | preview data |

`fluent_cart/should_send_email_notification` is **not** consulted for review mail: `mailEmailsOfEvent()` applies it only when `$data['order']` is an `Order`, and the lease path calls `mailByEmailName()`, which never applies it.

---

## Tests

| Area | File |
|---|---|
| Admin "submitted" email | `tests/codeception/Integration/Services/ReviewSubmittedAdminEmailTest.php` |
| Approval email + lease | `tests/codeception/Integration/Services/ReviewApprovedNotificationTest.php`, `tests/codeception/Integration/Events/ReviewApprovedEventTest.php` |
| Reply email + lease | `tests/codeception/Integration/Services/ReviewRepliedNotificationTest.php`, `tests/codeception/Integration/Events/ReviewRepliedEventTest.php` |
| Module switch | `tests/codeception/Integration/Services/ReviewSettingsFollowModuleTest.php` |
| Preview | `tests/codeception/Integration/Services/EmailPreviewServiceTest.php` |
| Star colour filter (incl. email templates) | `tests/codeception/Integration/Services/Renderer/ReviewStarColourFilterTest.php` |
| Spec | `tests/codeception/Cases/reviews.md` → "Approval notice", "Reply notice" |

---

## Known Gaps / Inconsistencies (recorded, not fixed)

| # | Finding | Where |
|---|---|---|
| 1 | `{{review.*}}` codes are not offered in the email editor's smartcode picker — all three notifications have `smartcode_groups => []` and `EditorShortCodeHelper` has no review group; only `{{order.review_url}}` was added | `EmailNotifications.php:652-719`, `app/Helpers/EditorShortCodeHelper.php` |
| 2 | `ShortcodeParser.php:302-306` comments that a `methodMap` entry "alone would render an empty string in a real email" because real email goes through this class — but no caller of `ShortcodeParser` exists in `app/` or `api/`; real mail goes `ShortcodeTemplateBuilder` → `SmartCodeParser` → `OrderParser::getReviewUrl()`. The comment is misleading and the branch is likely dead | `app/Services/ShortCodeParser/ShortcodeParser.php` |
| 3 | `approved/customer.php` and `replied/customer.php` lack the `instanceof ProductReview` guard that `submitted/admin.php` has; `clone $review` on a null fatals (a custom add-on preview without a review would take the screen down) | `app/Views/emails/review/*/customer.php` |
| 4 | Replying to a review that is still pending sends **no** reply email, ever: the queued job sees the parent not approved and returns; approving the review later does not re-announce the reply | `app/Hooks/actions.php:242-244` |
| 5 | No Action Scheduler → no approval/reply emails at all, silently (no sync fallback) | `ReviewApproved::afterDispatch()`, `ReviewReplied::afterDispatch()` |
| 6 | A store auto-approving reviews mails the reviewer "Your review … is now live" seconds after they submit, alongside the admin "submitted" mail — by design, but there is no setting to suppress just that case | `ProductReviewFrontendController.php:493-499` |
| 7 | Orphan docblock in `EmailPreviewService`: the `getDummyReview()` doc ("A stand-in review…") sits stacked above `getPreviewProduct()`'s own doc | `EmailPreviewService.php:83-95` |
| 8 | `fluent_cart/should_send_email_notification` cannot veto review mail (see Hooks) | `EmailNotificationMailer.php:398`, `:457` |
