# Scaffold Gutenberg Block: $ARGUMENTS

You are creating a new Gutenberg block for the FluentCart WordPress plugin. Follow each step carefully.

## Step 1: Read Reference Materials

Before generating any code, read these files to understand the patterns:

1. **Base class**: `app/Hooks/Handlers/BlockEditors/BlockEditor.php`
2. **Reference block (simple)**: `app/Hooks/Handlers/BlockEditors/ProductCardBlockEditor.php` + `resources/admin/BlockEditor/ProductCard/ProductCardBlockEditor.jsx`
3. **Reference block (with InnerBlocks)**: `app/Hooks/Handlers/BlockEditors/ShopApp/ShopAppBlockEditor.php` + `resources/admin/BlockEditor/ShopApp/ShopAppBlockEditor.jsx`
4. **Shared components**: List files in `resources/admin/BlockEditor/Components/`
5. **Icons**: `resources/admin/BlockEditor/Icons.jsx`
6. **External reference**: `refs/claude/gutenberg/wp-gutenberg-reference.md`
7. **CLAUDE.md**: Read the project's CLAUDE.md for conventions
8. **Block registration**: `app/Hooks/actions.php` (lines 49-94)
9. **Vite config**: `vite.config.mjs` (check existing block entries for format)

## Step 2: Clarify Requirements

Ask the user about the block's purpose if not clear from the name `$ARGUMENTS`:

- What data does this block display? (products, orders, custom data, static content)
- Should it use **ServerSidePreview** (iframe preview) or **inline JSX preview** in the editor?
- Does it need **InnerBlocks** support? (container block with child blocks)
- What inspector panel settings does it need? (dropdowns, color pickers, toggles, product pickers)
- What category? (`fluent-cart` or `fluent-cart-buttons`)
- Does it need a PHP render callback that queries data, or is it simple HTML output?
- Any specific dependencies? (Swiper, external libraries)

## Step 3: Determine Naming

Convert `$ARGUMENTS` to the required formats:

| Format | Example (`$ARGUMENTS` = `ProductTabs`) |
|---|---|
| PascalCase (class name) | `ProductTabsBlockEditor` |
| kebab-case (slug) | `product-tabs` |
| Full block name | `fluent-cart/product-tabs` |
| PHP property | `$editorName = 'product-tabs'` |
| Directory | `resources/admin/BlockEditor/ProductTabs/` |
| Script source | `admin/BlockEditor/ProductTabs/ProductTabsBlockEditor.jsx` |
| Style source | `admin/BlockEditor/ProductTabs/style/product-tabs-block-editor.scss` |

## Step 4: Generate Files

### 4a. PHP Registration File

Create `app/Hooks/Handlers/BlockEditors/{PascalCase}BlockEditor.php`:

```php
<?php

namespace FluentCart\App\Hooks\Handlers\BlockEditors;

use FluentCart\App\Services\Translations\TransStrings;
use FluentCart\App\Vite;
use FluentCart\Framework\Support\Arr;

class {PascalCase}BlockEditor extends BlockEditor
{
    protected static string $editorName = '{kebab-case}';

    public function getScripts(): array
    {
        return [
            [
                'source'       => 'admin/BlockEditor/{PascalCase}/{PascalCase}BlockEditor.jsx',
                'dependencies' => ['wp-blocks', 'wp-components']
            ]
        ];
    }

    protected function getStyles(): array
    {
        return ['admin/BlockEditor/{PascalCase}/style/{kebab-case}-block-editor.scss'];
    }

    protected function localizeData(): array
    {
        return [
            $this->getLocalizationKey() => [
                'slug'        => $this->slugPrefix,
                'name'        => static::getEditorName(),
                'title'       => __('{Human Title}', 'fluent-cart'),
                'description' => __('{Block description}', 'fluent-cart'),
            ],
            'fluent_cart_block_translation' => TransStrings::blockStrings(),
        ];
    }

    public function render(array $shortCodeAttribute, $block = null): string
    {
        // 1. Validate enum/option attributes against explicit whitelists
        // $layout = Arr::get($shortCodeAttribute, 'layout', 'grid');
        // if (!in_array($layout, ['grid', 'list'], true)) {
        //     $layout = 'grid';
        // }

        // 2. Validate numeric attributes with bounds
        // $limit = max(1, min(50, absint(Arr::get($shortCodeAttribute, 'limit', 10))));

        // 3. Get product — explicit product_id takes priority, then current context
        $productId = absint(Arr::get($shortCodeAttribute, 'product_id', 0));
        if ($productId) {
            $product = Product::query()->with(['detail', 'variants'])->find($productId);
        } else {
            $product = fluent_cart_get_current_product();
        }

        if (!$product) {
            return '';
        }

        // 4. Query data and return HTML
        // Use get_block_wrapper_attributes() for the wrapper — it handles escaping internally
        $wrapper_attributes = get_block_wrapper_attributes([
            'class' => 'fct-{kebab-case}',
        ]);

        return sprintf('<div %s><!-- Block output --></div>', $wrapper_attributes);
    }
}
```

