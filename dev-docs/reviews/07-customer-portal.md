# Product Reviews — Customer Portal & Order Review Page

> **Last updated:** 2026-10-01
> See [README.md](README.md) for the full file map.

Two customer-facing surfaces outside the product page: **My Reviews** in the customer dashboard (logged-in), and the public **order review page** reached from an order email by order hash (guest-capable). Both reuse the storefront review form (`ProductReviewRenderer::renderForm()` + `resources/public/single-product/ReviewForm.js`).

---

## Files

| File | Role |
|---|---|
| `resources/public/customer-profile/Vue/MyReviews.vue` | My Reviews page: "To Be Reviewed" + "History" tabs |
| `resources/public/customer-profile/Start.js` | Route `reviews` (`/reviews`, line 106) with `beforeEnter` guard (line 117) |
| `app/Hooks/Handlers/ShortCodes/CustomerProfileHandler.php` | Menu item `reviews` (line 313), removed when reviews are off (line 337); `fluentcart_customer_profile_vars.reviews_enabled` (line 444) |
| `app/Views/frontend/customer_menu.php` | Renders the menu; the squash only changed the avatar block (img with `onerror` + SVG placeholder) |
| `app/Http/Controllers/FrontendControllers/ProductReviewFrontendController.php` | `getReviewsByCustomer()` (line 876), `getReviewSubmissionForm()` (line 820) |
| `app/Services/ProductReviewService.php` | `getPendingReviewProducts()` (1654), `getCustomerReviewsPayload()` (1590), `countCustomerReviews()` (1580), identity helpers (1521–1578) |
| `app/Modules/Templating/AssetLoader.php` | Dashboard loads `loadReviewSubmissionFormAssets()` while the module is active (line 510) |
| `app/Hooks/Handlers/ShortCodes/OrderReviewShortCode.php` | `[fluent_cart_order_review]` |
| `app/Services/Renderer/OrderReviewRenderer.php` | Order review page body |
| `app/Http/Routes/WebRoutes.php` | `?fluent-cart=order-review` route (line 288) |
| `resources/public/order-review/order-review.js` / `order-review.scss` | Row swap after submit; page styles |
| `app/Models/Order.php` | `getOrderReviewUrl()` (1148), `reviewUrlForHash()` (1160) |
| `app/CPT/Pages.php` | `order_review` core page (`[fluent_cart_order_review]`) |

---

## My Reviews — Routes and Gating

| Layer | Gate |
|---|---|
| Menu | `CustomerProfileHandler` unsets `reviews` when `getReviewSettings()['reviews_enabled'] !== 'yes'` |
| SPA route | `Start.js` `beforeEnter` → `/` when `fluentcart_customer_profile_vars.reviews_enabled` is falsy |
| REST | Both endpoints return 404 "Reviews are currently disabled" when off |
| Policy | `customer-profile` group, `CustomerFrontendPolicy`: logged in and not pending email verification |

### REST (`app/Http/Routes/frontend_routes.php:101`)

| Method | Route | Handler | Returns |
|---|---|---|---|
| GET | `customer-profile/reviews?type=pending` | `getReviewsByCustomer()` | `products[]` + `history_total` (so the History tab label has a count before it is opened) |
| GET | `customer-profile/reviews?per_page=&page=` | `getReviewsByCustomer()` | `reviews` paginator (`per_page` clamped 1–50). Empty paginator when no customer row |
| GET | `customer-profile/reviews/submission-form?post_id=&item_id=` | `getReviewSubmissionForm()` | `{html}` — `ProductReviewRenderer(postId, ['container'=>'modal','layout'=>'inline','itemId'=>…])->renderForm()`. 404 for unpublished product or empty render (product toggle off); 422 when `resolveReviewItem()` returns `null` |

---

## "To Be Reviewed" List (`getPendingReviewProducts()`)

