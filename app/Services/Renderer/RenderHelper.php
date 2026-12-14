<?php

namespace FluentCart\App\Services\Renderer;

use FluentCart\Framework\Support\Arr;

class RenderHelper
{
    // Every id handed out this request, plain or suffixed, so a suffix never equals another plain id.
    protected static $usedIds = [];

    // An id unique on the page: the first copy keeps the plain id themes may target.
    // AJAX and REST markup (Quick View, Shop App load more) joins a page that already holds it, so it is always suffixed.
    // Head and excerpt passes (SEO plugins) never reach the page, so they leave the plain id free.
    public static function uniqueId(string $id): string
    {
        $ajax = wp_doing_ajax() || wp_is_rest_endpoint();
        $prefix = $id . ($ajax ? '-ajax-' : '-');
        $unique = $ajax || doing_action('wp_head') || doing_filter('get_the_excerpt') ? wp_unique_id($prefix) : $id;
        while (isset(self::$usedIds[$unique])) {
            $unique = wp_unique_id($prefix);
        }
        self::$usedIds[$unique] = true;

        return $unique;
    }

    // Product id => the title id a Product Info shares with its blocks, and the id a title took.
    protected static $sharedTitles = [];

    // The product the last Product Title block printed, read by the claim filter right after.
    protected static $titleProductId = 0;

    // Renders a Product Info's blocks so a Buy Section can name the title printed before or after it.
    public static function renderWithSharedTitle($productId, callable $render): string
    {
        $previous = Arr::get(self::$sharedTitles, $productId);
        // A placeholder until a title claims it, so a Product Info without a title takes no id.
        $reserved = wp_unique_id('fct-shared-title-');
        self::$sharedTitles[$productId] = ['id' => $reserved, 'claimed' => ''];
        $claimTitle = function ($content, $parsed, $block) use ($productId) {
            $name = Arr::get($parsed, 'blockName');
            if ($name === 'core/post-title') {
                $titleProductId = Arr::get($block->context, 'postId');
            } else {
                $titleProductId = $name === 'fluent-cart/product-title' ? self::$titleProductId : 0;
            }
            if ((int) $titleProductId !== (int) $productId || trim(wp_strip_all_tags($content)) === '') {
                return $content;
            }
            return self::claimSharedTitle($content, $productId);
        };

        // Last, so a title another filter empties takes no id.
        add_filter('render_block', $claimTitle, PHP_INT_MAX, 3);
        try {
            $html = $render();
        } finally {
            remove_filter('render_block', $claimTitle, PHP_INT_MAX);
            $claimed = self::$sharedTitles[$productId]['claimed'];
            if ($previous) {
                self::$sharedTitles[$productId] = $previous;
            } else {
                unset(self::$sharedTitles[$productId]);
            }
        }

        // Point at the title that printed, or drop the reference rather than leave it dangling.
        $replace = $claimed ? ' aria-labelledby="' . esc_attr($claimed) . '"' : '';
        return str_replace(' aria-labelledby="' . $reserved . '"', $replace, $html);
    }

    // Parent ('buy_section', 'product_gallery') => its product, while that parent renders its children.
    protected static $parents = [];

    /**
     * Runs $render with $product as the current product, then restores the outer loop, even on an exception.
     * Builders (Gutenberg, Elementor) render a container's children through this; $parent names the container.
     *
     * @return mixed What $render returns.
     */
    public static function renderWithProduct($product, callable $render, string $parent = '')
    {
        $keys = ['post', 'id', 'authordata', 'currentday', 'currentmonth', 'page', 'pages', 'multipage', 'more', 'numpages', 'fct_product'];
        $savedGlobals = [];
        foreach ($keys as $key) {
            if (array_key_exists($key, $GLOBALS)) {
                $savedGlobals[$key] = $GLOBALS[$key];
            }
        }
        $savedParents = self::$parents;
        try {
            $GLOBALS['post'] = get_post($product->ID);
            setup_postdata($GLOBALS['post']);
            $GLOBALS['fct_product'] = $product;
            if ($parent) {
                self::$parents[$parent] = $product;
            }
            return $render();
        } finally {
            foreach ($keys as $key) {
                if (array_key_exists($key, $savedGlobals)) {
                    $GLOBALS[$key] = $savedGlobals[$key];
                } else {
                    unset($GLOBALS[$key]);
                }
            }
            self::$parents = $savedParents;
        }
    }

    /**
     * The product of the $parent rendering the current child through renderWithProduct(), or null outside it.
     *
     * @return object|null
     */
    public static function parentProduct(string $parent)
    {
        return self::$parents[$parent] ?? null;
    }

    public static function sharedTitleId($productId): string
    {
        return (string) Arr::get(self::$sharedTitles, $productId . '.id', '');
    }

    public static function setTitleProductId($productId): void
    {
        self::$titleProductId = (int) $productId;
    }

    // Gives the first title printed inside a Product Info the id its Buy Section points at.
    protected static function claimSharedTitle(string $html, $productId): string
    {
        $shared = Arr::get(self::$sharedTitles, $productId);
        if (!$shared || $shared['claimed']) {
            return $html;
        }
        $tags = new \WP_HTML_Tag_Processor($html);
        if (!$tags->next_tag()) {
            return $html;
        }

        $ownId = $tags->get_attribute('id');
        if (is_string($ownId) && $ownId !== '') {
            self::$sharedTitles[$productId]['claimed'] = $ownId;
            return $html;
        }
        $titleId = self::uniqueId('fct-product-summary-title');
        $tags->set_attribute('id', $titleId);
        self::$sharedTitles[$productId]['claimed'] = $titleId;

        return $tags->get_updated_html();
    }

