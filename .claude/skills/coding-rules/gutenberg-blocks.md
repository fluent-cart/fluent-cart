---
name: coding-rules-gutenberg-blocks
description: Active when editing resources/admin/BlockEditor/**, app/Hooks/Handlers/BlockEditors/**, registerBlockType, useBlockProps, render callbacks, block.json, save/edit functions, InnerBlocks, or any Gutenberg block code (FluentCart receipt-* / shop-app / checkout blocks)
---

# Gutenberg Block Rules

## ALWAYS
Client-side `registerBlockType` agrees with server PHP attributes/features
Block PHP handler registered in `app/Hooks/actions.php` (lines 49-94 area)
Block JSX entry + SCSS entry added to `vite.config.mjs` `inputs` array
Any REST endpoint the block fetches is registered (`/wp-json/fluent-cart/v2/...`)
Permissions referenced by the route are defined in the core permission catalog
If route depends on a module setting, the module is registered
`receipt-*` blocks registered server-side, otherwise PDF templates render empty
Sanitize block color attributes via allowlist — raw colors are CSS injection
Block editor preview shows real placeholders, not the literal text "placeholder"

## ALWAYS — Render Side
Use `Arr::get` for safe attribute access; provide graceful fallbacks
Leaf blocks: explicit `product_id` attribute first, then `fluent_cart_get_current_product()` fallback
Container blocks: `setup_postdata()` / `wp_reset_postdata()` around inner content
`absint()` for IDs, `in_array(..., $allowed, true)` for enums, `min`/`max` for numerics
`sanitize_text_field()` for any text rendered to attributes
`get_block_wrapper_attributes()` for the outer wrapper
`esc_html` for text content, `esc_attr` for HTML attributes, `esc_url` for hrefs

## NEVER
Remove a block editor UI control while server PHP still advertises that attribute
Add a block to a parent that doesn't declare it in its `allowedBlocks`
Aggregate review summary that includes non-review rows
`is_fluentcart_context()` returning `true` for non-FC requests — gate properly
Hardcoded placeholder text leaking into the block editor preview
`dangerouslySetInnerHTML` in block JSX

## PATTERNS

✓ Block PHP scaffold:
```php
class ReceiptHeaderBlockEditor extends BlockEditor {
    protected $editorName = 'receipt-header';
    public function render($attributes, $content, $block) {
        $orderId = absint(Arr::get($attributes, 'orderId', 0));
        if (!$orderId) return '';
        $order = Order::find($orderId);
        if (!$order) return '';
        return sprintf(
            '<div %s>%s</div>',
            get_block_wrapper_attributes(),
            esc_html($order->getDisplayId())
        );
    }
}
```

✓ JSX with optional chaining:
```jsx
const order = window.fluent_cart_block_data?.order ?? null;
if (!order?.id) return <Placeholder>{blocktranslate('No order selected')}</Placeholder>;
```

