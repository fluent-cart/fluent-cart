# Test Gutenberg Block: $ARGUMENTS

You are visually testing a FluentCart Gutenberg block (`$ARGUMENTS`) using Playwright browser automation. Follow each step carefully.

## Step 0: Environment Setup

Check auto memory for environment variables. You need:
- `base_url` — WordPress site URL (e.g., `https://wp.test`)
- `admin_user` — WordPress admin username
- `admin_pass` — WordPress admin password
- `gutenberg_test_page_id` — Test page ID for block testing (may not exist yet)

**If any are missing**, check the memory files at `/Users/nuhelsyed/.claude/projects/-Volumes-Projects-wp-wp-content-plugins-fluent-cart/memory/MEMORY.md`. If still missing, ask the user.

## Step 1: Ensure Test Page Exists

If `gutenberg_test_page_id` is not in memory, create a test page:

```bash
wp post create --post_title="Claude Gutenberg Test Page" --post_status=publish --post_type=page --porcelain
```

Save the returned page ID to memory as `gutenberg_test_page_id`.

## Step 2: Login to WordPress Admin

1. Navigate to `{base_url}/wp-admin/`
2. If login form appears, fill in credentials and submit
3. Wait for the dashboard to load
4. Take snapshot to confirm login

## Step 3: Open Gutenberg Editor

Navigate to: `{base_url}/wp-admin/post.php?post={gutenberg_test_page_id}&action=edit`

Wait for the editor to fully load. Take a snapshot.

If a welcome modal or tutorial appears, dismiss it.

## Step 4: Clear Existing Blocks (Optional)

If the page has existing test blocks from previous tests, clear them:

```js
async (page) => {
    await page.evaluate(() => {
        const blocks = wp.data.select('core/block-editor').getBlocks();
        if (blocks.length > 0) {
            const blockIds = blocks.map(b => b.clientId);
            wp.data.dispatch('core/block-editor').removeBlocks(blockIds);
        }
    });
}
```

## Step 5: Add the Block

Use the Gutenberg JS API to insert the block programmatically:

```js
async (page) => {
    await page.evaluate((blockSlug) => {
        const block = wp.blocks.createBlock('fluent-cart/' + blockSlug);
        wp.data.dispatch('core/block-editor').insertBlock(block);
    }, '$ARGUMENTS');
}
```

Wait 2 seconds for the block to render, then take a snapshot to verify it was added.

## Step 6: Take Screenshots

Take numbered screenshots, saving ALL to `.playwright-mcp/$ARGUMENTS/`:

### 6a. Editor View
Screenshot the block in the editor canvas:
```
filename: ".playwright-mcp/$ARGUMENTS/01-editor-view.png"
```

### 6b. Block Settings Panel
Click on the block to select it, then open the sidebar settings panel (Inspector):
- Click the Settings icon (gear) in the top toolbar if sidebar is not visible
- Ensure "Block" tab is selected in sidebar
```
filename: ".playwright-mcp/$ARGUMENTS/02-block-settings.png"
```

### 6c. Block Toolbar
Screenshot showing the block toolbar that appears above the selected block:
```
filename: ".playwright-mcp/$ARGUMENTS/03-block-toolbar.png"
```

### 6d. Frontend Preview
Open the page on the frontend in a new tab:
- Navigate to the page's permalink: `{base_url}/?page_id={gutenberg_test_page_id}`
- Or use the Preview button
```
filename: ".playwright-mcp/$ARGUMENTS/04-frontend-preview.png"
```

## Step 6e: Verify ALL Inspector Settings & Block Supports on Frontend

This step discovers every setting available for the block, applies test values, saves, and verifies they render on the frontend.

### 1. Go back to the editor

Navigate back: `{base_url}/wp-admin/post.php?post={gutenberg_test_page_id}&action=edit`

Wait for the editor to load.

### 2. Discover the block's supports and custom attributes

Use `browser_evaluate` to read what the block actually supports:

```js
() => {
    const blocks = wp.data.select('core/block-editor').getBlocks();
    const targetBlock = blocks.find(b => b.name === 'fluent-cart/$ARGUMENTS');
    if (!targetBlock) return { error: 'Block not found' };

    // Get block type definition (includes supports, attributes, etc.)
    const blockType = wp.blocks.getBlockType('fluent-cart/$ARGUMENTS');

    return {
        blockName: blockType.name,
        supports: blockType.supports,
        attributes: Object.keys(blockType.attributes),
        currentAttributes: targetBlock.attributes,
    };
}
```

