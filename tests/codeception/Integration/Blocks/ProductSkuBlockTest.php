<?php

namespace Tests\Integration\Blocks;

use lucatume\WPBrowser\TestCase\WPTestCase;
use Tests\Support\Factory\ProductFactory;
use Tests\Support\Traits\RendersVariantMetaBlocks;

/**
 * Product SKU block: product-scoped roots and safe part styles.
 */
class ProductSkuBlockTest extends WPTestCase
{
    use RendersVariantMetaBlocks;

    private const UNSAFE = 'red;}body{display:none';

    public function test_sku_roots_name_their_product_and_variation_and_carry_safe_part_styles(): void
    {
        $product = (new ProductFactory())->createWithVariants([
            ['variation_title' => 'Small', 'sku' => 'TEE-S'],
            ['variation_title' => 'Large', 'sku' => 'TEE-L'],
        ]);
        $variantIds = $product->variants->sortBy('serial_index')->pluck('id')->values()->all();

        $html = $this->renderProductBlock($product, 'product-sku', [
            'label_color'     => '#ff0000',
            'value_font_size' => '18px',
            'value_color'     => self::UNSAFE,
            'label_font_size' => '1rem;}body{display:none',
        ]);

        $roots = $this->elementsWithClass($html, 'fct-product-sku');
        $this->assertSame(2, $roots->length);
        foreach ($roots as $index => $root) {
            $this->assertSame((string) $product->ID, $root->getAttribute('data-product-id'));
            $this->assertSame((string) $variantIds[$index], $root->getAttribute('data-variation-id'));
            $this->assertStringContainsString('fluent-cart-product-variation-content', $root->getAttribute('class'));
        }

        $style = $this->elementsWithClass($html, 'fct-product-sku-info')->item(0)->getAttribute('style');
        $this->assertStringContainsString('--fct-sku-label-color:#ff0000', $style);
        $this->assertStringContainsString('--fct-sku-value-size:18px', $style);
        $this->assertStringNotContainsString('display', $style);
        $this->assertStringNotContainsString('--fct-sku-value-color', $style);
        $this->assertStringNotContainsString('--fct-sku-label-size', $style);
    }

    public function test_a_standalone_sku_loads_the_stylesheet_its_part_styles_need(): void
    {
        // WordPress drops what an empty block enqueued, so the product needs a SKU.
        $product = (new ProductFactory())->createWithVariants([['sku' => 'TEE-S']]);

        $this->assertRenderLoadsSingleProductStyles(function () use ($product) {
            $this->renderProductBlock($product, 'product-sku');
        });
    }

    public function test_a_standalone_sku_renders_the_picked_product_and_nothing_without_one(): void
    {
        $product = (new ProductFactory())->createWithVariants([['sku' => 'TEE-S']]);
        unset($GLOBALS['fct_product']);

        $picked = do_blocks('<!-- wp:fluent-cart/product-sku {"query_type":"custom","inside_product_info":"no","product_id":"' . $product->ID . '"} /-->');
        $roots = $this->elementsWithClass($picked, 'fct-product-sku');
        $this->assertSame(1, $roots->length);
        $this->assertSame((string) $product->ID, $roots->item(0)->getAttribute('data-product-id'));
        $this->assertStringContainsString('TEE-S', $picked);

        $none = do_blocks('<!-- wp:fluent-cart/product-sku {"query_type":"custom","inside_product_info":"no"} /-->');
        $this->assertSame('', trim($none));
    }

    public function test_a_standalone_sku_with_a_picked_variation_shows_that_variations_sku(): void
    {
        $product = (new ProductFactory())->createWithVariants([
            ['variation_title' => 'Small', 'sku' => 'TEE-S'],
            ['variation_title' => 'Large', 'sku' => 'TEE-L'],
        ]);
        $variantIds = $product->variants->sortBy('serial_index')->pluck('id')->values()->all();
        unset($GLOBALS['fct_product']);

        $html = do_blocks('<!-- wp:fluent-cart/product-sku {"query_type":"custom","inside_product_info":"no","product_id":"' . $product->ID . '","variant_id":"' . $variantIds[1] . '"} /-->');

        // The pinned SKU is one element; the storefront script updates it when a picker of the same product switches.
        $roots = $this->elementsWithClass($html, 'fct-product-sku');
        $this->assertSame(1, $roots->length);
        $this->assertSame((string) $product->ID, $roots->item(0)->getAttribute('data-product-id'));
        $this->assertStringContainsString('TEE-L', $html);
        $this->assertStringNotContainsString('TEE-S', $html);
    }

    public function test_a_standalone_sku_on_a_variation_without_a_sku_keeps_a_hidden_element_to_fill_in_later(): void
    {
        $product = (new ProductFactory())->createWithVariants([
            ['variation_title' => 'Small', 'sku' => ''],
            ['variation_title' => 'Large', 'sku' => 'TEE-L'],
        ]);
        $emptyId = $product->variants->sortBy('serial_index')->first()->id;
        unset($GLOBALS['fct_product']);

        $standalone = do_blocks('<!-- wp:fluent-cart/product-sku {"query_type":"custom","inside_product_info":"no","product_id":"' . $product->ID . '","variant_id":"' . $emptyId . '"} /-->');
        $roots = $this->elementsWithClass($standalone, 'fct-product-sku');
        $this->assertSame(1, $roots->length);
        $this->assertSame((string) $product->ID, $roots->item(0)->getAttribute('data-product-id'));
        $this->assertStringContainsString('display:none', $roots->item(0)->getAttribute('style'));
        $this->assertSame(1, $this->elementsWithClass($standalone, 'fct-product-sku__value')->length);

        $inside = $this->renderProductBlock($product, 'product-sku', ['inside_product_info' => 'yes', 'variant_id' => (string) $emptyId]);
        $this->assertSame('', trim($inside));
    }

    public function test_a_sku_inside_a_parent_uses_the_parents_product_not_its_own_pick(): void
    {
        $current = (new ProductFactory())->createWithVariants([['sku' => 'CURRENT-1']]);
        $other = (new ProductFactory())->createWithVariants([['sku' => 'OTHER-1']]);

        $html = $this->renderProductBlock($current, 'product-sku', [
            'inside_product_info' => 'yes',
            'query_type'          => 'custom',
            'product_id'          => (string) $other->ID,
        ]);

        $this->assertStringContainsString('CURRENT-1', $html);
        $this->assertStringNotContainsString('OTHER-1', $html);
    }
}