**Key rules:**
- Always extend `BlockEditor`
- `$editorName` must be kebab-case
- `getScripts()` returns array of arrays with `source` and `dependencies`
- `getStyles()` returns array of style file paths
- `localizeData()` key is `$this->getLocalizationKey()` — auto-generates from slug
- `render()` returns HTML string, receives `$shortCodeAttribute` array
- Add `use` imports only for classes you actually use
- If using InnerBlocks, override `skipInnerBlocks()` to return `true` and handle inner block rendering manually
- **Never trust block attributes** — they are user-modifiable via the editor and REST API; always validate in `render()`

**Product retrieval pattern:**

Explicit `product_id` takes **priority** over context. This allows users building theme templates to override which product is displayed, even when the block is inside a product context. Fall back to `fluent_cart_get_current_product()` only when no explicit `product_id` is set.

```php
// GOOD — explicit product_id first, context fallback
$productId = absint(Arr::get($shortCodeAttribute, 'product_id', 0));
if ($productId) {
    $product = Product::query()->with(['detail', 'variants'])->find($productId);
} else {
    $product = fluent_cart_get_current_product();
}

// BAD — context-first (ignores user's explicit product choice in theme templates)
$product = fluent_cart_get_current_product();
if (!$product) {
    $productId = absint(Arr::get($shortCodeAttribute, 'product_id', 0));
    $product = $productId ? Product::query()->with(['detail', 'variants'])->find($productId) : null;
}

// BAD — checking inside_product_info/query_type attributes to decide
if ($insideProductInfo === 'yes' || $queryType === 'default') {
    $product = fluent_cart_get_current_product();
} else {
    $productId = absint(Arr::get($shortCodeAttribute, 'product_id', 0));
    $product = $productId ? Product::query()->with(['detail', 'variants'])->find($productId) : null;
}
```

**Why product_id first?** When a block is inside a product container (Product Info, Carousel, etc.), the editor hides the product picker — so `product_id` stays empty and `fluent_cart_get_current_product()` is used naturally. When standalone (theme template), the user picks a product explicitly — that choice must be honored even if a context product happens to exist.

**Product context for container blocks (setup_postdata / wp_reset_postdata):**

Container blocks that render inner blocks with product data MUST call `setup_postdata()` to make the product accessible to child blocks via `fluent_cart_get_current_product()` (which uses `get_post()` as fallback). Always call `wp_reset_postdata()` after rendering to restore the global post state.

```php
// Container block rendering inner blocks in a product loop
foreach ($products as $product) {
    setup_postdata($product->ID);
    // ... render inner blocks ...
}
wp_reset_postdata();

// Container block rendering inner blocks for a single product
$productId = absint(Arr::get($shortCodeAttribute, 'product_id', 0));
if ($productId) {
    $product = Product::query()->with(['detail', 'variants'])->find($productId);
} else {
    $product = fluent_cart_get_current_product();
}
if ($product) {
    setup_postdata($product->ID);

    // ... render inner blocks ...

    wp_reset_postdata();
}
```

**How `setup_postdata` / `wp_reset_postdata` works with `fluent_cart_get_current_product()`:**

`fluent_cart_get_current_product()` has two lookup paths:
1. `$GLOBALS['fct_product']` — set externally (rare)
2. `get_post()` — returns the global WP post set by `setup_postdata()`

`setup_postdata($product->ID)` sets up the global `$post` so that `get_post()` returns the FluentCart product's CPT post. Child blocks calling `fluent_cart_get_current_product()` then find the product via the `get_post()` fallback. `wp_reset_postdata()` restores the original global post state after rendering.

