---
name: fluentcart-builder-parity
description: Port completed FluentCart Gutenberg blocks to Elementor, Divi, Bricks, or another requested builder addon, matching content controls, design controls, and behavior using each builder's conventions, then verify parity in the editor and frontend browser. Use for new builder implementations or syncing existing builder blocks with Gutenberg.
---

# Builder Block Parity

Use the completed Gutenberg implementation as the feature contract. Implement and browser-test each requested builder sequentially, using that addon's own setup, rules, registration, coding structure, and control APIs. Existing completed addons are supporting references. This workflow also applies to later Gutenberg changes that must reach existing addons.

## Establish scope and source

- Identify the feature/block family, Gutenberg source, requested target builders, and their order from the request and workspace. If only Bricks is requested, implement only Bricks; Elementor and Divi remain references. If the user requests all addons, discover the relevant installed addon repositories and state the working order.
- Check repository status before editing and preserve existing work. Locate the active source and installed versions; do not assume a `refs/` snapshot, old plan, or documented widget count reflects current code.
- Treat Gutenberg completion as a prerequisite, not an automatic reason to rewrite it. Inspect registrations, attributes, inspector panels, block supports, nested blocks, PHP rendering, shared CSS/JS, and the relevant existing checks. If a missing or contradictory behavior affects the port, explain the concrete ambiguity and resolve it before copying it into every builder. Do independent work while awaiting a necessary answer.
- Read applicable `AGENTS.md`, then relevant `CLAUDE.md` and `.claude` guidance in each repository. In FluentCart core, follow the loading adapter: `.claude/settings.json`, `coding-rules/rules.md`, and only the rule files for code being changed. Load build/test guidance when using those workflows. Never preload all builders' instructions.
- Use [references/builder-map.md](references/builder-map.md) to locate the target implementation and local scaffold, review, and browser workflows. Read only the selected builder's documents.
- Before writing code, read the anatomy file for the source and the target in `references/builders/`: [gutenberg.md](references/builders/gutenberg.md) plus [elementor.md](references/builders/elementor.md), [divi.md](references/builders/divi.md) or [bricks.md](references/builders/bricks.md). Each covers naming/slug rules, the registration checklist (every place a new element must be wired), front-end and editor render flow, shared code to reuse, how JS is built and loaded, how CSS is generated, scoped and loaded, i18n, and tests. Local command documents are procedural instructions, not executable slash commands; use available tools to carry out their intent.
- When the source has parent/child blocks, read [references/parent-child-support.md](references/parent-child-support.md). Record separately whether the builder supports nesting, whether its supported custom-component API supports it, and whether this addon actually implements it. Do not infer lack of builder support from a flat addon component.
- For renderer adapters, review/rating features, Pro gates, or shared markup/style work, read [references/fluentcart-contracts.md](references/fluentcart-contracts.md). It contains concrete source locations and pitfalls, not a frozen feature specification.

## Define parity before implementing

Build a compact working matrix in the task's established tracking location, or in the working plan when none exists. Keep it updated through implementation and verification:

| Block / capability | Gutenberg evidence | Target control / render mapping | Expected result | Browser evidence / status |
|---|---|---|---|---|

Include the entire requested family, including child/inner blocks, standalone variants, and layout presets. Do not reduce a family to its parent wrapper. Inventory:

- Content: labels, defaults, value types, ranges, units, option sets, conditional visibility, explicit false/zero/empty values, product selection and inherited context, feature/pro gates, and interactions.
- Design: block supports as well as inspector controls; typography, colors, backgrounds, borders, radii, shadows, spacing, alignment, dimensions, layout, component-specific styles, responsive overrides, and hover/focus states wherever the source offers them.
- Composition: nesting, child ordering, repeaters, preset changes, per-child styling, and independent standalone use where supported by Gutenberg.
- Runtime: setting serialization, frontend rendering, asset dependencies, editor preview/re-rendering, empty/loading/error states, and relevant permission or user-role behavior.

