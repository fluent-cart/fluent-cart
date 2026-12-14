# Review Gutenberg Block: $ARGUMENTS

You are reviewing a FluentCart Gutenberg block against project patterns and conventions. Follow each step carefully.

## Step 1: Locate Block Files

Determine the block name from `$ARGUMENTS`:
- If PascalCase (e.g., `ProductCard`), find files by that name
- If kebab-case (e.g., `product-card`), convert to PascalCase for file lookup
- If a file path, review that specific file and find related block files

Expected file locations:
- **PHP**: `app/Hooks/Handlers/BlockEditors/{PascalCase}BlockEditor.php`
- **JSX**: `resources/admin/BlockEditor/{PascalCase}/{PascalCase}BlockEditor.jsx`
- **Inspector**: `resources/admin/BlockEditor/{PascalCase}/Components/InspectorSettings.jsx`
- **Style**: `resources/admin/BlockEditor/{PascalCase}/style/{kebab-case}-block-editor.scss`
- **Tailwind**: `resources/admin/BlockEditor/{PascalCase}/style/{kebab-case}-block-editor.config.mjs`

Read ALL of these files. If some don't exist, note that in the review.

## Step 2: Read Reference Materials

Read these for comparison:
1. `app/Hooks/Handlers/BlockEditors/BlockEditor.php` — Base class
2. `app/Hooks/Handlers/BlockEditors/ProductCardBlockEditor.php` — Reference block (simple)
3. `resources/admin/BlockEditor/ProductCard/ProductCardBlockEditor.jsx` — Reference JSX
4. `refs/claude/gutenberg/wp-gutenberg-reference.md` — External reference
5. `app/Hooks/actions.php` — Check if block is registered

## Step 3: Run Review Checklist

### A. PHP Registration (8 checks)

| # | Check | Status | Notes |
|---|---|---|---|
| A1 | Extends `BlockEditor` base class | | |
| A2 | Has `protected static string $editorName = '{kebab-case}'` | | |
| A3 | `getScripts()` returns correct source path and dependencies | | |
| A4 | `getStyles()` returns correct SCSS path | | |
| A5 | `localizeData()` uses `$this->getLocalizationKey()` for data key | | |
| A6 | `localizeData()` includes `fluent_cart_block_translation` | | |
| A7 | `render()` method exists and returns HTML string | | |
| A8 | Registered in `app/Hooks/actions.php` | | |

### B. JSX Editor Component (12 checks)

| # | Check | Status | Notes |
|---|---|---|---|
| B1 | Uses `registerBlockType()` with `blockEditorData.slug + '/' + blockEditorData.name` | | |
| B2 | Sets `apiVersion: 3` | | |
| B3 | Uses `useBlockProps()` in edit component | | |
| B4 | Wraps content in `<ErrorBoundary>` | | |
| B5 | Uses `blocktranslate()` for translatable strings | | |
| B6 | `save: () => null` for dynamic blocks | | |
| B7 | Localized data accessed via correct `window.fluent_cart_{snake_case}_data` | | |
| B8 | Category set to `fluent-cart` (or `fluent-cart-buttons` for buttons) | | |
| B9 | Has appropriate `attributes` definition with types and defaults | | |
| B10 | Has `icon` property (from Icons.jsx or inline SVG) | | |
| B11 | No unused imports (check for imported modules not referenced in the component) | | |
| B12 | `useEffect` attribute sync handles both directions (e.g., entering AND leaving parent context sets all related attributes explicitly — no conditional spread that only sets some attributes in one branch) | | |

### C. Inspector Controls (6 checks)

| # | Check | Status | Notes |
|---|---|---|---|
| C1 | Uses `InspectorControls` from `wp.blockEditor` | | |
| C2 | Uses shared components (`EditorPanel`, `CustomSelect`, etc.) where appropriate | | |
| C3 | Settings are functional (setAttributes called on change) | | |
| C4 | Labels use `blocktranslate()` for i18n | | |
| C5 | Default values match PHP attribute defaults | | |
| C6 | Text truncation conditionally appends `'...'` only when text exceeds the limit (no false ellipsis on short content) | | |

### D. Styling & Tailwind Config (11 checks)