**Log the full output.** This tells you exactly what the block supports (color, typography, spacing, border, shadow, align, etc.) and what custom attributes it has (product_id, query_type, etc.).

### 3. Screenshot the Inspector panel — ALL tabs/sections

Select the block in the editor. Open the sidebar (Settings gear icon). Screenshot **every section** of the Inspector panel:

- **Block settings tab** (gear icon) — all custom controls (product picker, dropdowns, toggles, etc.)
- **Styles tab** (circle icon) — all style controls (color, typography, spacing, border, shadow, etc.)
- If there are collapsed sections, expand them and screenshot each

Save screenshots as:
```
filename: ".playwright-mcp/$ARGUMENTS/05-inspector-settings-tab.png"
filename: ".playwright-mcp/$ARGUMENTS/06-inspector-styles-tab.png"
```

### 4. Apply test styles for EVERY supported feature via JS API

Based on what `supports` returned in step 2, build a style object that tests ALL supported features. Only include properties the block actually supports.

```js
async (page) => {
    await page.evaluate(() => {
        const blockType = wp.blocks.getBlockType('fluent-cart/$ARGUMENTS');
        const supports = blockType.supports || {};
        const blocks = wp.data.select('core/block-editor').getBlocks();
        const targetBlock = blocks.find(b => b.name === 'fluent-cart/$ARGUMENTS');
        if (!targetBlock) return 'Block not found';

        const testStyle = {};

        // Color supports
        if (supports.color) {
            testStyle.color = {};
            if (supports.color.text !== false) testStyle.color.text = '#1a1a2e';
            if (supports.color.background !== false) testStyle.color.background = '#e8f4fd';
            if (supports.color.link) testStyle.color.link = '#0066cc';
            if (supports.color.gradients) testStyle.color.gradient = 'linear-gradient(135deg,#e8f4fd 0%,#d4e8f7 100%)';
        }

        // Typography supports
        if (supports.typography) {
            testStyle.typography = {};
            if (supports.typography.fontSize) testStyle.typography.fontSize = '18px';
            if (supports.typography.lineHeight) testStyle.typography.lineHeight = '1.6';
            if (supports.typography.__experimentalFontWeight || supports.typography.fontWeight) testStyle.typography.fontWeight = '600';
            if (supports.typography.__experimentalFontStyle || supports.typography.fontStyle) testStyle.typography.fontStyle = 'normal';
            if (supports.typography.__experimentalLetterSpacing || supports.typography.letterSpacing) testStyle.typography.letterSpacing = '0.5px';
            if (supports.typography.__experimentalTextTransform || supports.typography.textTransform) testStyle.typography.textTransform = 'none';
            if (supports.typography.__experimentalTextDecoration || supports.typography.textDecoration) testStyle.typography.textDecoration = 'none';
        }

        // Spacing supports
        if (supports.spacing) {
            testStyle.spacing = {};
            if (supports.spacing.padding) {
                testStyle.spacing.padding = { top: '20px', right: '20px', bottom: '20px', left: '20px' };
            }
            if (supports.spacing.margin) {
                testStyle.spacing.margin = { top: '10px', bottom: '10px' };
            }
        }

        // Border supports
        if (supports.__experimentalBorder || supports.border) {
            const borderSupports = supports.__experimentalBorder || supports.border;
            testStyle.border = {};
            if (borderSupports.width) testStyle.border.width = '2px';
            if (borderSupports.style) testStyle.border.style = 'solid';
            if (borderSupports.color) testStyle.border.color = '#cccccc';
            if (borderSupports.radius) testStyle.border.radius = '8px';
        }

        // Shadow supports — NOTE: shadow only works when the active theme provides
        // shadow presets via theme.json. Classic themes without shadow presets won't
        // render shadows. If shadow doesn't render, ask user to enable a block theme
        // (e.g., Twenty Twenty-Four) that includes shadow presets, then re-test.
        if (supports.shadow) {
            testStyle.shadow = '0 2px 8px rgba(0,0,0,0.1)';
        }

        wp.data.dispatch('core/block-editor').updateBlockAttributes(targetBlock.clientId, {
            style: testStyle
        });

        return { applied: testStyle };
    });
}
```

**Log the returned `applied` object** — this documents exactly which styles were tested.

### 5. Save the page

```js
async (page) => {
    await page.evaluate(() => {
        wp.data.dispatch('core/editor').savePost();
    });
}
```

Wait 2-3 seconds for save to complete.

### 6. Navigate to the frontend and verify ALL applied styles

