# Product Reviews — Configuration & Settings

> **Last updated:** 2026-10-01
> See [README.md](README.md) for the full file map.

Three storage locations: the reviews **module settings** (the switch and review behaviour), the **store settings** (display toggles and the order review page), and the **product** (`detail.other_info.reviews_enabled`). Everything gated on the module switch is listed at the end.

---

## Module Settings (`wp_options` key `fluent_cart_modules_settings`, sub-key `reviews`)

Read through `ModuleSettings::getAllSettings()` (`api/ModuleSettings.php:29`, static-cached per request), which `wp_parse_args()`s stored values over the `fluent_cart/module_setting/default_values` filter. Free's defaults: `ReviewModule::register()` (`app/Modules/Reviews/ReviewModule.php:33`). Pro's: `ReviewsProInit::register()` (`fluent-cart-pro/app/Modules/Reviews/ReviewsProInit.php`).

| Key | Type | Default | Owner | UI label | Read by |
|---|---|---|---|---|---|
| `active` | `'yes'\|'no'` | `'yes'` | Free | Enable Product Reviews | `ModuleSettings::isActive('reviews')`; exposed as `reviews_enabled` by `getReviewSettings()` |
| `review_permission_mode` | `verified_buyers\|logged_in\|anyone` | `verified_buyers` | Free | Who can leave reviews? | `ProductReviewService::canSubmitReview()` |
| `auto_approve_reviews` | yes/no | `no` | Free | Auto-approve Reviews | Storefront submit status; edit re-moderation |
| `show_verified_badge` | yes/no | `yes` | Free | Show 'Verified Owner' Badge | `ProductReviewRenderer` (absent = on); Add Review modal hides its Verified toggle when `no` |
| `enable_star_rating` | yes/no | `yes` | Free | Enable Star Ratings | `isStarRatingEnabled()` |
| `star_rating_required` | yes/no | `yes` | Free | Star Ratings Required (child of the above) | `isStarRatingRequired()`; `ReviewCreateRequest` rating `required\|min:1` |
| `reviews_per_page` | int | `10` | Free | Reviews Per Page (UI 1–50) | Renderer and `getReviews()` default page size |
| `enable_photo_reviews` | yes/no | `no` | Pro | Photo Reviews | Pro upload zone, `review_media` admin data, Add Review attachments row |
| `auto_approve_photo_reviews` | yes/no | `no` | Pro | Auto-approve Photo Reviews | Pro `fluent_cart/review/submission_status` / `update_status` |
| `max_photos_per_review` | int | `5` | Pro | Max Photos Per Review (UI 1–10) | `ReviewMediaService::getMaxPhotosPerReview()` |
| `max_photo_size_mb` | float | `1` | Pro | Max File Size (MB) (UI 0.1–10) | `ReviewMediaService::getMaxPhotoSizeMb()` |
| `allowed_photo_types` | array | `['jpeg','png','gif','webp']` | Pro | Allowed File Types | `ReviewMediaService::getAllowedPhotoTypes()` |
| `enable_helpful_votes` | yes/no | `yes` | Pro | Helpful Votes | Pro vote endpoints; `admin_single_response` `vote_counts` |

**Read path**: `ProductReviewService::getReviewSettings()` (`app/Services/ProductReviewService.php:1417`) returns the seven free keys (with `active` renamed `reviews_enabled`) merged over every other stored key (the Pro ones). Static cache; `resetReviewSettingsCache()` clears it.

**Not a setting**: threaded / multiple store replies. `isMultipleRepliesAllowed()` is `false` without Pro; with Pro it follows the `fluent_cart/review/allow_threaded_replies` filter (default `false`).

**Developer-only**: star colours via `fluent_cart/reviews/star_colors` → `ReviewModule::printStarColors()` prints a `<style id="fluent-cart-review-star-colors">` in `wp_head` (priority 101) only when changed.

The module is registered in `fluent_cart/module_setting/fields` with `'hidden' => true`, so it does not appear on the Features & addon screen; its own page owns the switch.

---

## Settings Page (`resources/admin/Modules/Settings/ReviewSettings.vue`)