| # | Check | Status | Notes |
|---|---|---|---|
| D1 | SCSS file exists at correct path | | |
| D2 | CSS class names follow `fct-{kebab-case}` convention | | |
| D3 | Tailwind config file exists at correct path (`style/{kebab-case}-block-editor.config.mjs`) | | |
| D4 | No hardcoded colors/sizes — uses CSS variables or Tailwind `@apply` | | |
| D5 | Tailwind config safelist has no duplicate entries in `variants` arrays (e.g., `'xl'` listed twice) | | N/A if no safelist |
| D6 | SCSS starts with `@import "tailwindcss/theme.css" theme(reference inline);` then `@config "./{kebab-case}-block-editor.config.mjs";` | | |
| D7 | No `@tailwind` directives, no `@apply … !important` (use `class!`); utilities only via `@import "tailwindcss/utilities.css" source(none);` | | |
| D8 | Tailwind config imports shared extends: `color`, `spacing`, `fontSize`, `borderRadius` from `../../../../styles/tailwind/extends/` | | |
| D9 | Tailwind config has `corePlugins: { preflight: false }` — required to avoid conflicting with WP styles | | |
| D10 | Tailwind config has `darkMode: 'class'` | | |
| D11 | Tailwind config `content` paths match the block's directory (e.g., `'./resources/admin/BlockEditor/{PascalCase}/**/*.*'`) | | |

### E. Build Integration — `vite.config.mjs` (5 checks)

To verify, read `vite.config.mjs` and search the `inputs` array for the block's file paths.

| # | Check | Status | Notes |
|---|---|---|---|
| E1 | JSX entry exists in `inputs` array: `'resources/admin/BlockEditor/{PascalCase}/{PascalCase}BlockEditor.jsx'` | | |
| E2 | SCSS entry exists in `inputs` array: `'resources/admin/BlockEditor/{PascalCase}/style/{kebab-case}-block-editor.scss'` | | |
| E3 | InnerBlocks JSX entry exists (if block has InnerBlocks): `'resources/admin/BlockEditor/{PascalCase}/InnerBlocks/InnerBlocks.jsx'` | | N/A if no InnerBlocks |
| E4 | Entry paths match actual file paths on disk (no typos) | | |
| E5 | No missing imports or unresolved dependencies in JSX files | | |

### F. Render Callback (3 checks)

| # | Check | Status | Notes |
|---|---|---|---|
| F1 | Uses `Arr::get()` for safe attribute access | | |
| F2 | Handles missing/invalid data gracefully (returns empty string or placeholder) | | |
| F3 | No direct database queries (uses Models/Services) | | |

### F1. Product Retrieval & Context (5 checks)

Blocks that display product data must follow the context-first retrieval pattern and properly manage WordPress post data state.

| # | Check | Status | Notes |
|---|---|---|---|
| F1.1 | **Leaf blocks** (non-container): Explicit `product_id` takes priority — checks `product_id` attribute first, falls back to `fluent_cart_get_current_product()` only when no explicit ID is set. This allows theme template users to override which product is displayed. | | N/A if block doesn't use product data |
| F1.2 | **Leaf blocks**: Does NOT use `inside_product_info` / `query_type` attributes to decide product retrieval method in PHP `render()` — those are editor-only concerns. The `product_id`-first pattern makes them unnecessary. | | N/A if block doesn't use product data |
| F1.3 | **Container blocks with product loops** (ShopApp, Carousel, Related Products): Calls `setup_postdata($product->ID)` inside the loop before rendering inner blocks | | N/A if not a container/loop block |
| F1.4 | **Container blocks with product loops**: Calls `wp_reset_postdata()` after the loop to restore global post state | | N/A if not a container/loop block |
| F1.5 | **Single-product containers** (Product Info, Product Image): Calls `setup_postdata($product->ID)` before rendering inner blocks and `wp_reset_postdata()` after — this makes the product accessible to child blocks via `fluent_cart_get_current_product()` through the `get_post()` fallback | | N/A if not a single-product container |

### F2. Security: Input Validation (7 checks)

Block attributes are user-controlled via the editor UI and REST API — treat them as untrusted input.

