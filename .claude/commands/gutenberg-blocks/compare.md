# Compare Gutenberg Blocks: $ARGUMENTS

You are comparing FluentCart's Gutenberg blocks against SureCart and WooCommerce to identify missing/pending blocks. Use BOTH local plugin scanning AND web research for complete coverage — local installs may be outdated or missing.

## Step 1: Inventory FluentCart Blocks

Read `app/Hooks/actions.php` and list every registered block. For each block, note:
- Block slug (e.g., `fluent-cart/product-card`)
- Human name
- Type: standalone, parent (has InnerBlocks), or child (InnerBlock of a parent)

Also check `app/Hooks/Handlers/BlockEditors/` for the full list of PHP registration files.

## Step 2: Discover WooCommerce Blocks

### 2a. Local Scan (if installed)

Check if WooCommerce is installed locally:
```
ls /Volumes/Projects/wp/wp-content/plugins/woocommerce/
```

If present, scan for blocks:
- Look in `plugins/woocommerce/src/Blocks/` or `plugins/woocommerce/assets/js/blocks/`
- Search for `block.json` files: `find plugins/woocommerce -name "block.json"`
- Search for `registerBlockType` calls
- Check the `woocommerce/` block namespace

**Note the installed version** — it may be outdated.

### 2b. Web Research (always do this)

Search the web for the latest WooCommerce block inventory:
- Search: "WooCommerce Gutenberg blocks complete list 2025"
- Search: "WooCommerce Blocks plugin all blocks"
- Check: https://woocommerce.com/document/woocommerce-blocks/
- Check the WooCommerce Blocks GitHub: https://github.com/woocommerce/woocommerce/tree/trunk/plugins/woocommerce-blocks

Key WooCommerce block categories to look for:
- Product blocks (product grid, product collection, product details, etc.)
- Cart & Checkout blocks
- Account/Customer blocks
- Store-wide blocks (mini cart, store notices, etc.)
- Filter blocks (price filter, attribute filter, stock filter, etc.)

### 2c. Merge Results

Combine local + web findings. If versions differ, prefer the web (latest) version. Note which blocks are new in recent WooCommerce versions.

## Step 3: Discover SureCart Blocks

### 3a. Local Scan (if installed)

Check if SureCart is installed locally:
```
ls /Volumes/Projects/wp/wp-content/plugins/surecart/
```

If present, scan for blocks:
- Search for `block.json` files
- Search for `registerBlockType` calls
- Check the `surecart/` block namespace

### 3b. Web Research (always do this)

Search the web for the latest SureCart block inventory:
- Search: "SureCart Gutenberg blocks complete list 2025"
- Search: "SureCart WordPress blocks all"
- Search: "SureCart block editor features"
- Check SureCart documentation site
- Check SureCart GitHub if public

Key SureCart block categories to look for:
- Product display blocks
- Pricing/checkout blocks
- Customer account blocks
- Store management blocks
- Upsell/cross-sell blocks

### 3c. Merge Results

Same as WooCommerce — combine local + web, prefer latest info.

## Step 4: Build Comparison Table

Create a comprehensive comparison table. Group blocks by **functional category**, not by platform.

```markdown
## Block Comparison: FluentCart vs WooCommerce vs SureCart

### Product Display
| Block Function | FluentCart | WooCommerce | SureCart | Notes |
|---|---|---|---|---|
| Product Card | `fluent-cart/product-card` | `woocommerce/product-template` | `surecart/product-card` | ... |
| Product Grid | `fluent-cart/products` (ShopApp) | `woocommerce/product-collection` | ... | ... |
| ... | ... | ... | ... | ... |

### Cart & Checkout
| Block Function | FluentCart | WooCommerce | SureCart | Notes |
|---|---|---|---|---|

### Customer Account
| Block Function | FluentCart | WooCommerce | SureCart | Notes |
|---|---|---|---|---|

### Navigation & Store
| Block Function | FluentCart | WooCommerce | SureCart | Notes |
|---|---|---|---|---|

### Filters & Search
| Block Function | FluentCart | WooCommerce | SureCart | Notes |
|---|---|---|---|---|

### Upsell & Marketing
| Block Function | FluentCart | WooCommerce | SureCart | Notes |
|---|---|---|---|---|
```

Use these status indicators:
- Block slug if it exists (e.g., `fluent-cart/product-card`)
- `---` if the platform doesn't have this block
- `partial` if functionality exists but is limited compared to competitors

## Step 5: Build Prioritized Action List

Based on the comparison, create a prioritized list of blocks FluentCart is missing:

```markdown
## Pending Blocks — Prioritized

### Must-Have (competitors both have it, important for feature parity)
1. **Block Name** — What it does, which competitors have it
   - Complexity: Low/Medium/High
   - Notes: implementation hints

### Nice-to-Have (one competitor has it, adds value)
1. **Block Name** — ...

### Consider Later (niche or low-priority)
1. **Block Name** — ...

### Skip (not relevant for FluentCart's architecture)
1. **Block Name** — Why it's not needed
```

**Prioritization criteria:**
- **Must-Have**: Both WooCommerce AND SureCart have it, and it's a core eCommerce feature
- **Nice-to-Have**: Only one competitor has it, OR it's a useful but non-essential feature
- **Consider Later**: Edge case or niche functionality
- **Skip**: Doesn't apply to FluentCart's architecture (e.g., WC-specific blocks)

## Step 6: Save Results

Save the full comparison to `refs/claude/gutenberg/block-comparison.md` with a timestamp header:

```markdown
# FluentCart Block Comparison
> Generated: {YYYY-MM-DD}
> FluentCart blocks: {count} | WooCommerce blocks: {count} | SureCart blocks: {count}

[comparison table from Step 4]

[prioritized list from Step 5]
```

## Step 7: Output Summary

Display a concise summary to the user:

```
## Block Comparison Summary

- **FluentCart**: X blocks
- **WooCommerce**: X blocks
- **SureCart**: X blocks

### Coverage
- Blocks FC has that others don't: X
- Blocks FC is missing (must-have): X
- Blocks FC is missing (nice-to-have): X

### Top 5 Missing Blocks to Build Next
1. ...
2. ...
3. ...
4. ...
5. ...

Full comparison saved to: `refs/claude/gutenberg/block-comparison.md`
```

## Important Reminders

- **Web research is MANDATORY** even if plugins are installed locally — local versions may be outdated
- Compare by **function**, not by name — different platforms name the same feature differently
- Don't count platform-specific blocks (e.g., WooCommerce's "Product Collection" might map to FluentCart's "ShopApp" even though names differ)
- Note where FluentCart has BETTER coverage than competitors too
- If `$ARGUMENTS` specifies a category (e.g., "checkout", "filters"), focus the comparison on that category only