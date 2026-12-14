# FluentCart renderer, gating, and styling contracts

Concrete references verified against local source on 2026-10-07. Paths below are relative to FluentCart core unless prefixed by a sibling addon. Reopen the relevant symbols before implementation; counts, gates, and option shapes can change.

## Reuse the source rendering path

- `app/Services/Renderer/ProductReviewRenderer.php`: shared review section, summary, form, and CTA rendering. Trace the current Gutenberg callback for the method and option shape; do not assume every component calls `render()`.
- `app/Services/Renderer/ReviewListRenderer.php` and `ReviewThreadMarkup.php`: composed review-list rendering and shared thread markup. Review-list children need the current review as well as product context; arbitrary nested builder content cannot simply be inserted into a renderer-owned/AJAX-refreshed list.
- `app/Services/Renderer/ProductCardRender.php::renderStarRatingBlock()`: explicit product-rating output. It calls `ProductReviewService::ratingMeetsThresholds()` and reads `average_rating`/`review_count` from the product's `detail.other_info`. Do not substitute the reviews-section visibility rule. Inserting a review record alone does not prove these cached summary values have updated.
- `app/Services/Reviews/LayoutPresets.php`: `all()` supplies preset definitions and Pro flags; `builderSettings()` supplies builder mappings, while `row()`/`section()` describe composed blocks. Read these instead of recreating preset defaults.
- `app/Modules/Templating/AssetLoader.php`: reuse appropriate loaders and existing initialization. Trace frontend selectors and `data-*` contracts before changing markup. A Write a Review trigger and its form must target the same rendered instance.

If a shared core change is necessary within the requested feature, follow core's rules and verify affected callers. The mere need for a core edit does not require another approval; ask only when the required behavior or scope is genuinely unresolved.

## Map free/Pro behavior at both layers

Read `\FluentCart\App\App::isProActive()` plus the actual core capability/settings path, not just a builder's UI flag. Relevant current examples:

- Presets: `LayoutPresets::all()` carries each preset's `pro` flag. Elementor `Support/ReviewLayoutPresets.php::exists()` and Divi `app/Support/ProductReviewLayouts.php` provide adapters that reject unavailable presets. Do not hardcode a layout count or free-layout allowlist.
- View modes: `app/Services/ProductReviewService.php::resolveViewMode()` normalizes unsupported/unavailable choices to core's fallback.
- Attachment styles: `ProductReviewService::isPhotoStylingAllowed()` governs special photo styling. Inspect the caller for which options it protects; ordinary photo size/count settings do not automatically become Pro.
- Helpful votes: trace core/Pro availability and the store's `enable_helpful_votes` setting. Existing `ProductReviewSupport::helpfulVotesActive()` in Divi is a useful mapping reference, not an independent authority for the rule.

Record gate provenance per matrix row. Verify the picker/control when Pro is on and off, store-level disabling where relevant, server rendering of saved Pro-only values with Pro off, and restoration of allowed settings. Use authorized isolated fixtures for changing activation/settings; do not alter a shared store merely to manufacture a test state.

## CSS and preview markup

- Confirm selectors against rendered output. The review CTA currently uses `.fct-review-cta-btn`; a control targeting `.fct-write-review-btn` silently styles nothing.
- Scope every selector branch to the instance. `SCOPE .a, .b` leaks `.b`; `SCOPE .a, SCOPE .b` is scoped correctly. Where a builder prefixes a scope only once, use its supported selector array or `SCOPE :is(.a, .b)` / `SCOPE :where(.a, .b)` as appropriate. `:where()` has zero argument specificity, so choose it deliberately and inspect generated CSS.
- Core `resources/public/single-product/reviews.scss` includes ancestor-qualified rules, CSS custom properties, and some `!important` declarations, including pagination. Prefer the existing scoped custom-property/design APIs when they control the desired style; otherwise inspect computed styles, specificity, and source order. Follow the target's CSS rules instead of copying blanket `!important` overrides.
- For JS-rendered previews, preserve core's structure: `.fct-star-half` wraps two layers, `.fct-star-half-empty` and `.fct-star-half-fill`, each containing the star SVG. A single half-star span is not equivalent. Reuse the current server render or the addon's shared star helper. Check both filled/empty color controls.
- Keep repeated design metadata in a shared catalog where practical. For Divi, cross-check `DESIGN_PARTS`, registered attributes/groups, canvas styles, PHP style attributes, and `module.json`; a CSS rule alone does not make the design panel available.

## Boundary cases to carry into browser verification

Use fixtures that core actually renders and derive expected outcomes from its current rules:

- Ratings: 4.0 gives four full stars, no half star, and one empty star; 4.5 gives four full and one half star. Check values immediately below/at a half-star boundary and visibility threshold, plus zero reviews.
- Filtering/visibility: minimum-rating boundaries, explicit off/zero values, no matching reviews, and inherited versus explicitly selected product.
- Gates: Pro enabled/disabled, saved gated presets/view modes, and votes disabled by store settings. Match core fallback behavior instead of requiring all unavailable values to produce empty output.
- Styling: distinctive gap/color/border values, both star layers, filter/sort/pagination controls, and two differently styled instances on one page.
- Composition: change layout, pagination/filter state, or selected product and confirm the enabled parts, scoped styles, and CTA/form relationship survive re-rendering. Include desktop and a narrow viewport such as 390px.