Open: `{base_url}/?page_id={gutenberg_test_page_id}`

Use `browser_evaluate` to check every style property:

```js
() => {
    const block = document.querySelector('.fct-$ARGUMENTS, [class*="wp-block-fluent-cart-$ARGUMENTS"]');
    if (!block) return { found: false };
    const cs = getComputedStyle(block);
    return {
        found: true,
        className: block.className,
        styleAttr: block.getAttribute('style'),
        // Color
        backgroundColor: cs.backgroundColor,
        color: cs.color,
        // Typography
        fontSize: cs.fontSize,
        lineHeight: cs.lineHeight,
        fontWeight: cs.fontWeight,
        fontStyle: cs.fontStyle,
        letterSpacing: cs.letterSpacing,
        textTransform: cs.textTransform,
        textDecoration: cs.textDecoration,
        // Spacing
        paddingTop: cs.paddingTop,
        paddingRight: cs.paddingRight,
        paddingBottom: cs.paddingBottom,
        paddingLeft: cs.paddingLeft,
        marginTop: cs.marginTop,
        marginBottom: cs.marginBottom,
        // Border
        borderWidth: cs.borderWidth,
        borderStyle: cs.borderStyle,
        borderColor: cs.borderColor,
        borderRadius: cs.borderRadius,
        // Shadow
        boxShadow: cs.boxShadow,
    };
}
```

**Compare each value against what was applied in step 4.** Report which styles rendered correctly and which didn't. Example:

```
| Support          | Applied          | Frontend Computed   | Status |
|------------------|------------------|---------------------|--------|
| background-color | #e8f4fd          | rgb(232, 244, 253)  | PASS   |
| color            | #1a1a2e          | rgb(26, 26, 46)     | PASS   |
| font-size        | 18px             | 18px                | PASS   |
| padding          | 20px             | 20px                | PASS   |
| border-radius    | 8px              | 8px                 | PASS   |
| box-shadow       | 0 2px 8px ...    | rgba(0,0,0,0.1) ... | PASS   |
```

Screenshot the fully styled frontend:
```
filename: ".playwright-mcp/$ARGUMENTS/07-frontend-all-styles.png"
```

### 7. Also test custom block attributes

Read the block's custom attributes (from step 2). For each non-style attribute that affects rendering (e.g., `product_id`, `query_type`, `isLink`), note its current value and verify the frontend output reflects it. Don't change these — just verify what's already set.

### 8. Clean up — remove test styles

```js
async (page) => {
    await page.evaluate(() => {
        const blocks = wp.data.select('core/block-editor').getBlocks();
        const targetBlock = blocks.find(b => b.name === 'fluent-cart/$ARGUMENTS');
        if (!targetBlock) return;
        wp.data.dispatch('core/block-editor').updateBlockAttributes(targetBlock.clientId, {
            style: undefined
        });
        wp.data.dispatch('core/editor').savePost();
    });
}
```

Wait 2 seconds for save.

## Step 7: Check Console for Errors

```js
browser_console_messages with level: "error"
```

Log any errors found. Filter out known WordPress noise (e.g., REST API permission errors for non-admin endpoints).

## Step 8: Merge Screenshots

### First-time Setup

Check if the merge script exists. If NOT, create it:

```bash
mkdir -p ~/.claude/tools/.venv
python3 -m venv ~/.claude/tools/.venv
~/.claude/tools/.venv/bin/pip install Pillow
```

Create `~/.claude/tools/merge-screenshots.py`:

```python
#!/usr/bin/env python3
"""Merge numbered screenshots into a labeled grid (3 columns max)."""

import argparse, glob, os, re, textwrap
from pathlib import Path
from PIL import Image, ImageDraw, ImageFont

def natural_sort_key(s):
    return [int(t) if t.isdigit() else t.lower() for t in re.split(r'(\d+)', str(s))]

def merge(input_dir, output, cols=3, thumb_w=600, pad=20, notes=None):
    files = sorted(glob.glob(os.path.join(input_dir, "*.png")), key=natural_sort_key)
    if not files:
        print("No PNGs found"); return

    note_map = {}
    if notes:
        for n in notes:
            k, v = n.split("=", 1)
            note_map[k.strip()] = v.strip()

    images, labels = [], []
    for f in files:
        img = Image.open(f)
        ratio = thumb_w / img.width
        img = img.resize((thumb_w, int(img.height * ratio)), Image.LANCZOS)
        images.append(img)
        stem = Path(f).stem
        label = stem
        if stem in note_map:
            label += f" [{note_map[stem]}]"
        labels.append(label)

    label_h = 30
    rows_count = (len(images) + cols - 1) // cols
    max_heights = []
    for r in range(rows_count):
        row_imgs = images[r * cols:(r + 1) * cols]
        max_heights.append(max(i.height for i in row_imgs))

    total_w = cols * thumb_w + (cols + 1) * pad
    total_h = sum(max_heights) + rows_count * (label_h + pad) + pad

    canvas = Image.new("RGB", (total_w, total_h), "white")
    draw = ImageDraw.Draw(canvas)
    try:
        font = ImageFont.truetype("/System/Library/Fonts/Helvetica.ttc", 16)
    except:
        font = ImageFont.load_default()

    y = pad
    for r in range(rows_count):
        row_imgs = images[r * cols:(r + 1) * cols]
        row_labels = labels[r * cols:(r + 1) * cols]
        for c, (img, lbl) in enumerate(zip(row_imgs, row_labels)):
            x = pad + c * (thumb_w + pad)
            draw.text((x, y), lbl, fill="black", font=font)
            canvas.paste(img, (x, y + label_h))
        y += max_heights[r] + label_h + pad

    os.makedirs(os.path.dirname(output) or ".", exist_ok=True)
    canvas.save(output)
    print(f"Saved: {output} ({total_w}x{total_h})")

if __name__ == "__main__":
    p = argparse.ArgumentParser()
    p.add_argument("input_dir")
    p.add_argument("--output", required=True)
    p.add_argument("--cols", type=int, default=3)
    p.add_argument("--thumb-width", type=int, default=600)
    p.add_argument("--notes", nargs="*", help="key=value pairs for labels")
    args = p.parse_args()
    merge(args.input_dir, args.output, args.cols, args.thumb_width, notes=args.notes)
```

### Run Merge

```bash
~/.claude/tools/.venv/bin/python ~/.claude/tools/merge-screenshots.py \
    .playwright-mcp/$ARGUMENTS/ \
    --output .playwright-mcp/$ARGUMENTS/summary.png \
    --notes "01-editor-view=PASS" "02-block-settings=PASS" "03-block-toolbar=PASS" "04-frontend-preview=PASS" "05-inspector-settings-tab=PASS" "06-inspector-styles-tab=PASS" "07-frontend-all-styles=PASS"
```

Update the `--notes` values to reflect actual pass/fail status.

## Step 9: Report Results

Output a checklist:

```
## Test Results: fluent-cart/$ARGUMENTS

| # | Check | Status |
|---|---|---|
| 1 | Gutenberg editor loads | PASS/FAIL |
| 2 | Block appears in inserter | PASS/FAIL |
| 3 | Block inserts successfully | PASS/FAIL |
| 4 | Block renders in editor | PASS/FAIL |
| 5 | Inspector settings tab — all custom controls | PASS/FAIL |
| 6 | Inspector styles tab — all style controls | PASS/FAIL |
| 7 | Block toolbar appears | PASS/FAIL |
| 8 | Frontend renders correctly | PASS/FAIL |
| 9 | Frontend block support styles (color, typography, spacing, border) | PASS/FAIL |
| 9b | Shadow support (theme-dependent — requires theme.json shadow presets) | PASS/N/A |
| 10 | Custom attributes reflected on frontend | PASS/FAIL |
| 11 | No console errors | PASS/FAIL |

### Block Supports Style Verification
[Paste the comparison table from Step 6e.6 here]

### Screenshots
- Individual: `.playwright-mcp/$ARGUMENTS/`
- Summary: `.playwright-mcp/$ARGUMENTS/summary.png`

### Console Errors (if any)
<list errors here>

### Notes
<any observations about the block's behavior>
```

## Important Reminders

- **NEVER hardcode** URLs or credentials — always use memory values
- **NEVER run `npm run dev` or `npm run build`** without asking the user first
- All screenshots go to `.playwright-mcp/` folder with descriptive subfolder
- If the block needs specific data (products, categories), note this in the report
- If the block requires being inside a parent block (InnerBlocks child), insert the parent first
- **Shadow support is theme-dependent:** `shadow: true` in block supports is correct, but the shadow UI and rendering only work when the active theme provides shadow presets via `theme.json`. If shadow doesn't render or the shadow control is missing from the Styles tab, mark it as **PASS (theme-dependent)** — not FAIL. Ask the user to activate a block theme (e.g., Twenty Twenty-Four) if they want to verify shadow rendering.