**When to use:**
- **Product loops** (ShopApp, Carousel, Related Products): `setup_postdata($product->ID)` inside loop + `wp_reset_postdata()` after loop
- **Single product containers** (Product Info, Product Image): `setup_postdata($product->ID)` before inner blocks + `wp_reset_postdata()` after
- **Leaf blocks** (Sale Badge, Price, Title): Just call `fluent_cart_get_current_product()` — parent container handles context

### 4b. JSX Block Editor Component

Create `resources/admin/BlockEditor/{PascalCase}/{PascalCase}BlockEditor.jsx`:

```jsx
import blocktranslate from "@/BlockEditor/BlockEditorTranslator";
import ErrorBoundary from "@/BlockEditor/Components/ErrorBoundary";
// Import icon from Icons.jsx or create inline SVG
// import { IconName } from "@/BlockEditor/Icons";

const { useBlockProps, InspectorControls } = wp.blockEditor;
const { registerBlockType } = wp.blocks;
const { useEffect, useState } = wp.element;

// Localized data from PHP
const blockEditorData = window.fluent_cart_{snake_case}_data;

registerBlockType(blockEditorData.slug + '/' + blockEditorData.name, {
    apiVersion: 3,
    title: blockEditorData.title,
    description: blockEditorData.description,
    icon: {
        src: () => <svg>...</svg>,  // Add appropriate icon
    },
    category: "fluent-cart",
    attributes: {
        // Define block attributes here
    },
    edit: ({ attributes, setAttributes }) => {
        const blockProps = useBlockProps();

        return (
            <div {...blockProps}>
                <ErrorBoundary>
                    <InspectorControls>
                        {/* Add inspector panel controls */}
                    </InspectorControls>
                    <div className="fct-{kebab-case}">
                        {/* Block editor preview */}
                    </div>
                </ErrorBoundary>
            </div>
        );
    },

    save: function () {
        return null;  // Dynamic block — rendered by PHP
    },
});
```

**Key rules:**
- Access localized data via `window.fluent_cart_{snake_case}_data` (auto-generated from `getLocalizationKey()`)
- Use `wp.blockEditor`, `wp.blocks`, `wp.element` from global `wp` object
- Use `useBlockProps()` — required for apiVersion 3
- Wrap in `<ErrorBoundary>` component
- Use `blocktranslate()` for translatable strings
- `save: () => null` for dynamic blocks (PHP render callback)
- For ServerSidePreview, import from `@/BlockEditor/Components/ServerSidePreview`

**JSX security rules:**
- Use optional chaining (`?.`) on API response data before rendering — never assume response shape (e.g., `response?.product?.post_title`)
- Avoid `dangerouslySetInnerHTML` when possible — when unavoidable (e.g., rendering `post_content`), add a comment noting the source is trusted WP content
- Sanitize values in `setAttributes()` — IDs should be coerced to string of digits: `setAttributes({ product_id: selectedProduct?.ID ? String(selectedProduct.ID) : '' })`
- Never render raw user input directly in JSX without guarding against nulls/undefined
- Only import modules you actually use — no dead imports

**useEffect attribute sync pattern:**

When a `useEffect` toggles attributes based on a boolean condition, always set ALL related attributes in BOTH branches. Never use conditional spread to only set some attributes in one case.

```jsx
// BAD — query_type only set when false, stays stale when true
useEffect(() => {
    setAttributes({
        inside_product_info: isInsideProductInfo ? 'yes' : 'no',
        ...(!isInsideProductInfo ? { query_type: 'custom' } : {})
    });
}, [isInsideProductInfo]);

// GOOD — both attributes set in both branches
useEffect(() => {
    setAttributes({
        inside_product_info: isInsideProductInfo ? 'yes' : 'no',
        query_type: isInsideProductInfo ? 'default' : 'custom',
    });
}, [isInsideProductInfo]);
```

**State cleanup in data-fetching effects:**

When a `useEffect` fetches data based on an attribute (e.g., `product_id`), always handle the "cleared/empty" case by resetting local state. Otherwise stale previews persist after the user removes their selection.

```jsx
// BAD — no cleanup when product_id is cleared
useEffect(() => {
    if (singleProductData?.product) {
        setSelectedProduct(singleProductData.product);
    }
    if (!isInsideProductInfo && attributes.product_id) {
        fetchProduct();
    }
}, [attributes.product_id, singleProductData?.product]);

// GOOD — clears state when no data source exists
useEffect(() => {
    if (singleProductData?.product) {
        setSelectedProduct(singleProductData.product);
    } else if (!isInsideProductInfo && attributes.product_id) {
        fetchProduct();
    } else {
        setSelectedProduct({});
    }
}, [attributes.product_id, singleProductData?.product]);
```