| # | Check | Status | Notes |
|---|---|---|---|
| F2.1 | All ID attributes use `absint()` (e.g., `$productId = absint(Arr::get($attr, 'product_id', 0))`) | | |
| F2.2 | All enum/option attributes use `in_array($val, [...allowed], true)` with fallback to default | | |
| F2.3 | All numeric attributes have `min()`/`max()` bounds (e.g., `max(1, min(50, absint(...)))`) | | |
| F2.4 | All free-text attributes use `sanitize_text_field()` before output | | |
| F2.5 | Boolean-like attributes (yes/no, show/hide) treated as enums with `in_array()`, not truthy/falsy | | |
| F2.6 | Repeater/array attribute items validated individually | | N/A if no repeaters |
| F2.7 | No raw attribute values interpolated directly into shortcode strings, HTML attributes, or SQL | | |

### F3. Security: Output Escaping (7 checks)

Escaping must be contextual — don't blindly wrap everything in `esc_html()`.

| # | Check | Status | Notes |
|---|---|---|---|
| F3.1 | `get_block_wrapper_attributes()` used for wrapper (handles its own escaping — not double-escaped) | | |
| F3.2 | User-provided text in HTML body uses `esc_html()` (e.g., custom labels, headings) | | |
| F3.3 | User-provided text in HTML attributes uses `esc_attr()` | | |
| F3.4 | URLs use `esc_url()` | | |
| F3.5 | FluentCart renderer/shortcode output not double-escaped (renderers handle their own escaping) | | |
| F3.6 | Trusted WP content (`post_content`, `post_excerpt`) not escaped with `esc_html()` — uses `wpautop()` or `apply_filters('the_content', ...)` instead | | |
| F3.7 | `wp_kses_post()` only used for HTML from untrusted/external sources, not for trusted WP content | | |

### F4. Security: JSX (4 checks)

| # | Check | Status | Notes |
|---|---|---|---|
| F4.1 | Optional chaining (`?.`) used on API response data before rendering (e.g., `response?.product?.post_title`) | | |
| F4.2 | `dangerouslySetInnerHTML` only used for trusted WP content (with comment noting the source) — avoided otherwise | | N/A if not used |
| F4.3 | `setAttributes()` sanitizes values before storing (e.g., IDs coerced to string of digits) | | |
| F4.4 | No raw user input rendered directly in JSX without null/undefined guards | | |

### G. InnerBlocks (if applicable, 4 checks)

| # | Check | Status | Notes |
|---|---|---|---|
| G1 | `skipInnerBlocks()` returns `true` if manually rendering children | | |
| G2 | InnerBlocks registered with correct `parent` array | | |
| G3 | Default template defined for initial block layout | | |
| G4 | Child blocks have `uses_context` if they need parent data | | |

### H. Accessibility & UX (3 checks)

| # | Check | Status | Notes |
|---|---|---|---|
| H1 | Block has descriptive `title` and `description` | | |
| H2 | Editor preview provides meaningful visual feedback | | |
| H3 | Empty state shows helpful message (e.g., "Select a Product") | | |

## Step 4: Output Report

```
## Review: fluent-cart/{kebab-case}

### Summary
- **Total Checks**: X
- **Passed**: X
- **Failed**: X
- **N/A**: X (not applicable for this block type)

### Issues Found

#### Critical (must fix)
- [list critical issues]

#### Warning (should fix)
- [list warnings]

#### Info (nice to have)
- [list suggestions]

### Full Checklist
[paste completed checklist tables from Step 3]

### Recommendations
1. [specific actionable recommendation]
2. [another recommendation]
```

## Important Reminders

- Be specific about issues — include file paths and line numbers
- Compare against existing blocks, not generic WordPress patterns
- FluentCart has its OWN patterns that may differ from standard WP block development
- Don't flag things as issues if they follow the established FluentCart pattern
- Focus on correctness, consistency, and maintainability
- **Shadow support is theme-dependent:** `shadow: true` in block supports is correct, but the shadow UI panel and frontend rendering only work when the active theme provides shadow presets via `theme.json`. Classic themes without shadow presets won't show the shadow control. This is standard WordPress behavior (WP 6.1+), not a block bug. Do NOT flag missing shadow UI or shadow not rendering as issues — instead note it as theme-dependent. If testing shadow, ask the user to activate a block theme (e.g., Twenty Twenty-Four) that includes shadow presets.