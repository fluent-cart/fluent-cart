# Repository and builder discovery

This file is the quick map. For how each addon is put together — naming, registration checklist, render flow, shared code, JS/CSS pipeline, i18n, tests — see `builders/gutenberg.md`, `builders/elementor.md`, `builders/divi.md`, `builders/bricks.md`.

Paths below are discovery hints relative to the FluentCart core root. Verify them against the current checkout and active WordPress installation. Prefer live sibling source over copied `refs/` trees. Read the target addon's applicable instructions before editing it; these hints do not replace them.

On this workstation the plugin root is `/Volumes/projects/wordpress/wp-content/plugins/` and WordPress root is `/Volumes/projects/wordpress`. The earlier port workflow used `http://wordpress.test`; verify the actual `home`/`siteurl` and current installation before browser work. Each addon has its own repository and text domain. A worktree elsewhere is not automatically the plugin copy loaded by WordPress.

## Gutenberg source

- Editor blocks and controls: `resources/admin/BlockEditor/`.
- PHP registration, attributes, supports, and callbacks: `app/Hooks/Handlers/BlockEditors/`.
- Shared rendering and frontend behavior: `app/Services/Renderer/`, `app/Hooks/Handlers/ShortCodes/`, `app/Modules/Templating/AssetLoader.php`, and the corresponding `resources/public/` files.
- Trace imports and calls to find additional services, shared styles, and pro-only behavior. Attribute definitions alone are not the full specification.

## Elementor

- Candidate addon: `../fluent-cart-elementor-blocks/`.
- Integration and widgets: `app/Modules/Integrations/Elementor/`, including `Widgets/ThemeBuilder/`, `Controls/`, and `Support/` where applicable.
- Editor scripts/styles: `resources/elementor/` and `resources/css/`; confirm current Vite entry points and manifest handling.
- Local workflows: `.claude/commands/scaffold-widget.md`, `review-widget.md`, and `test-widget.md`.
- Inspect how the relevant widget registers content/style sections, responsive and group controls, conditional controls, instance selectors, preview handlers, and Theme Builder product context. Confirm required Elementor/Pro availability from current registration rather than assuming it from a folder name.
- Review examples: `Widgets/ThemeBuilder/ProductReviewListWidget.php::FIELD_BLOCKS` maps a row-field repeater to core block names; `Widgets/ReviewStyleControls.php` shares style controls; `Support/ReviewLayoutPresets.php` adapts core presets and gates. Elementor CSS uses `{{WRAPPER}}`; confirm controls through the actual editor preview iframe.
- Editor URL: `/wp-admin/post.php?post=<id>&action=elementor`; the canvas is the `#elementor-preview-iframe` frame and widgets re-render through PHP `render()`. Elementor must be active on the test install.

## Divi

- Candidate addon: `../fluent-cart-divi-modules/`.
- Read `.claude/skills/divi5-module-development.md` before module code changes when targeting this Divi 5 addon. Verify the installed Divi generation; do not mix Divi 4 APIs into Divi 5 modules.
- PHP modules, metadata, defaults: `app/Modules/{ModuleName}/`; registration: `app/DiviIntegration.php`.
- Current editor implementations include `resources/js/{module-slug}/` with metadata, config, edit renderers, and sidebar code, plus shared helpers. Follow current neighbors over older single-file scaffolds.
- Local workflows: `.claude/commands/scaffold-module.md`, `review-module.md`, and `browser-test.md`.
- Trace saved attribute paths through metadata, defaults, sidebar controls, editor rendering, PHP output, and generated styles. Follow the addon's established React, iframe, and sidebar conventions.
- Review examples: `app/Support/ProductReviewFields.php` is the content-field catalog; `resources/js/product-review-summary/config.js` declares `DESIGN_PARTS`; `metadata.js` uses `designAttributes()` and `designGroups()`. Keep this catalog aligned with the canvas style renderer, PHP style attributes, and `module.json`; generating CSS without registering editor groups leaves invisible controls. Reuse `app/Support/EditorStrings.php` and `resources/js/common/review-stars.js` where applicable.

## Bricks