### 4c. Inspector Settings Component (if needed)

Create `resources/admin/BlockEditor/{PascalCase}/Components/InspectorSettings.jsx`:

Use shared components from `resources/admin/BlockEditor/Components/`:
- `EditorPanel` / `EditorPanelRow` for layout
- `CustomSelect` for dropdowns with search
- `ColorPickerField` for colors
- `ProductPicker/` components for product selection
- `SearchableSelect` for searchable dropdowns

**Text truncation pattern:**

When showing truncated text previews in the inspector sidebar, strip HTML into a variable first, then conditionally append `'...'` only when the stripped text exceeds the limit.

```jsx
// BAD — always appends '...' even for "Hello" (5 chars)
{selectedProduct.post_content.replace(/<[^>]*>/g, '').substring(0, 120) + '...'}

// GOOD — only appends '...' when actually truncated
{(() => {
    const stripped = selectedProduct.post_content.replace(/<[^>]*>/g, '');
    return stripped.length > 120 ? stripped.substring(0, 120) + '...' : stripped;
})()}
```

### 4d. Style Files

Create `resources/admin/BlockEditor/{PascalCase}/style/{kebab-case}-block-editor.scss`:

```scss
@import "tailwindcss/theme.css" theme(reference inline);
@config "./{kebab-case}-block-editor.config.mjs";

.fct-{kebab-case} {
    // Use @apply for Tailwind classes, e.g.:
    // @apply inline-block font-semibold text-sm;
}
```

**SCSS rules (Tailwind v4):**
- **First line** MUST be `@import "tailwindcss/theme.css" theme(reference inline);`. It gives `@apply` the theme without emitting CSS variables, so a site theme cannot change our values. Any `@use` lines go above it.
- **Second line** MUST be `@config "./{kebab-case}-block-editor.config.mjs";` — links to the Tailwind config
- Only if the block needs utility classes in markup (not just `@apply`), add `@import "tailwindcss/utilities.css" source(none);` after `@config`. `source(none)` limits scanning to the config's `content` paths.
- Use `@apply` for styling instead of raw CSS values where Tailwind classes are available
- `!important` is a suffix per class: `@apply flex! gap-2!`. v4 rejects `@apply … !important`.
- `border`/`border-2` also set `border-style: solid` in v4, and `outline-2` sets `outline-style: solid`.

Create `resources/admin/BlockEditor/{PascalCase}/style/{kebab-case}-block-editor.config.mjs` (Tailwind config):

```js
/** @type {import('tailwindcss').Config} */
import colors from '../../../../styles/tailwind/extends/color'
import spacing from "../../../../styles/tailwind/extends/spacing";
import fontSize from "../../../../styles/tailwind/extends/fontSize";
import borderRadius from "../../../../styles/tailwind/extends/borderRadius";
import palette from '../../../../styles/tailwind/extends/palette';

export default {
    darkMode: 'class',
    content: [
        './resources/admin/BlockEditor/{PascalCase}/**/*.*',
    ],
    theme: {
        extend: {
            colors: {...palette, ...colors},
            borderRadius: borderRadius,
        },
        spacing: spacing,
        fontSize: fontSize,
    },
}
```

**Tailwind config rules:**
- **Always import** the shared extends from `resources/styles/tailwind/extends/`: `color`, `palette`, `spacing`, `fontSize`, `borderRadius`
- **Relative path depth**: Config files are 4 levels deep from the styles directory — use `../../../../styles/tailwind/extends/`
- **`.mjs` and `export default`** — Tailwind v4 loads the config as an ES module
- **`colors: {...palette, ...colors}`** — `palette` pins Tailwind's v3 hex colours; v4's defaults are oklch
- **No preflight** — the SCSS never imports `tailwindcss/preflight.css`, so WordPress base styles stay intact
- **No `safelist` / `corePlugins`** — v4 ignores them. For dynamic class names use `@source inline("…")` in the SCSS
- **`darkMode: 'class'`** — standard across all blocks
- **`content` paths**: Use `'./resources/admin/BlockEditor/{PascalCase}/**/*.*'` to match JSX/JS files (only read when the SCSS imports utilities)
- **`theme.extend`**: Put `colors` and `borderRadius` under `extend` (merges with defaults)
- **`theme` (top-level)**: Put `spacing` and `fontSize` at top level (replaces defaults with FluentCart scale)

