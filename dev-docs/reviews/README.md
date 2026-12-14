# Product Reviews — Developer Reference Index

> **Last updated:** 2026-10-01
> **Implementation status:** Shipped in 1.7.0 (squash `31ebe39e9e`, 2026-09-25). Free + Pro (`fluent-cart-pro` `2511d840`). Module-switch gating (`dca5a372b7`…`505ac1de3b`) and JSON-LD controls (`edbd637085`, `2b320b68da`) landed after 1.7.0.
> **Supersedes:** `dev-docs/product-reviews/` (pre-merge planning: idea / PRD / kanban). Those files are **stale**, e.g. they describe reviews stored as WP comments. Use them only for history.

---

## File Map

| File | What it covers |
|---|---|
| [01-architecture.md](01-architecture.md) | Overview, surfaces, the module switch and everything gated on it, key files (core + Pro), layering, request flows, REST route summary, free/Pro boundary |
| [02-database-schema.md](02-database-schema.md) | `fct_product_reviews`, Pro `fct_review_interactions`, review keys in `fct_product_details.other_info`, `ProductReview` model, statuses, migrations |
| [03-data-storage-map.md](03-data-storage-map.md) | Where every piece of review data lives, who writes it, who reads it; derived-not-stored values |
| [04-submission-and-moderation.md](04-submission-and-moderation.md) | All REST routes, the six submission paths, eligibility, validation, rate limiting, auto-approval, edits, replies, status lifecycle, admin moderation + bulk, deletion, rating recalculation |
| [05-storefront-display.md](05-storefront-display.md) | Product-page renderers, 7 review blocks + 16 inner blocks, layout presets, view modes/slider/clamp, `[fluent_cart_product_reviews]` shortcode, card ratings, assets, colour tokens, public reads |
| [06-admin.md](06-admin.md) | Admin Vue screens (list, single, Add Review), menu, permissions, `ReviewFilter`, bulk batching, products-screen controls, shared components |
| [07-customer-portal.md](07-customer-portal.md) | My Reviews (To Be Reviewed / History) and the order review page with its order-hash access model |
| [08-emails.md](08-emails.md) | Three review notifications, events, mailer, send lease, templates, smartcodes, preview |
| [09-configuration.md](09-configuration.md) | Every setting + default + storage key, per-product toggle, full module-switch gating list |
| [10-hooks.md](10-hooks.md) | Every review action/filter, payloads, fire sites, listeners; the hook contract Pro implements; deprecated hooks |
| [11-schema-seo.md](11-schema-seo.md) | Product JSON-LD: `aggregateRating`, `review`, offers, filters, suppression rules |
| [12-pro.md](12-pro.md) | Pro module: boot, `fct_review_interactions`, routes, controllers, services, handlers, assets, degradation |
| [13-edge-cases-and-gaps.md](13-edge-cases-and-gaps.md) | 50 handled edge cases, status of both audit rounds (2026-08-24/25), known gaps G1–G23, roadmap items not built |

---

## Quick Reference

### Key Classes

| Class | Path | Role |
|---|---|---|
| `ReviewModule` | `app/Modules/Reviews/ReviewModule.php` | Module boot, default `active = yes`, admin wiring |
| `ProductReview` | `app/Models/ProductReview.php` | Model for `fct_product_reviews` (reviews **and** replies via `parent_id`) |
| `ProductReviewResource` | `api/Resource/ProductReviewResource.php` | All row writes, bulk actions, `recalculateProductRatings()` |
| `ProductReviewService` | `app/Services/ProductReviewService.php` | Settings, eligibility (`canSubmitReview()`), portal payloads |
| `ProductReviewFrontendController` | `app/Http/Controllers/FrontendControllers/ProductReviewFrontendController.php` | Public + customer REST |
| `ProductReviewController` | `app/Http/Controllers/ProductReviewController.php` | Admin REST (`reviews/manage`) |
| `ProductReviewRenderer` | `app/Services/Renderer/ProductReviewRenderer.php` | Product-page section; `isVisibleFor()` is the one visibility gate |
| `OrderReviewRenderer` | `app/Services/Renderer/OrderReviewRenderer.php` | Order review page (order-hash access) |
| `LayoutPresets` | `app/Services/Reviews/LayoutPresets.php` | Review list presets (contract-linted against `reviewPresets.js`) |
| `ProductSchema` | `app/Services/Schema/ProductSchema.php` | Product JSON-LD incl. ratings/reviews |
| `ReviewsProInit` (Pro) | `fluent-cart-pro/app/Modules/Reviews/ReviewsProInit.php` | Photos, helpful votes, threaded replies |

### Switches

| Level | Where | Effect |
|---|---|---|
| Module | `fluent_cart_modules_settings['reviews']['active']` via `ModuleSettings::isActive('reviews')` (default **on**) | Whole feature; see [09](09-configuration.md) for the gated list |
| Per product | `fct_product_details.other_info.reviews_enabled` | List/form/JSON-LD/REST for that product |
| Pro features | `enable_photo_reviews`, `fluent_cart/review/allow_threaded_replies` | Photos, multiple replies + customer follow-ups |

### Common Pitfalls

- **Reviews are not WP comments.** They live in `fct_product_reviews`; ignore any doc or code comment that says otherwise.
- **Read ratings from the cache, don't recompute.** Aggregates live in `fct_product_details.other_info`, written only by `ProductReviewResource::recalculateProductRatings()`. Any count you show elsewhere must use the same predicates: approved, top-level.
- **Free fires, Pro listens.** Photos, votes and threaded replies only exist through hooks in [10-hooks.md](10-hooks.md). With Pro off, stored media stays on the rows but is not displayed.
- **`submitReview` skips the nonce on purpose** (cached pages outlive it). Don't "fix" it. Other storefront calls still send `X-WP-Nonce` (open gap G1).
- **Route changes need the gate manifests re-pinned** (`tests/smoke/`, `tests/permissions/`).
- **"Bought" means two things.** Verified badge and order-hash access require a successful order; the portal To Be Reviewed list and "verified buyers only" accept any order status. See [07](07-customer-portal.md).

### Open Issues Worth Knowing First

Details and evidence are in [13-edge-cases-and-gaps.md](13-edge-cases-and-gaps.md) and in each file's "Known Issues" section.

| Issue | Where |
|---|---|
| Stale `X-WP-Nonce` on long-cached pages 403s guests (HIGH) | [13](13-edge-cases-and-gaps.md) G1 |
| Review settings page needs `reviews/manage` but its API needs `is_super_admin` | [09](09-configuration.md) S1 |
| Public `per_page` validated `max:50` vs controller cap 100: 51–100 returns 422 | [04](04-submission-and-moderation.md) Known Gaps #1 |
| Card stars + Product Rating block ignore the per-product reviews toggle | [03](03-data-storage-map.md) |
| JSON-LD emits `ratingValue: "0"` when all approved reviews are unrated | [11](11-schema-seo.md) |
| Shortcode stops registering when the module is off, so it shows as raw text | [09](09-configuration.md) S2 |
| Deleting a product leaves its reviews behind | [13](13-edge-cases-and-gaps.md) G9 |
| Pro listens on `fluent_cart/customer_profile/review_form`, which core never fires | [10](10-hooks.md) |
| Gate: smoke phase 18 PUBLIC-EXEMPT count pin (19 vs 20) and public review GETs 404 on a draft fixture product | [13](13-edge-cases-and-gaps.md) G15/G16 |
