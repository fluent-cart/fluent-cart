<?php

namespace Tests\Integration\Blocks;

use lucatume\WPBrowser\TestCase\WPTestCase;
use Tests\Support\Factory\ProductFactory;
use Tests\Support\Traits\RendersVariantMetaBlocks;

/**
 * Package Description block: product-scoped roots and safe part styles.
 */
class PackageDescriptionBlockTest extends WPTestCase
{
    use RendersVariantMetaBlocks;

    private const UNSAFE = 'red;}body{display:none';

    public function tearDown(): void
    {
        fluent_cart_update_option('shipping_packages', []);
        parent::tearDown();
    }

    public function test_package_roots_name_their_product_and_variation_and_carry_safe_part_styles(): void
    {
        fluent_cart_update_option('shipping_packages', [
            ['slug' => 'box', 'name' => 'Box', 'type' => 'box', 'length' => 20, 'width' => 15, 'height' => 10, 'dimension_unit' => 'cm', 'weight' => 0.2, 'weight_unit' => 'kg', 'is_default' => true],
        ]);
        $physical = ['fulfillment_type' => 'physical', 'other_info' => ['payment_type' => 'onetime', 'package_slug' => 'box', 'weight' => 1, 'weight_unit' => 'kg']];
        $product = (new ProductFactory())->createWithVariants([
            ['variation_title' => 'Small'] + $physical,
            ['variation_title' => 'Large'] + $physical,
        ]);
        $variantIds = $product->variants->sortBy('serial_index')->pluck('id')->values()->all();

        $html = $this->renderProductBlock($product, 'product-package-description', [
            'value_color'     => 'var(--wp--preset--color--primary)',
            'label_font_size' => '14px',
            'label_color'     => self::UNSAFE,
        ]);

        $roots = $this->elementsWithClass($html, 'fct-package-description');
        $this->assertSame(2, $roots->length);
        foreach ($roots as $index => $root) {
            $this->assertSame((string) $product->ID, $root->getAttribute('data-product-id'));
            $this->assertSame((string) $variantIds[$index], $root->getAttribute('data-variation-id'));
            $this->assertSame($index !== 0, strpos($root->getAttribute('class'), 'is-hidden') !== false);

            $style = $root->getAttribute('style');
            $this->assertStringContainsString('--fct-package-value-color:var(--wp--preset--color--primary)', $style);
            $this->assertStringContainsString('--fct-package-label-size:14px', $style);
            $this->assertStringNotContainsString('display', $style);
            $this->assertStringNotContainsString('--fct-package-label-color', $style);
        }
    }

    public function test_a_standalone_block_renders_its_picked_product_not_the_current_one(): void
    {
        fluent_cart_update_option('shipping_packages', [
            ['slug' => 'box', 'name' => 'Box', 'type' => 'box', 'length' => 20, 'width' => 15, 'height' => 10, 'dimension_unit' => 'cm', 'weight' => 0.2, 'weight_unit' => 'kg', 'is_default' => true],
        ]);
        $physical = ['fulfillment_type' => 'physical', 'other_info' => ['payment_type' => 'onetime', 'package_slug' => 'box', 'weight' => 1, 'weight_unit' => 'kg']];
        $current = (new ProductFactory())->createWithVariants([['variation_title' => 'A'] + $physical]);
        $picked = (new ProductFactory())->createWithVariants([['variation_title' => 'B'] + $physical]);

        $attributes = ['inside_product_info' => 'no', 'query_type' => 'custom', 'product_id' => (string) $picked->ID];
        $html = $this->renderProductBlock($current, 'product-package-description', $attributes);
        $roots = $this->elementsWithClass($html, 'fct-package-description');
        $this->assertSame(1, $roots->length);
        $this->assertSame((string) $picked->ID, $roots->item(0)->getAttribute('data-product-id'));

        // Custom mode with nothing picked prints nothing, even on a product page.
        $html = $this->renderProductBlock($current, 'product-package-description', ['inside_product_info' => 'no', 'query_type' => 'custom']);
        $this->assertSame(0, $this->elementsWithClass($html, 'fct-package-description')->length);
    }

    public function test_a_standalone_block_shows_the_picked_variants_package_first(): void
    {
        fluent_cart_update_option('shipping_packages', [
            ['slug' => 'box', 'name' => 'Box', 'type' => 'box', 'length' => 20, 'width' => 15, 'height' => 10, 'dimension_unit' => 'cm', 'weight' => 0.2, 'weight_unit' => 'kg', 'is_default' => true],
        ]);
        $physical = ['fulfillment_type' => 'physical', 'other_info' => ['payment_type' => 'onetime', 'package_slug' => 'box', 'weight' => 1, 'weight_unit' => 'kg']];
        $product = (new ProductFactory())->createWithVariants([
            ['variation_title' => 'Small'] + $physical,
            ['variation_title' => 'Large'] + $physical,
        ]);
        $variantIds = $product->variants->sortBy('serial_index')->pluck('id')->values()->all();

        $html = $this->renderProductBlock($product, 'product-package-description', [
            'inside_product_info' => 'no',
            'query_type'          => 'custom',
            'product_id'          => (string) $product->ID,
            'variant_id'          => (string) $variantIds[1],
        ]);

        $roots = $this->elementsWithClass($html, 'fct-package-description');
        $this->assertSame(2, $roots->length);
        foreach ($roots as $root) {
            $this->assertSame((string) $product->ID, $root->getAttribute('data-product-id'));
            $isPicked = $root->getAttribute('data-variation-id') === (string) $variantIds[1];
            $this->assertSame(!$isPicked, strpos($root->getAttribute('class'), 'is-hidden') !== false);
        }
    }
}