- Candidate addon: `../fluent-cart-bricks-blocks/`.
- Integration and elements: `app/Modules/Integrations/Bricks/BricksIntegration.php` and `Elements/`.
- Also inspect core `app/Modules/Templating/Bricks/` for existing registrations and reusable context helpers; avoid registering a second copy of a core element.
- Local workflows: `.claude/commands/scaffold-element.md`, `review-element.md`, and `test-element.md`.
- Follow current `Bricks\Element` patterns for control groups, controls, conditions, responsive values, CSS generation, root attributes, rendering, and asset loading. Map content/style controls to the actual target DOM and verify re-render behavior with current builder APIs.
- The installed builder API is in `../../themes/bricks/includes/elements/`: inspect `base.php` and a working built-in for each unfamiliar control type/value shape. Addon reference: `Elements/ProductCardElement.php` and shared badge traits. Registration is managed in `BricksIntegration.php`; control CSS selectors are relative to the element root. Confirm scoping in generated CSS rather than assuming Elementor-style placeholders apply.
- Editor URL: `<page-url>?bricks=run` (`BRICKS_BUILDER_PARAM` is defined in `../../themes/bricks/functions.php`); the canvas is an iframe, so locate the frame before querying. Existing FluentCart elements render the canvas through PHP `render()` (none define a `render_builder()` Vue template).

## Control-type equivalents

Starting points for mapping, not guarantees. Confirm each target type exists in the installed builder (a built-in element using it is the best proof) and copy its stored value shape from a real saved instance.

| Purpose | Gutenberg | Elementor | Divi 5 | Bricks |
|---|---|---|---|---|
| On/off | `ToggleControl` | `SWITCHER` | `divi/toggle` (catalog `TOGGLE`) | `checkbox` |
| Choice | `SelectControl` | `SELECT` | `divi/select` | `select` |
| Number/range | `RangeControl` | `NUMBER` / `SLIDER` | `divi/range` | `number` |
| Text | `TextControl` | `TEXT` | `divi/text` | `text` |
| Colour | color palette / supports | `COLOR` | `divi/color-picker` or font colour | `color` |
| Typography | typography supports | `Group_Control_Typography` | `divi/font` | `typography` |
| Border/radius | border supports | `Group_Control_Border` + `DIMENSIONS` | `divi/border` | `border` |
| Shadow | shadow supports | `Group_Control_Box_Shadow` | `divi/box-shadow` | `box-shadow` |
| Padding/margin | spacing supports | `DIMENSIONS` | `divi/spacing` | `spacing` |
| Background | color/background supports | `Group_Control_Background` | `divi/background` | `color` / `background` |
| Gap | `blockGap` | `SLIDER` on `gap` | `divi/layout` (`columnGap`) | `number` on `gap` |
| Ordered/repeated parts | inner blocks | `REPEATER` (see `FIELD_BLOCKS`) | toggles / fixed orderings | `repeater` |
| Layout preset picker | preset UI | `Controls/ReviewLayoutPresetControl.php` | `resources/js/common/product-review-layout-picker.js` | none yet; design one over core `LayoutPresets` |

## Other builders

Discover the requested addon's instructions, supported builder version, nearest implemented component, registration, control/storage APIs, rendering, assets, and browser workflow. Extend the same parity matrix; do not force another builder's class structure onto it.

## Product Reviews example

Discover the current family rather than hardcoding a fixed block count. Likely source entry points include `ProductReviews`, `ProductReviewList` and its inner blocks, `ProductReviewSummary`, `ProductReviewSummaryGroup`, `ProductReviewForm`, and `WriteAReviewButton` under `resources/admin/BlockEditor/`.

Existing addon references include Elementor's review widgets, `ReviewStyleControls.php`, review traits/support helpers, and Divi's review modules plus `app/Support/ProductReview*` helpers. Verify actual paths and behavior before reuse.

Trace the current source for container/child product context, layouts and presets, list/grid/slider modes, visibility switches, content truncation, minimum rating, sorting/filtering/pagination, summaries, forms, review buttons, votes, photos, and gated features. Include only capabilities present in the requested source; this list is a discovery aid, not permission to add features.