**Available shared extends** (in `resources/styles/tailwind/extends/`):
- `palette.js` — Tailwind v3 default colours in hex (gray, red, blue, …)
- `color.js` — Full FluentCart palette (neutral, primary, success, warning, red, etc.)
- `spacing.js` — Custom spacing scale (0–18, plus 180px)
- `fontSize.js` — Font sizes (xs, sm, 2sm, base, lg, xl)
- `borderRadius.js` — Border radii (xs, sm, DEFAULT, lg, xl)

### 4e. Input Validation & Output Escaping

Every `render()` method MUST validate all attributes before use. Block attributes are user-controlled — treat them as untrusted input.

#### Input validation rules (REQUIRED)

| Attribute type | Validation | Example |
|---|---|---|
| ID (product_id, variant_id, etc.) | `absint()` | `$productId = absint(Arr::get($attr, 'product_id', 0));` |
| Enum/option (query_type, layout, price_format, etc.) | `in_array($val, [...allowed], true)` with fallback | See pattern below |
| Numeric with bounds (limit, columns, card_width) | `absint()` + `min()`/`max()` | `$limit = max(1, min(50, absint(...)));` |
| Free-text string (label, custom_class) | `sanitize_text_field()` | `$label = sanitize_text_field(Arr::get(...));` |
| Boolean-like (yes/no, show/hide) | `in_array()` with explicit allowed values | Treat as enum, NOT as truthy/falsy |

**Standard `in_array` pattern for enums:**

```php
$layout = Arr::get($shortCodeAttribute, 'layout', 'grid');
if (!in_array($layout, ['grid', 'list', 'carousel'], true)) {
    $layout = 'grid';
}
```

**Never do this:**
```php
// BAD — raw attribute interpolated into shortcode string
$format = Arr::get($shortCodeAttribute, 'price_format', 'starts_from');
return "[$shortcodeName price_format=$format]";

// GOOD — validated first
$allowedFormats = ['starts_from', 'range', 'fixed'];
$format = Arr::get($shortCodeAttribute, 'price_format', 'starts_from');
if (!in_array($format, $allowedFormats, true)) {
    $format = 'starts_from';
}
return "[$shortcodeName price_format=$format]";
```

#### Output escaping rules (CONTEXTUAL — don't blindly escape everything)

Apply escaping based on **what** you're outputting and **where**:

| Context | Approach | Notes |
|---|---|---|
| Block wrapper | `get_block_wrapper_attributes()` | Already handles escaping — don't double-escape |
| Trusted WP content (post_content, post_excerpt) | `wpautop()` or `apply_filters('the_content', ...)` | Already trusted content stored by WP — extra escaping can break HTML |
| User-provided text in HTML attributes | `esc_attr()` | e.g., custom CSS classes, data attributes |
| User-provided text in HTML body | `esc_html()` | e.g., custom labels, headings |
| URLs | `esc_url()` | e.g., custom links, image sources |
| Dynamic HTML from external/untrusted sources | `wp_kses_post()` | Only when the HTML source isn't already trusted WP content |

**Key principle:** Understand the data source before choosing an escaping function. Trusted WP post content (`post_content`, `post_excerpt`) has already been sanitized on save — re-escaping it with `wp_kses_post()` or `esc_html()` will break formatting. But a raw attribute value the user typed into a text field? That needs escaping before it touches HTML.

## Step 5: Register the Block

Add to `app/Hooks/actions.php` — find the block registration section (after line ~49) and add:

```php
\FluentCart\App\Hooks\Handlers\BlockEditors\{PascalCase}BlockEditor::register();
```

## Step 6: Add Vite Entry Points

**This step is CRITICAL — the block will NOT work without it.** You must add entries to the `inputs` array in `vite.config.mjs`.

### 6a. Read `vite.config.mjs` first

Read the file and find the `inputs` array (starts around line 35 with `const inputs = [`). Locate the Block Editor entries section — they are grouped together with comments like `// Block Editor assets`, `// Buttons`, `// Product Categories List`, etc.

### 6b. Find the right insertion point

Insert the new entries near the end of the Block Editor section (before the public/non-block entries like `resources/public/`). Look for a natural grouping spot — e.g., after the last block entry or before a comment like `// product card` or `// Shop App`.