| Item | Value |
|---|---|
| Route | `/settings/product-reviews`, name `product_reviews`, `meta.permission: 'reviews/manage'` |
| Nav | Settings sidebar "Product Reviews", icon `ReviewCard` (`f60405d76f`, outlined in `0cc9790865`) |
| Layout | Tax-configuration pattern (`d2ccd07ce1`): master switch first with a live status line; the rest inside `<Animation :visible="active === 'yes'">` |
| Load | `GET settings/modules` → copies `response.settings.reviews` over the local defaults |
| Save | `POST settings/modules` with **all** module settings loaded at mount + `reviews: {...}`. Header button or Mod+S. Blocked until the load succeeded |
| Pro rows | Photo Reviews and Helpful Votes shown in free with disabled switches and an "Upgrade to Pro" link (`upgradeUrl('feature_lock_review_settings')`). Photo sub-settings only when Pro is active and photos are on |
| Activation hook | `ModuleSettingsController::saveSettings()` fires `fluent_cart/module/activated/reviews` on off→on (and on any child-setting change while on); Pro runs its `DBMigrator` there |

---

## Store Settings (`wp_options` key `fluent_cart_store_settings`)

Defaults: `StoreSettings::getDefaultSettings()` (`api/StoreSettings.php:63`). Sanitized in `FluentMetaRequest`.

| Key | Default | Sanitizer | UI location | Read by |
|---|---|---|---|---|
| `order_review_page_id` | `''` | `intval` | Pages Setup → Select Order Review Page (`order_review_page_grid`, line 910) | `StoreSettings::getOrderReviewPage()` (line 1958) → `Order::reviewUrlForHash()`; `TemplateService` page type `order_review`; WP Pages list post state |
| `show_reviews_in_single_page` | `'yes'` | `sanitize_text_field` | Product Page → Show Reviews In Single Page (line 1021) + block-theme note `show_reviews_note` | `TemplateActions::shouldShowReviewsOnProductPage()` (filter `fluent_cart/single_product_page/show_reviews`) via `ProductReviewRenderer::isVisibleFor()` on singular product pages |
| `show_rating_in_shop` | `'yes'` | `sanitize_text_field` | Product Page → Product Rating → Show Rating in Shop (line 1223) | `ProductCardRender::renderStarRating()`, `ProductRatingBlockEditor::render()` |
| `show_rating_in_relevant` | `'yes'` | `sanitize_text_field` | Product Page → Product Rating → Show Rating in Relevant Products (line 1228) | Same two, when the card is in a relevant/related context (`rating_context = 'relevant'` / block context `fluent-cart/related_product_ids`) |

`StoreSettings::save()` merges the submitted form over the stored values, so a field removed from the form (module off) keeps its value.

---

## Product-Level Setting

| Item | Value |
|---|---|
| Storage | `fct_product_details.other_info.reviews_enabled` — `'yes'\|'no'`; missing = enabled |
| Validation | `ProductUpdateRequest`: rule `detail.other_info.reviews_enabled` → `nullable\|sanitizeText\|in:yes,no` (line 262); sanitizer `sanitize_text_field` (line 527) |
| Editor | `ProductStatus.vue` "Disable reviews for this product" (inverted checkbox, `true-value="no"`); `ProductEditModel` lists `reviews_enabled` among the `other_info` fields `onChangeInputField()` writes |
| Read | `ProductReviewService::isReviewEnabledForProduct()` (line 187) → global switch first, then `primeReviewsEnabled()` (one query per batch, memoized). Also checked directly in `getPendingReviewProducts()` |
| Effect | Storefront list/form/summary hidden, public endpoints refuse, order review row says "Reviews are turned off for this product.", product dropped from "To Be Reviewed" |

Rating cache (written by `ProductReviewResource::recalculateProductRatings()`, not configurable) lives beside it in the same `other_info`: `average_rating`, `review_count`, `rating_breakdown`.

---

## Module Switch — Everything Gated on It

`ModuleSettings::isActive('reviews')` or the equivalent `getReviewSettings()['reviews_enabled']`. Server gates read live state per request; admin Vue gates read the `AppConfig.modules_settings` snapshot from page load.

### Server