| Step | Rule |
|---|---|
| Orders | Customer's latest 50 orders by `id DESC` — **any order status** (same as `hasOrderedProduct()`, the verified_buyers submit check) |
| Lines | Chunks of 10 orders, each `LIMIT 200` items, stop at 200 candidates; re-ranked by order recency in PHP. First sighting per `post_id` wins (keeps that line's `title` as `variation_title`, `created_at` as `last_purchased_at`) |
| Excluded | Already reviewed (`activeReviewsOfCustomerQuery()` on `post_id` — any item slot), product toggle `reviews_enabled = 'no'`, post not `publish` |
| `variation_title` | Only for products whose `variation_type` is set and not `simple` |
| Cap | 50 products |
| Granularity | **Product level.** The row's button sends `post_id` only, so the form opens for the product slot even when a variation title is shown |

Row shape: `post_id, title, variation_title, url, thumbnail, last_purchased_at`.

---

## History List (`getCustomerReviewsPayload()`)

| Concern | Rule |
|---|---|
| Ownership | `scopeReviewsOfCustomer()`: `reviewer_email IN customerIdentityEmails()` (customer email + linked WP user email) **or** `user_id = customer.user_id` |
| Statuses | `Status::getReviewAuthorVisibleStatuses()` (`app/Helpers/Status.php:410`) — all statuses minus `spam`, `trash`. Deliberately not the filterable `getReviewDuplicateStatuses()` |
| Top level | `whereNull('parent_id')` |
| Order | `created_at DESC, id DESC` |
| Added fields | `can_edit` (`user_id` equals the viewer), `product_title`, `product_url`, `product_thumbnail`, `item_label` |
| Hidden fields | `reviewer_email, user_id, customer_id, order_id, meta` |
| Extension | `fluent_cart/review/customer_reviews_response` (Pro adds `media`) |

**Status pill in the UI**: `approved` → "Approved", anything else → "Pending" (spam/trash never arrive). Tests: `tests/codeception/Integration/Services/CustomerReviewHistoryStatusTest.php`.

---

## `MyReviews.vue` Behaviour

| Concern | Behaviour |
|---|---|
| Initial tab | `to-review`; switches to `history` when the pending list comes back empty |
| Lazy load | History fetches on first activation; `historyRequestId` drops out-of-order responses |
| Write / Edit | `openReviewForm()` (line 421) GETs `submission-form`, injects the HTML into `formHolder`, dispatches `fct-review-form-mount` with `{container, open: true}`; `ReviewForm.js` hands back `detail.controller` (stored with `markRaw`). Edit passes `item_id` so an item-level review opens its own slot |
| Edit button | Only when `review.can_edit` — guest reviews matched by email are read-only |
| After submit | `fct-review-submitted` → row queued until `fct-review-overlay-closed`, then `settleSubmission()` (line 488) removes it from pending, bumps the History count, reloads History. Focus moves to the next "Write a Review" button or the active tab |
| Text | Trimmed in JS at 260 chars (`contentPreviewLength`, line 307) on a word boundary, with Read more / Show less |
| Photos (Pro) | `review.media` → `el-image` lightbox scoped to the row (`preview-teleported`), videos as `<video>` |
| Cleanup | `beforeUnmount` removes listeners and calls `releaseReviewForm()` |

Strings: all 21 `$t()` literals are in `app/Services/Translations/customer-profile-translation.php` (checked 2026-10-01).

---

## Order Review Page

### Entry points

| Path | Rendered by | Title | Status on failure |
|---|---|---|---|
| `?fluent-cart=order-review&order_hash={uuid}` | `WebRoutes` case `order-review` → `OrderReviewRenderer(hash)->render()` inside `FrontendView::make()` with `wp_head`/`wp_footer` forced on | Renderer prints `<h1>` | `status_header(404)` |
| Store page with `[fluent_cart_order_review]` (`?order_hash=`) | `OrderReviewShortCode::render()` → `OrderReviewRenderer(hash, ['showTitle' => false])` | Page title | Page keeps its own status |

`OrderReviewShortCode` returns `''` in editor previews (`action=edit` or `REST_REQUEST`) with no hash. It is registered unconditionally (`app/Hooks/actions.php:29`).

### URL generation

`Order::reviewUrlForHash()` uses the chosen page (`StoreSettings::getOrderReviewPage()`) plus `order_hash` when one is set, otherwise the `?fluent-cart=order-review` route on `home_url()`. Exposed to emails as smartcode `{{order.review_url}}` (`EditorShortCodeHelper.php:223`, resolved in `OrderParser::getReviewUrl()`, line 376). **No default email template includes it**; a store adds it to an order email.

### Access model (order hash)

| Question | Rule |
|---|---|
| Can the page be **seen**? | `resolveOrder()`: hash non-empty, an order with that `uuid` exists, reviews enabled store-wide, `fluent_cart/order_review/can_view` (default `true`). **Any order status** |
| Can a row be **reviewed** through the hash? | `ProductReviewService::resolveOrderGrant($postId, $hash, $itemId)` (line 271): order status in `Status::getOrderSuccessStatuses()`, the order has a line for that product — and, with an item, for that exact `object_id`. Memoized per `hash:post:item` |
| What does a grant bypass? | `canSubmitReview()`: the `verified_buyers` and `logged_in` permission-mode checks |
| Whose review is it? | `grantOwnsSubmission()`: the grant owns it unless the visitor is signed in as the order's customer. Owned → reviewer name/email/customer/user from `orderGrantIdentity()` (the buyer, never typed fields); `order_id` always recorded |
| Verified badge | Still `isVerifiedPurchase()` (successful order) — not implied by the grant |
| Item-level reviews | Only via a grant covering the item; otherwise 403 "Reviews of a specific item are only accepted through the order link that includes it." |
| Rate limit | Grant bucket `g{order_id}`, limit `max(5, grantProductCount + 2)` per hour; others 5/hour per user or IP |
| Indexing | `wp_robots_no_robots` — added in `render()` for the route, and at `template_redirect` by `AssetLoader::markOrderReviewPageNoIndex()` (line 94) for the chosen page |

Tests: `tests/codeception/Functional/Frontend/Reviews/OrderHashReviewCest.php`, `tests/codeception/Integration/Services/ProductReviewOrderGrantTest.php`.

### Rendering (`OrderReviewRenderer`)

| Step | Behaviour |
|---|---|
| Assets | `order-review.scss` before the guard (not-found view needs it); then `AssetLoader::loadReviewSubmissionFormAssets()` and `order-review.js`. On the chosen page `AssetLoader::enqueueAssets()` case `order_review` (line 122) enqueues both in the head |
| Not found | Shared `frontend/not-found.php` fragment. Module off → "Reviews are not available right now"; else "Sorry, no order found." |
| Rows (`reviewableItems()`) | One per distinct `(post_id, object_id)` line, skipping `fee`/`signup_fee` lines and unpublished products. Variable product + existing variation → item slot; otherwise product slot (item 0). No paging, no cap |
| Row state | `enabled` (per-product toggle) → "Reviews are turned off for this product."; `reviewed` (`reviewedSlots()` on `effectiveReviewerIdentity()` + duplicate statuses) → "You’ve already reviewed this product…"; else the form |
| Form | `render_block('fluent-cart/write-a-review-button', ['query_type'=>'custom','product_id'=>…,'container'=>'modal','layout'=>'inline'])`, attrs filterable via `fluent_cart/order_review/block_attributes`. The hash and item reach `ProductReviewRenderer` through a scoped `fluent_cart/review/renderer_options` filter (`injectGrantIntoRenderers()`), which also sets `existingReview = null` |
| Header | Pending-row count (`_n()`), `Order #{invoice_no}`; swapped to "Thanks for your order." when all rows are done |
| JS | `order-review.js` listens for `fct-review-submitted` / `fct-review-overlay-closed` keyed on `(postId, itemId)` and swaps the row to its pre-rendered "done" note after the overlay closes |

### Page setting

`order_review_page_id` in store settings (`api/StoreSettings.php:96`, default `''`; sanitized `intval` in `FluentMetaRequest`). Selector in Settings → Pages Setup; shown in WP Pages list as "Order Review Page" (`MenuHandler::addDisplayPostStates()`). Hidden, along with the dashboard prompt and onboarding page generation, while the module is off — see [09-configuration.md](09-configuration.md).

---

## Known Issues (recorded, not fixed)

| # | Issue |
|---|---|
| C1 | **Dead Pro hook.** Pro `ReviewMediaHandler` registers `fluent_cart/customer_profile/review_form` → `addDashboardPhotoConfig()`, commented as feeding a Vue review form. Free never applies that filter; My Reviews now mounts the server-rendered form (photo zone arrives via `form_extra_fields`) |
| C2 | "To Be Reviewed" lists products from orders in **any** status (failed, cancelled, unpaid), matching `hasOrderedProduct()`; the order-review grant requires a successful order. The two surfaces disagree on what "bought" means |
| C3 | A pending row shows the purchased variation's title, but "Write a Review" opens the product-level slot (`item_id` not sent). An item-level review is only possible from the order review page |
| C4 | A product counts as reviewed once **any** slot of it is reviewed; reviewing one variation on the order page drops the whole product from "To Be Reviewed" |
| C5 | `getReviewSubmissionForm()` docblock says "Product level only", but the method accepts `item_id` (used by History edits) |
| C6 | `OrderReviewRenderer::injectGrantIntoRenderers()` comment refers to `reviewedProductIds()`; the method is `reviewedSlots()` |
| C7 | `MyReviews.vue` carries two stacked docblocks above `openReviewForm()` and above `settleSubmission()` (old + new) |
| C8 | The order review page is visible for unpaid orders (by design, see `resolveOrder()` docblock); guests on such orders get a log-in CTA rather than a form |