Every source capability needs a target mapping and an observable expected result. Builder-native controls may fulfill a row when their scope and behavior match; do not duplicate an equivalent native control. A differently named control or panel is acceptable. A lost capability, changed default, or different visual result is a parity gap.

Use existing Elementor/Divi/Bricks implementations to identify proven adapters and tests, while resolving discrepancies against the completed Gutenberg contract and the user's explicit instructions. Do not silently copy another addon's omissions. Record intentional differences with reasons.

Resolve differences between existing ports from the source contract and target capabilities. Panel naming, storage formats, and equivalent native controls are routine implementation decisions; disagreement between ports alone is not a reason to ask the user. Agreement between ports does not override Gutenberg/core. When a persistent matrix is useful, use [references/parity-matrix.md](references/parity-matrix.md); share significant findings without treating the matrix as an approval gate.

For parent/child composition, prefer native editable children when the target's supported API and feature architecture can preserve the source behavior. Where this is unavailable, use the user's authorized fallback: represent child components through the parent's sidebar settings, including visibility toggles, dropdowns, content fields, ordering/repeaters when needed, and per-child design sections. Preserve existing flat addon storage when extending those components; do not turn a routine parity update into an unrequested nesting migration. This sidebar adaptation needs no repeated approval. Explicitly document any remaining loss of arbitrary nesting, duplication, or ordering; toggles alone do not reproduce those capabilities. Obtain a decision only for an additional material loss of requested behavior that the fallback cannot preserve.

## Implement one target builder at a time

Before implementation, map free/Pro and store-setting behavior from core into the matrix. Trace both the control's availability and the server-side enforcement, including previously saved Pro values when Pro becomes inactive. Never maintain a separate hardcoded list of Pro presets in an addon.

1. Inspect a current neighboring element/widget/module in the target addon, its registration and assets, and the installed builder API. Check whether core or the addon already provides the feature before creating a duplicate. For an unfamiliar API, consult the installed implementation or current official builder documentation rather than inventing methods.
2. Implement through native builder controls and the addon's existing helpers. Preserve naming, namespaces, file layout, translations, saved identifiers, responsive storage, selector scoping, and lifecycle conventions. Map values explicitly where Gutenberg and the builder serialize them differently.
3. Reuse FluentCart services, renderers, shortcodes, and asset loaders when they support the contract. Keep business logic out of builder adapters. Preserve FluentCart schema, API, hook, permission, and PHP compatibility expectations; do not introduce WooCommerce assumptions. Add shared core support only when needed for the requested feature and cover its affected callers.
4. Wire registration, editor controls, PHP attributes, preview data, frontend rendering, selectors, and asset initialization together. An editor control is unfinished until its value persists and affects the intended output. Preserve explicit disabled values and isolate styles and runtime state per instance.
5. Follow the target's build instructions for changed assets and run its required checks. Use core's testing skill/gate when core code changes. Add focused behavior regressions for meaningful mapping, persistence, context, or interaction risks; avoid tests that merely mirror source text. Check generated manifests and development-mode changes before handoff.
6. Execute [references/browser-verification.md](references/browser-verification.md). Fix discovered defects and rerun the affected checks. Run the target's applicable review workflow.
7. Mark this builder complete only when all requested matrix rows are implemented or explicitly agreed differences, required checks pass, and browser verification passes. Continue automatically to the next requested builder without asking for repeated approval. If verification is blocked, keep that builder incomplete and report the exact prerequisite; do not silently advance as though it passed.

Resume an interrupted request from its matrix and repository state. Do not rebuild completed targets or discard user edits.

## Handoff

Report completed blocks and builders, relevant implementation locations, controls/design coverage, checks run, and links to browser evidence. State any remaining gaps or blockers plainly. Distinguish implementation complete from browser verified; static checks and screenshots of unopened controls are not browser parity evidence.

Example invocation: “Use $fluentcart-builder-parity to add the Product Reviews block family to Bricks. Gutenberg, Elementor, and Divi are already done. Match the content and design controls, then test the Bricks editor and frontend in the browser.”