| Surface | Gate | Effect while off |
|---|---|---|
| Review blocks + `[fluent_cart_product_reviews]` | `app/Hooks/actions.php:119` | Product Reviews, Write a Review button, Review Form, Review Summary, Review List, Summary Group blocks and the shortcode are **not registered** |
| Product Rating block | Registered always (`actions.php:117`, `dca5a372b7`); `ProductRatingBlockEditor::supports()['inserter']` (line 20), `reviews_active` editor flag (line 84), `render()` returns `''` (line 100) | Out of the inserter, draws nothing in editor or page, but card templates that contain it still parse |
| Card star rating | `ProductCardRender::renderStarRating()` (line 138) | No stars on shop/related cards |
| Classic product page section | `TemplateActions::isReviewModuleAvailable()` (line 382) → `renderProductReviews()` | No list, no form |
| JSON-LD | `ProductSchema::reviewsVisible()` (line 200) | No `aggregateRating` / `review` nodes; product still emitted |
| Store settings form | `StoreSettings::fields()` (line 1724, `dca5a372b7`) | Removes `hr_product_slug`, `product_rating_grid`, `show_reviews_in_single_page`, `show_reviews_note`, `hr_order_review`, `order_review_page_grid`; stored values kept |
| Core pages | `Pages::corePages()` (`app/CPT/Pages.php:57`, `c42249a915`) | `order_review` dropped → dashboard "Set up your pages" no longer asks for it, onboarding does not create it |
| Email notifications | `EmailNotifications::getNotifications()` (line 32, `505ac1de3b`) filters events in `REVIEW_EVENTS` (line 23): `review_created`, `review_approved_done`, `review_replied_done` | `review_submitted_admin`, `review_approved_customer`, `review_replied_customer` neither listed nor sent; their config kept by name |
| Admin top menu child | `AdminHelper::getProductsMenu()` (line 117) | No Products ▸ Reviews |
| WP sidebar | `ReviewModule::registerSidebarMenu()` (line 228) | No `↳ Reviews` |
| Customer dashboard | `CustomerProfileHandler` (line 337) menu; `fluentcart_customer_profile_vars.reviews_enabled`; `AssetLoader` (line 510) skips form assets | No My Reviews; `customer-profile/reviews*` → 404 |
| Storefront REST | `isReviewEnabledForProduct()` in `getReviews`, `getRatingSummary`, `updateReview`, `getModalView`, `getReplies`; `canSubmitReview()` in submit | Refused |
| Order review page | `OrderReviewRenderer::resolveOrder()` (line 209) | "Reviews are not available right now" (route answers 404). Shortcode stays registered |
| Pro reviews module | `ReviewsProInit::register()` returns before routes/hooks | No media, votes, threads; default values still merged |

### Admin SPA

| Surface | Gate |
|---|---|
| `/reviews` routes | `beforeEnter` → `dashboard` (`resources/admin/routes.js:849`) |
| Products table Reviews column + toggle entry | `ProductsTable.vue:21/278`, `ProductTable.js:30` (`0a0f83ce58`) |
| "Disable reviews for this product" | `ProductStatus.vue:13/301` (`0a0f83ce58`) |
| Settings → Product Reviews | **Not gated** — it holds the switch |

Tests: `tests/codeception/Integration/Services/ReviewSettingsFollowModuleTest.php`, `tests/codeception/Integration/Services/ReviewsMenuVisibilityTest.php`, `tests/js/products-reviews-column-follows-module.test.js`.

---

## Known Issues (recorded, not fixed)

| # | Issue |
|---|---|
| S1 | **Permission mismatch.** The settings route and nav entry require `reviews/manage`, but `GET/POST settings/modules` require `is_super_admin` (`app/Http/Routes/api.php:475/478`). A Manager-role user (has `reviews/manage`) sees the page, the load fails ("Could not load review settings."), and Save never enables |
| S2 | `[fluent_cart_product_reviews]` is unregistered while the module is off, so pages that contain it print the raw shortcode text. The six other review blocks are likewise unregistered, so the editor shows "unsupported block" on pages that carry them — only the rating block got the always-register fix |
| S3 | "Verified buyers only — Only customers who purchased the product." In code `verified_buyers` accepts an order in **any** status (`hasOrderedProduct()`), including failed/cancelled/unpaid; the Verified badge and order-hash grant use successful statuses only |
| S4 | Toggling the switch does not refresh the SPA's `AppConfig` snapshot; module-gated admin screens stay in the old state until a full reload |
| S5 | The save posts every module's settings as loaded at mount — a change saved to another module in another tab meanwhile is overwritten |
| S6 | With the module on, the dashboard keeps prompting for an Order Review page although `Order::reviewUrlForHash()` falls back to the `?fluent-cart=order-review` route when none is set |
| S7 | `reviews_per_page` is clamped only by the Vue input (1–50); `settings/modules` saves whatever is posted |
| S8 | `reviews_enabled` names two different things: the store-wide flag returned by `getReviewSettings()` (from module `active`) and the per-product `other_info.reviews_enabled` |
| S9 | `ProductReviewRenderer::isVisibleFor()` comment calls Enable Product Reviews "the module switch in store settings"; it lives in module settings |