### 6c. Add BOTH the JSX and SCSS entries

The format must match the existing pattern exactly. Existing blocks use either double quotes or single quotes — match the style of the surrounding entries.

```js
    // {Human Title}
    'resources/admin/BlockEditor/{PascalCase}/{PascalCase}BlockEditor.jsx',
    'resources/admin/BlockEditor/{PascalCase}/style/{kebab-case}-block-editor.scss',
```

**If the block has InnerBlocks**, also add the InnerBlocks entry:
```js
    'resources/admin/BlockEditor/{PascalCase}/InnerBlocks/InnerBlocks.jsx',
```

### 6d. Verify the entries

After editing, read back the modified section of `vite.config.mjs` to confirm:
- Both JSX and SCSS paths are present in the `inputs` array
- Paths are correctly quoted strings with trailing commas
- File paths match the actual files you created in Step 4
- No duplicate entries exist

**Example from existing blocks for reference:**
```js
    // From vite.config.mjs — existing pattern:
    'resources/admin/BlockEditor/BuySection/BuySectionBlockEditor.jsx',
    'resources/admin/BlockEditor/BuySection/style/buy-section-block-editor.scss',
    'resources/admin/BlockEditor/Excerpt/ExcerptBlockEditor.jsx',
    'resources/admin/BlockEditor/Excerpt/style/excerpt-block-editor.scss',
```

## Step 7: Add Icon (if new)

If a new icon is needed, add the SVG component to `resources/admin/BlockEditor/Icons.jsx`.

## Step 8: Output Summary

After creating all files, output:

```
## Block Created: fluent-cart/{kebab-case}

### Files Created
- PHP: `app/Hooks/Handlers/BlockEditors/{PascalCase}BlockEditor.php`
- JSX: `resources/admin/BlockEditor/{PascalCase}/{PascalCase}BlockEditor.jsx`
- Inspector: `resources/admin/BlockEditor/{PascalCase}/Components/InspectorSettings.jsx` (if applicable)
- Style: `resources/admin/BlockEditor/{PascalCase}/style/{kebab-case}-block-editor.scss`
- Tailwind: `resources/admin/BlockEditor/{PascalCase}/style/{kebab-case}-block-editor.config.mjs`

### Files Modified
- `app/Hooks/actions.php` — Block registration added
- `vite.config.mjs` — Entry points added

### Security Checklist
- [ ] All ID attributes use `absint()` in `render()`
- [ ] All enum/option attributes use `in_array()` with strict whitelist in `render()`
- [ ] All numeric attributes have min/max bounds in `render()`
- [ ] No raw attribute values interpolated into shortcode strings or HTML
- [ ] Output escaping applied contextually (not blindly — verify it won't break output)
- [ ] JSX uses optional chaining on API response data
- [ ] `dangerouslySetInnerHTML` only used for trusted WP content (with comment)
- [ ] `setAttributes()` sanitizes values before storing

### Next Steps
1. Run `/test-block {kebab-case}` to verify in the editor
2. Run `/review-block {PascalCase}` to check against patterns
3. Implement the full render() method in PHP
4. Add proper block preview in the edit component
```

## Important Reminders

- **Shadow support is theme-dependent:** Declaring `shadow: true` in block supports is correct, but the shadow UI panel and rendering only work when the active theme provides shadow presets via `theme.json`. Classic themes without `theme.json` shadow presets won't show the shadow control — this is standard WordPress behavior (WP 6.1+), not a block bug. No custom PHP filter is needed to make shadow work.
- **NEVER run `npm run dev` or `npm run build`** without asking the user first — they likely have a dev server running
- All amounts are stored in **cents** (BIGINT) — divide by 100 for display
- Use **FluentCart REST API** (`fluent-cart/v2`) for data fetching in JSX
- All blocks use **apiVersion 3**
- Dynamic blocks return `null` from `save()` — PHP handles rendering
- Screenshots go to `.playwright-mcp/` folder
- **Never trust block attributes** — they are user-modifiable via the block editor UI and REST API; always validate in `render()` before use
- **Never interpolate raw attribute values** into shortcode strings or HTML — validate/sanitize first
- **Escape output contextually** — don't blindly wrap everything in `esc_html()` or `wp_kses_post()`; check whether the data source is already trusted (e.g., WP post content) to avoid breaking output
