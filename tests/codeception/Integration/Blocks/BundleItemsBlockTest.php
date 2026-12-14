<?php

namespace Tests\Integration\Blocks;

use FluentCart\App\Models\ProductDetail;
use FluentCart\App\Models\Product;
use FluentCart\App\Services\Renderer\ProductRenderer;
use lucatume\WPBrowser\TestCase\WPTestCase;
use Tests\Support\Factory\ProductFactory;
use Tests\Support\Traits\RendersVariantMetaBlocks;

/**
 * The Bundle Items block: one bundle list per bundle variant, tagged with its product.
 */
class BundleItemsBlockTest extends WPTestCase
{
    use RendersVariantMetaBlocks;

    public function test_each_bundle_variant_lists_its_own_children_and_only_the_default_is_visible(): void
    {
        $childA = (new ProductFactory())->create(['post_title' => 'Child Alpha'])->variants->first()->id;
        $childB = (new ProductFactory())->create(['post_title' => 'Child Beta'])->variants->first()->id;
        $bundle = (new ProductFactory())->createWithVariants([
            ['variation_title' => 'Small', 'other_info' => ['payment_type' => 'onetime', 'bundle_child_ids' => [$childA]]],
            ['variation_title' => 'Large', 'other_info' => ['payment_type' => 'onetime', 'bundle_child_ids' => [$childB]]],
        ]);
        ProductDetail::query()->where('post_id', $bundle->ID)->update(['variation_type' => 'simple_variations']);
        $variantIds = $bundle->variants->sortBy('serial_index')->pluck('id')->values()->all();

        $roots = $this->elementsWithClass($this->renderProductBlock($bundle, 'bundle-items'), 'fct-bundle-items');

        $this->assertSame(2, $roots->length);
        foreach ($roots as $index => $root) {
            $this->assertSame((string) $bundle->ID, $root->getAttribute('data-product-id'));
            $this->assertSame((string) $variantIds[$index], $root->getAttribute('data-variation-id'));
            $this->assertStringContainsString('fluent-cart-product-variation-content', $root->getAttribute('class'));
            $this->assertSame($index !== 0, strpos($root->getAttribute('class'), 'is-hidden') !== false);
        }
        $this->assertStringContainsString('Child Alpha', $roots->item(0)->textContent);
        $this->assertStringNotContainsString('Child Beta', $roots->item(0)->textContent);
        $this->assertStringContainsString('Child Beta', $roots->item(1)->textContent);
    }

    public function test_a_product_that_is_not_a_bundle_renders_nothing(): void
    {
        $product = (new ProductFactory())->create();

        // The Buy Section's container stays; the block adds nothing to it.
        $container = $this->elementsWithClass($this->renderProductBlock($product, 'bundle-items'), 'fct_buy_section')->item(0);
        $this->assertNotNull($container);
        $this->assertSame('', trim($container->textContent));
        $this->assertSame(0, $container->getElementsByTagName('*')->length);
    }

    public function test_part_styles_go_on_the_root_as_safe_css_variables(): void
    {
        $child = (new ProductFactory())->create()->variants->first()->id;
        $bundle = (new ProductFactory())->createBundle([$child]);

        $root = $this->elementsWithClass($this->renderProductBlock($bundle, 'bundle-items', [
            'title_color'     => '#ff0000',
            'item_font_size'  => '14px',
            'toggle_color'    => 'red;}body{display:none',
            'title_font_size' => '1rem;}body{display:none',
        ]), 'fct-bundle-items')->item(0);

        $style = $root->getAttribute('style');
        $this->assertStringContainsString('--fct-bi-title-color:#ff0000', $style);
        $this->assertStringContainsString('--fct-bi-item-size:14px', $style);
        $this->assertStringNotContainsString('display', $style);
        $this->assertStringNotContainsString('--fct-bi-toggle-color', $style);
        $this->assertStringNotContainsString('--fct-bi-title-size', $style);
    }

    public function test_the_buy_section_bundle_list_keeps_its_markup(): void
    {
        $child = (new ProductFactory())->create()->variants->first()->id;
        // A simple one-time product prints no price block, so the Buy Section needs variations to list a bundle.
        $bundle = (new ProductFactory())->createWithVariants([
            ['other_info' => ['payment_type' => 'onetime', 'bundle_child_ids' => [$child]]],
            ['other_info' => ['payment_type' => 'onetime']],
        ]);
        ProductDetail::query()->where('post_id', $bundle->ID)->update(['variation_type' => 'simple_variations']);
        $variantId = $bundle->variants->sortBy('serial_index')->first()->id;

        ob_start();
        (new ProductRenderer(Product::query()->with(['detail', 'variants'])->find($bundle->ID)))->renderBuySection();
        $html = ob_get_clean();

        $this->assertStringContainsString(
            "        <div class=\"fluent-cart-product-variation-content fct-bundle-products \"\n"
            . "             data-product-id=\"{$bundle->ID}\"\n"
            . "             data-variation-id=\"{$variantId}\"\n"
            . "             data-fluent-cart-collapsibles\n"
            . "        >\n"
            . "            <h4 class=\"fct-bundle-products-title\">",
            $html
        );
        $this->assertStringNotContainsString('fct-bundle-items', $html);
    }

    // Untagged, a variant picker of another product in the same parent would toggle these rows.
    public function test_every_variant_row_of_the_buy_section_and_product_page_names_its_product(): void
    {
        $child = (new ProductFactory())->create()->variants->first()->id;
        $variable = (new ProductFactory())->createWithVariants([
            ['other_info' => ['payment_type' => 'onetime', 'bundle_child_ids' => [$child]]],
            ['payment_type' => 'subscription', 'other_info' => ['payment_type' => 'subscription', 'repeat_interval' => 'monthly', 'times' => 0]],
        ]);
        ProductDetail::query()->where('post_id', $variable->ID)->update(['variation_type' => 'simple_variations']);
        $simple = (new ProductFactory())->createBundle([$child]);

        $render = function (Product $product, string $method) {
            ob_start();
            (new ProductRenderer(Product::query()->with(['detail', 'variants'])->find($product->ID)))->{$method}();
            return ob_get_clean();
        };
        $cases = [
            [$variable, $render($variable, 'renderBuySection'), ['fct-product-item-price', 'fct-product-payment-type', 'fct-bundle-products']],
            [$simple, $render($simple, 'render'), ['fct-bundle-products']],
        ];

        foreach ($cases as [$product, $html, $expectedRows]) {
            $rows = $this->elementsWithClass($html, 'fluent-cart-product-variation-content');
            $classes = '';
            foreach ($rows as $row) {
                $this->assertSame((string) $product->ID, $row->getAttribute('data-product-id'), $row->getAttribute('class'));
                $classes .= ' ' . $row->getAttribute('class') . ' ';
            }
            foreach ($expectedRows as $expectedRow) {
                $this->assertStringContainsString(' ' . $expectedRow . ' ', $classes);
            }
        }
    }
}
