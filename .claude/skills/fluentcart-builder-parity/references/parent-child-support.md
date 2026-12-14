# Parent/child support and sidebar adaptation

Checked against local source and official documentation on 2026-10-07. Installed source versions were Elementor 4.3.2, Bricks 2.1.4, and Divi 5.0.0-public-beta.2.2. These are source inspections, not a claim that the corresponding editors were browser-tested or active. Recheck versions and the specific component when using this skill.

## Capability findings

| Builder | Does the platform have editable nesting? | Current FluentCart implementation inspected | Porting decision |
|---|---|---|---|
| Gutenberg | Yes: `InnerBlocks`, allowed child types, templates, and block context. | Product Reviews is a container; the review item also has editable inner blocks. Summary, button, list, and review parts participate in a hierarchy. | Inventory actual parent/child relations and context, including children nested through layout blocks. |
| Bricks | Yes: documented custom nestable-element API. Local `Bricks\\Element` exposes `nestable`, child templates, and child rendering. | Existing addon elements inspected do not opt into `nestable`; badge traits use sidebar visibility/style controls. No review element was found in the inspected addon directory. | For a new parent element, assess native nestable children first. A flat existing element can use the sidebar adaptation. Do not label Bricks incapable of nesting. |
| Elementor | Yes: containers and widgets designed for nested elements. Local source includes `Widget_Nested_Base` and editor-side nested infrastructure. Ordinary widgets do not become nested merely by rendering child HTML. | `ProductReviewsWidget` extends ordinary `Widget_Base` and renders a combined section, with separate related widgets and sidebar controls rather than an editable review-child tree. | Keep sidebar controls for the existing flat widget. For a new nested widget, verify the installed API, editor integration, and supported compatibility range before choosing nesting. Platform support alone does not establish a stable custom-addon contract. |
| Divi 5 | Yes: parent/child modules and documented nested-element controls/rendering. The installed native Accordion declares child types and allows nested elements. | The addon Product Reviews module renders its combined review output and exposes child-part toggles through `ProductReviewFields`; its editor does not render an editable tree of review children. | Keep the sidebar adaptation for the existing combined module. New nested modules must wire metadata, editor children, saved data, and PHP child output using the supported Divi version. |

None of these three builders should be recorded as universally lacking nesting. The relevant distinction is **supported for this target component/version** versus **not implemented or unavailable for this component**. Divi 4 is a separate target and was not inspected; do not apply the Divi 5 finding to it.

## Evidence to recheck

Paths are relative to core unless stated otherwise. Locate symbols again if code moves.

- Gutenberg: `resources/admin/BlockEditor/ProductReviews/ProductReviewsBlockEditor.jsx` (`InnerBlocks`, `ALLOWED_BLOCKS`, templates); `ProductReviewList/InnerBlocks/ReviewItemBlock.jsx` (`useInnerBlocksProps`); matching PHP context providers and renderers.
- Bricks: `../../themes/bricks/includes/elements/base.php` (`$nestable`, `get_nestable_children()`); `accordion-nested.php` (`Frontend::render_children()`). Addon: `../fluent-cart-bricks-blocks/app/Modules/Integrations/Bricks/Elements/Traits/SoldOutBadgeTrait.php`. Its comment about no InnerBlocks equivalent describes the current addon approach, not the full builder API.
- Elementor: `../elementor/modules/nested-elements/base/widget-nested-base.php`; addon `../fluent-cart-elementor-blocks/app/Modules/Integrations/Elementor/Widgets/ThemeBuilder/ProductReviewsWidget.php` and `Traits/ReviewWidgetTrait.php`.
- Divi: `../../themes/Divi/includes/builder-5/visual-builder/packages/module-library/src/components/accordion/module.json`; addon `../fluent-cart-divi-modules/app/Modules/ProductReviews/`, `resources/js/product-reviews/EditRenderer.jsx`, and `app/Support/ProductReviewFields.php`. An empty `childrenName` array alone does not prove nesting is unavailable: inspect actual metadata options and editor/PHP child rendering together.

Official references:

- [Bricks custom nestable elements API](https://academy.bricksbuilder.io/developer/elements/nestable-elements/) documents enabling nesting, default child elements, and rendering children.
- [Elementor widget data structure](https://developers.elementor.com/docs/data-structure/widget-element.html) distinguishes ordinary and nested widgets; [its nested-elements source documentation](https://github.com/elementor/elementor/blob/main/docs/modules/nested-elements/index.md) describes both PHP and editor infrastructure. Verify against the installed release, not only the moving `main` branch.
- [Divi 5 adding an Elements group](https://dev.elegantthemes.com/docs/tutorials/module/intermediate/extending-module-settings/adding-elements-group/) documents child restrictions and editor child rendering. Confirm that the installed version includes the APIs being used.

## Divi 5 child modules in this addon: known requirements

A July 2026 spike in `fluent-cart-divi-modules` (test modules `ProductInfoTest` / `ProductInfoTestItem`, never merged) proved third-party parent/child modules work on Divi 5.0.0-public-beta.2.2. If you build real Divi children, these were the non-obvious requirements:

- Parent metadata: `childrenName: ['<child-slug>']`, `childModuleName`, `childModuleTitle`, `allowAllElements: false`. Child metadata: `category: 'child-module'` (hides it from the global picker) and `parentsName: ['<parent-slug>']`, also passed in the `registerModule` config.
- Register the **child before the parent** in JS, or the parent's scoped insert picker can't resolve the child's title.
- The parent's canvas renderer receives `props.childrenIds` and renders `window.divi.module.ChildModulesContainer` with `{ ids: childrenIds, isLooped, loopIndex }`.
- On the front end, WordPress renders inner blocks **before** the parent; the parent's `render_callback` receives the children's HTML. Any product context the children read must therefore be set up before rendering starts (e.g. at `render_block_data`), not inside the parent's callback.
- Each child still needs the addon's DOM-injected sidebar panel; Divi did not auto-discover third-party child settings in that version.

## Map children to parent sidebar settings

This fallback is authorized where the target component cannot provide equivalent editable children, and for continued parity work on the existing flat addon components. Record the reason in the matrix.

| Gutenberg child capability | Parent sidebar equivalent |
|---|---|
| Add/remove a single optional child, such as avatar, date, badge, or summary | A clearly labeled visibility toggle for that child. |
| Child text, label, selected data, or numeric options | Matching text, select, search, or number fields grouped under that child's name. |
| Child variation or presentation mode | A dropdown, radio group, or preset picker with the same supported choices. |
| Child-specific colors, typography, dimensions, spacing, border, and states | A design section scoped to that child's DOM selector, including supported responsive overrides. |
| Reorder a fixed set of parts | A supported order control, sortable list, or layout selection that preserves the required arrangements. A fixed dropdown is not arbitrary reordering. |
| Repeat or duplicate children | A repeater with per-item values and styles when the source requires repetition. One visibility toggle is insufficient. |
| Inherit the parent's selected product or current review | One authoritative parent context passed into each enabled part; do not let a hidden stale child selection override it. |
| Arbitrary nested layouts or unrelated inserted blocks | Use native nesting when supported. If a flat adapter cannot reproduce it, record the limitation explicitly rather than claiming full structural parity. |

Keep content and design groups recognizable by child name. Hide or disable dependent settings when their child is off, preserving saved values for re-enabling it. Use the source default presence/visibility, preserve false/zero/empty values, and keep mappings consistent between editor preview and frontend. Avoid adding controls for source capabilities that do not exist.

## Verify the chosen composition model

For native children, first verify that the target API can express the required allowed-child and parent-context rules, not merely insert arbitrary nested elements. Default child templates are not proof that other children are prohibited. For a core-rendered/AJAX-refreshed review list, trace how the parent collects field settings and preserves them across refreshes; use the sidebar mapping if generic nested content cannot survive that lifecycle. Test insertion, allowed parent/child relationships, reorder/remove/duplicate where supported, parent context inheritance, save/reload, and frontend rendering. Confirm child settings and styles remain independent.

For sidebar adaptations, toggle each part off/on, change its content and design controls, test supported ordering/repetition, save/reload, and compare editor/frontend output. Check that hidden parts do not keep blank wrappers, spacing, or active interactions unless the source intentionally does so. Confirm parent product changes reach every enabled part and repeated instances remain isolated.

Record **visual/behavioral parity** and **editing-structure differences** separately. Sidebar adaptation can preserve the requested design and behavior without offering Gutenberg's arbitrary block composition; state that difference at handoff.
