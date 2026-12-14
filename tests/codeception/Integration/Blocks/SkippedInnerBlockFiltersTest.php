<?php

namespace Tests\Integration\Blocks;

use FluentCart\App\Models\Product;
use lucatume\WPBrowser\TestCase\WPTestCase;
use Tests\Support\Factory\ProductFactory;

/**
 * Blocks that render their own children still run the filters WordPress runs on every child, once per render.
 */
class SkippedInnerBlockFiltersTest extends WPTestCase
{
    private $seen = [];

    public function setUp(): void
    {
        parent::setUp();
        $this->seen = [];
        $count = function ($stage, $parsed) {
            $name = (string) ($parsed['blockName'] ?? '');
            $this->seen[$name][$stage] = ($this->seen[$name][$stage] ?? 0) + 1;
        };
        // A probe class on every block, as a theme.json style variation would add.
        add_filter('render_block_data', function ($parsed) use ($count) {
            $count('data', $parsed);
            $parsed['attrs']['className'] = trim(($parsed['attrs']['className'] ?? '') . ' fct-probe');
            return $parsed;
        });
        add_filter('render_block_context', function ($context, $parsed) use ($count) {
            $count('context', $parsed);
            return $context;
        }, 10, 2);
        add_filter('render_block', function ($content, $parsed, $block) use ($count) {
            $count('render', $parsed);
            if (strpos((string) ($block->parsed_block['attrs']['className'] ?? ''), 'fct-probe') !== false) {
                $count('probed', $parsed);
            }
            return $content;
        }, 10, 3);
    }

    private function assertEveryBlockFilteredOnce(string $prefix): void
    {
        $blocks = array_filter($this->seen, function ($name) use ($prefix) {
            return preg_match($prefix, $name);
        }, ARRAY_FILTER_USE_KEY);
        $this->assertNotEmpty($blocks);
        foreach ($blocks as $name => $stages) {
            $this->assertSame(['data' => 1, 'context' => 1, 'render' => 1, 'probed' => 1], array_merge(
                ['data' => 0, 'context' => 0, 'render' => 0, 'probed' => 0],
                $stages
            ), $name);
        }
    }

    public function test_every_shop_app_block_gets_the_render_filters(): void
    {
        (new ProductFactory())->create();
        do_blocks('<!-- wp:fluent-cart/products {"enable_filter":true,"live_filter":false,"paginator":"numbers","filters":{"price_range":{"filter_type":"range","label":"Price","enabled":true}}} -->'
            . '<!-- wp:fluent-cart/shopapp-product-action-container --><!-- wp:fluent-cart/shopapp-product-filter-sort-by /--><!-- wp:fluent-cart/shopapp-product-view-switcher /--><!-- /wp:fluent-cart/shopapp-product-action-container -->'
            . '<!-- wp:fluent-cart/shopapp-product-container --><!-- wp:fluent-cart/shopapp-product-filter -->'
            . '<!-- wp:fluent-cart/shopapp-product-filter-search-box /--><!-- wp:fluent-cart/shopapp-product-filter-filters /-->'
            . '<!-- wp:fluent-cart/shopapp-product-filter-button --><!-- wp:fluent-cart/shopapp-product-filter-apply-button /--><!-- wp:fluent-cart/shopapp-product-filter-reset-button /--><!-- /wp:fluent-cart/shopapp-product-filter-button -->'
            . '<!-- /wp:fluent-cart/shopapp-product-filter -->'
            . '<!-- wp:fluent-cart/shopapp-product-loop --><!-- wp:fluent-cart/shopapp-product-title /--><!-- wp:fluent-cart/shopapp-product-price /--><!-- wp:fluent-cart/shopapp-product-buttons /--><!-- /wp:fluent-cart/shopapp-product-loop -->'
            . '<!-- /wp:fluent-cart/shopapp-product-container -->'
            . '<!-- wp:fluent-cart/product-paginator --><!-- wp:fluent-cart/product-paginator-info /--><!-- wp:fluent-cart/product-paginator-number /--><!-- /wp:fluent-cart/product-paginator -->'
            . '<!-- wp:fluent-cart/shopapp-product-no-result --><!-- wp:paragraph --><p>None</p><!-- /wp:paragraph --><!-- /wp:fluent-cart/shopapp-product-no-result -->'
            . '<!-- /wp:fluent-cart/products -->');

        $this->assertEveryBlockFilteredOnce('#^(fluent-cart/(shopapp-|product-paginator)|core/paragraph)#');
        $this->assertArrayHasKey('fluent-cart/shopapp-product-filter-search-box', $this->seen);
        $this->assertArrayHasKey('fluent-cart/product-paginator-number', $this->seen);
    }

    public function test_product_info_and_buy_section_children_get_the_render_filters(): void
    {
        $product = (new ProductFactory())->createWithVariants([['variation_title' => 'One'], ['variation_title' => 'Two']]);
        $GLOBALS['fct_product'] = Product::query()->with(['detail', 'variants'])->find($product->ID);
        $GLOBALS['post'] = get_post($product->ID);
        try {
            do_blocks('<!-- wp:fluent-cart/product-info --><!-- wp:fluent-cart/product-title {"inside_product_info":"yes"} /-->'
                . '<!-- wp:fluent-cart/buy-section {"inside_product_info":"yes"} --><!-- wp:fluent-cart/variations /--><!-- wp:fluent-cart/quantity /--><!-- /wp:fluent-cart/buy-section -->'
                . '<!-- /wp:fluent-cart/product-info -->');
        } finally {
            unset($GLOBALS['fct_product'], $GLOBALS['post']);
        }

        $this->assertEveryBlockFilteredOnce('#^fluent-cart/(product-title|buy-section|variations|quantity)$#');
        $this->assertCount(4, array_intersect_key($this->seen, array_flip(['fluent-cart/product-title', 'fluent-cart/buy-section', 'fluent-cart/variations', 'fluent-cart/quantity'])));
    }
}