    // A block with skip_inner_blocks also skips the render_block_data and render_block_context filters
    // WP_Block::render() runs on each child, so its callback runs those two here (not pre_render_block).
    // Built afresh, a child rendered per product or review is filtered once per copy.
    public static function buildInnerBlock(array $parsed, ?\WP_Block $parent, array $context): \WP_Block
    {
        $parsed = apply_filters_ref_array('render_block_data', [$parsed, $parsed, $parent]);

        return new \WP_Block($parsed, apply_filters_ref_array('render_block_context', [$context, $parsed, $parent]));
    }

    // The same filters on a child rendered as it is, applied in place as core does.
    public static function filterInnerBlock(\WP_Block $inner, \WP_Block $parent): \WP_Block
    {
        $source = $inner->parsed_block;
        $sourceContext = $inner->context;
        $inner->parsed_block = apply_filters_ref_array('render_block_data', [$source, $source, $parent]);
        $inner->context = apply_filters_ref_array('render_block_context', [$sourceContext, $inner->parsed_block, $parent]);

        // Rebuilds attributes and children from the filtered data, as core does; the methods exist from WP 6.8.
        if (!method_exists($inner, 'refresh_context_dependents')) {
            return $inner;
        }
        if ($inner->context !== $sourceContext) {
            $inner->refresh_context_dependents();
        } elseif ($inner->parsed_block !== $source) {
            $inner->refresh_parsed_block_dependents();
        }

        return $inner;
    }

    public static function renderAtts($atts = [])
    {
        foreach ($atts as $attr => $value) {
            if ($value !== '') {
                echo esc_attr($attr) . '="' . esc_attr((string)$value) . '" ';
            } else {
                echo esc_attr($attr) . ' ';
            }
        }
    }

    public static function renderPriceSuffix($product, $variant, $scope)
    {
        $priceSuffix = static::getPriceSuffix($product, $variant, $scope);
        if ($priceSuffix) {
            echo '<span class="fct_price_suffix">' . wp_kses_post($priceSuffix) . '</span>';
        }
    }

    public static function getPriceSuffix($product, $variant, $scope, string $default = '', array $context = []): string
    {
        $suffixContext = apply_filters('fluent_cart/product/price_suffix_context', array_merge($context, [
            'product' => $product,
            'variant' => $variant,
            'scope'   => $scope,
        ]));
        return wp_kses_post(apply_filters('fluent_cart/product/price_suffix_atts', $default, $suffixContext));
    }

    /**
     * Block part styles as CSS variables (--{prefix}-{part}-color / -size) from {part}_color and
     * {part}_font_size attributes. A value that is not a plain colour or size is dropped: it lands in a style attribute.
     */
    public static function partStyleVars(array $attributes, string $prefix, array $parts): string
    {
        $vars = '';
        foreach ($parts as $part) {
            $name = '--' . $prefix . '-' . str_replace('_', '-', $part);

            $color = static::cssColor(Arr::get($attributes, $part . '_color', ''));
            if ($color) {
                $vars .= $name . '-color:' . $color . ';';
            }

            $size = (string) Arr::get($attributes, $part . '_font_size', '');
            if (preg_match('/^(\d*\.?\d+(px|em|rem|%|vw|vh)|var\(--wp--preset--font-size--[a-z0-9-]+\))$/', $size)) {
                $vars .= $name . '-size:' . $size . ';';
            }
        }

        return $vars;
    }

    // A hex or theme preset colour, else ''. The value lands in a style attribute.
    public static function cssColor($value): string
    {
        $value = (string) $value;

        return sanitize_hex_color($value) ?: (preg_match('/^var\(--wp--preset--color--[a-z0-9-]+\)$/', $value) ? $value : '');
    }

    // A plain length (px, em, rem or %), else ''. The value lands in a style attribute.
    public static function cssSize($value): string
    {
        $value = (string) $value;

        return preg_match('/^\d*\.?\d+(px|em|rem|%|vw|vh|vmin|vmax|ch|ex)$/', $value) ? $value : '';
    }

    public static function getBlockWrapperAttributes(array $attributes = [])
    {
        if (
            !empty(\WP_Block_Supports::$block_to_render)
            && is_array(\WP_Block_Supports::$block_to_render)
            && !empty(\WP_Block_Supports::$block_to_render['blockName'])
        ) {
            return get_block_wrapper_attributes($attributes);
        }

        ob_start();
        static::renderAtts($attributes);
        return ob_get_clean();
    }

    /**
     * The quick view eye. It lives in app/Views/icons/quick-view.svg, which the block editor
     * imports too, so every quick view trigger draws the same eye. Decorative: the trigger carries the label.
     */
    public static function quickViewIconSvg(): string
    {
        static $svg = null;

        if ($svg === null) {
            $svg = trim((string) file_get_contents(FLUENTCART_PLUGIN_PATH . 'app/Views/icons/quick-view.svg'));
        }

        return $svg;
    }
}
