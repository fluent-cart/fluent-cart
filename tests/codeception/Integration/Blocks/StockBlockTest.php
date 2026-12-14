<?php

namespace Tests\Integration\Blocks;

use FluentCart\App\Models\ProductDetail;
use lucatume\WPBrowser\TestCase\WPTestCase;
use Tests\Support\Factory\ProductFactory;
use Tests\Support\Traits\RendersVariantMetaBlocks;

/**
 * Stock block: product-scoped root and safe state colours.
 */
class StockBlockTest extends WPTestCase
{
    use RendersVariantMetaBlocks;

    private const UNSAFE = 'red;}body{display:none';

    public function test_stock_root_names_its_product(): void
    {
        $product = $this->createStockedProduct();

        $html = $this->withStockModule(function () use ($product) {
            return $this->renderProductBlock($product, 'stock');
        });

        // The JS matches a badge to its product through this id; without it another product's switch rewrites the badge.
        $root = $this->elementsWithClass($html, 'fct-product-stock')->item(0);
        $this->assertSame((string) $product->ID, $root->getAttribute('data-product-id'));
    }

    public function test_stock_wrapper_carries_safe_state_colours(): void
    {
        $product = $this->createStockedProduct();

        $html = $this->withStockModule(function () use ($product) {
            return $this->renderProductBlock($product, 'stock', [
                'in_stock_color'     => '#00aa00',
                'status_font_size'   => '16px',
                'out_of_stock_color' => self::UNSAFE,
            ]);
        });

        // The block wrapper sits inside the root and also carries the fct-product-stock class.
        $style = $this->elementsWithClass($html, 'fct-product-stock')->item(1)->getAttribute('style');
        $this->assertStringContainsString('--fct-stock-in-stock-color:#00aa00', $style);
        $this->assertStringContainsString('--fct-stock-status-size:16px', $style);
        $this->assertStringNotContainsString('display', $style);
        $this->assertStringNotContainsString('--fct-stock-out-of-stock-color', $style);
    }

    public function test_a_standalone_stock_renders_the_picked_product_and_nothing_without_one(): void
    {
        $product = $this->createStockedProduct();
        $other = $this->createStockedProduct();
        $render = function (array $attributes) {
            return do_blocks('<!-- wp:fluent-cart/stock ' . wp_json_encode($attributes) . ' /-->');
        };

        $html = $this->withStockModule(function () use ($product, $render) {
            return [
                'picked' => $render(['query_type' => 'custom', 'product_id' => (string) $product->ID, 'inside_product_info' => 'no']),
                'none'   => $render(['query_type' => 'custom', 'product_id' => '', 'inside_product_info' => 'no']),
            ];
        });
        $this->assertSame((string) $product->ID, $this->elementsWithClass($html['picked'], 'fct-product-stock')->item(0)->getAttribute('data-product-id'));
        $this->assertSame('', trim($html['none']));

        // Inside a parent the parent's product wins over a stale picked id.
        $inside = $this->withStockModule(function () use ($product, $other) {
            return $this->renderProductBlock($product, 'stock', ['product_id' => (string) $other->ID, 'inside_product_info' => 'yes']);
        });
        $this->assertSame((string) $product->ID, $this->elementsWithClass($inside, 'fct-product-stock')->item(0)->getAttribute('data-product-id'));
    }

    public function test_a_standalone_stock_starts_on_the_picked_variant(): void
    {
        $product = (new ProductFactory())->createWithVariants([
            ['variation_title' => 'Open', 'serial_index' => 0],
            ['variation_title' => 'Sold', 'serial_index' => 1, 'manage_stock' => 1, 'available' => 0, 'stock_status' => 'out-of-stock'],
        ]);
        ProductDetail::query()->where('post_id', $product->ID)->update(['manage_stock' => 1]);
        $soldId = $product->variants->firstWhere('variation_title', 'Sold')->id;

        $html = $this->withStockModule(function () use ($product, $soldId) {
            return do_blocks('<!-- wp:fluent-cart/stock ' . wp_json_encode([
                'query_type' => 'custom', 'product_id' => (string) $product->ID,
                'variant_id' => (string) $soldId, 'inside_product_info' => 'no',
            ]) . ' /-->');
        });

        $root = $this->elementsWithClass($html, 'fct-product-stock')->item(0);
        $this->assertSame((string) $product->ID, $root->getAttribute('data-product-id'));
        $this->assertStringContainsString('out-of-stock', $root->getAttribute('class'));
    }

    public function test_a_picked_bundle_variation_is_judged_by_its_own_children(): void
    {
        $factory = new ProductFactory();
        $soldChild = $factory->create()->variants->first();
        $soldChild->update(['manage_stock' => 1, 'available' => 0, 'stock_status' => 'out-of-stock']);
        $okChild = $factory->create()->variants->first();
        $okChild->update(['manage_stock' => 1, 'available' => 5, 'stock_status' => 'in-stock']);

        $bundle = $factory->createWithVariants([
            ['variation_title' => 'Default', 'other_info' => ['payment_type' => 'onetime', 'bundle_child_ids' => [$soldChild->id]]],
            ['variation_title' => 'Picked', 'other_info' => ['payment_type' => 'onetime', 'bundle_child_ids' => [$okChild->id]]],
        ]);
        $pickedId = $bundle->variants->firstWhere('variation_title', 'Picked')->id;
        $defaultId = $bundle->variants->firstWhere('variation_title', 'Default')->id;
        ProductDetail::query()->where('post_id', $bundle->ID)->update([
            'manage_stock' => 1, 'stock_availability' => 'in-stock', 'default_variation_id' => $defaultId, 'other_info' => ['is_bundle_product' => 'yes'],
        ]);

        $render = function ($variantId) use ($bundle) {
            return $this->withStockModule(function () use ($bundle, $variantId) {
                return do_blocks('<!-- wp:fluent-cart/stock ' . wp_json_encode([
                    'query_type' => 'custom', 'product_id' => (string) $bundle->ID,
                    'variant_id' => (string) $variantId, 'inside_product_info' => 'no',
                ]) . ' /-->');
            });
        };

        $picked = $this->elementsWithClass($render($pickedId), 'fct-product-stock')->item(0);
        $default = $this->elementsWithClass($render($defaultId), 'fct-product-stock')->item(0);
        $this->assertNotNull($picked);
        $this->assertStringContainsString('in-stock', $picked->getAttribute('class'));
        $this->assertStringContainsString('out-of-stock', $default->getAttribute('class'));
    }

    public function test_a_standalone_stock_loads_the_stylesheet_its_state_styles_need(): void
    {
        $product = $this->createStockedProduct();

        $this->withStockModule(function () use ($product) {
            $this->assertRenderLoadsSingleProductStyles(function () use ($product) {
                $this->renderProductBlock($product, 'stock');
            });
        });
    }
}
