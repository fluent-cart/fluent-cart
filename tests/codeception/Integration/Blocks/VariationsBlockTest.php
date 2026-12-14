<?php

namespace Tests\Integration\Blocks;

use FluentCart\Api\ModuleSettings;
use FluentCart\App\Helpers\Helper;
use FluentCart\App\Models\AttributeGroup;
use FluentCart\App\Models\AttributeTerm;
use FluentCart\App\Models\ProductDetail;
use FluentCart\App\Services\AdvancedVariationService;
use lucatume\WPBrowser\TestCase\WPTestCase;
use Tests\Support\Factory\ProductFactory;
use Tests\Support\Traits\RendersVariantMetaBlocks;

/**
 * The Variations block: the Buy Section's picker, inside the section's container that SingleProduct.js runs.
 */
class VariationsBlockTest extends WPTestCase
{
    use RendersVariantMetaBlocks;

    public function test_simple_variations_render_their_buttons_on_a_picker_root_of_the_product(): void
    {
        $product = (new ProductFactory())->withDetailAttributes(['variation_type' => Helper::PRODUCT_TYPE_SIMPLE_VARIATION])
            ->createWithVariants([['variation_title' => 'Small'], ['variation_title' => 'Large']]);

        $html = $this->renderProductBlock($product, 'variations');
        $root = $this->elementsWithClass($html, 'fct-product-variations-block')->item(0);

        $this->assertSame((string) $product->ID, $root->getAttribute('data-product-id'));
        // The Buy Section's container is the picker root; a second one would bind the JS twice.
        $this->assertFalse($root->hasAttribute('data-fluent-cart-product-pricing-section'));
        $this->assertTrue($root->parentNode->hasAttribute('data-fluent-cart-product-pricing-section'));
        $this->assertSame(2, $this->elementsWithClass($html, 'fct-product-variant-item')->length);
        $this->assertSame(0, $this->elementsWithClass($html, 'fct-product-tab')->length);
    }

    public function test_payment_types_grouped_by_type_render_the_tabs_above_the_buttons(): void
    {
        $product = (new ProductFactory())->withDetailAttributes([
            'variation_type' => Helper::PRODUCT_TYPE_SIMPLE_VARIATION,
            'other_info'     => ['group_pricing_by' => 'payment_type'],
        ])->createWithVariants([
            ['variation_title' => 'Once'],
            [
                'variation_title' => 'Monthly',
                'payment_type'    => 'subscription',
                'other_info'      => ['payment_type' => 'subscription', 'repeat_interval' => 'monthly', 'times' => 0],
            ],
        ]);

        $html = $this->renderProductBlock($product, 'variations');

        $this->assertSame(1, $this->elementsWithClass($html, 'fct-product-tab')->length);
        $this->assertSame(2, $this->elementsWithClass($html, 'fct-product-tab-nav-item')->length);
        $this->assertSame(2, $this->elementsWithClass($html, 'fct-product-variant-item')->length);
    }

    public function test_an_advanced_product_renders_the_advanced_selector(): void
    {
        $product = (new ProductFactory())->withDetailAttributes(['variation_type' => Helper::PRODUCT_TYPE_ADVANCE_VARIATION])->create();
        $group = AttributeGroup::query()->create(['title' => 'Colour', 'slug' => 'colour-variations-block']);
        $terms = array_map(function ($title) use ($group) {
            return (int) AttributeTerm::query()->create(['group_id' => (int) $group->id, 'title' => $title, 'slug' => strtolower($title) . '-variations-block'])->id;
        }, ['Red', 'Blue']);
        AdvancedVariationService::syncVariantOption($product->ID, ['options' => [['group_id' => (int) $group->id, 'variants' => $terms]]]);

        $html = $this->renderProductBlock($product, 'variations');
        $wrap = $this->elementsWithClass($html, 'fct-advanced-variation-wrap')->item(0);

        $this->assertNotNull($wrap);
        $this->assertSame((string) $product->ID, $wrap->getAttribute('data-product-id'));
        $this->assertSame('fct-product-variations-block', explode(' ', $wrap->parentNode->getAttribute('class'))[0]);
        $this->assertSame(0, $this->elementsWithClass($html, 'fct-product-variant-item')->length);
    }

    public function productStockCases(): array
    {
        return [
            'stock module on'  => ['yes', 'out-of-stock'],
            'stock module off' => ['no', 'in-stock'],
        ];
    }

    // The picker root has no Buy Now button to carry product stock, so each variant carries it.
    /** @dataProvider productStockCases */
    public function test_a_product_out_of_stock_marks_every_variant_out_of_stock_on_both_pickers($moduleActive, $expected): void
    {
        $outOfStock = ['manage_stock' => 1, 'stock_availability' => Helper::OUT_OF_STOCK];
        $simple = (new ProductFactory())->withDetailAttributes(['variation_type' => Helper::PRODUCT_TYPE_SIMPLE_VARIATION] + $outOfStock)
            ->createWithVariants([['variation_title' => 'Small'], ['variation_title' => 'Large']]);
        $advanced = (new ProductFactory())->withDetailAttributes(['variation_type' => Helper::PRODUCT_TYPE_ADVANCE_VARIATION] + $outOfStock)->create();
        $group = AttributeGroup::query()->create(['title' => 'Size', 'slug' => 'size-variations-block-stock']);
        $terms = array_map(function ($title) use ($group) {
            return (int) AttributeTerm::query()->create(['group_id' => (int) $group->id, 'title' => $title, 'slug' => strtolower($title) . '-variations-block-stock'])->id;
        }, ['S', 'L']);
        AdvancedVariationService::syncVariantOption($advanced->ID, ['options' => [['group_id' => (int) $group->id, 'variants' => $terms]]]);

        $modules = ModuleSettings::getAllSettings(false);
        ModuleSettings::saveSettings(['stock_management' => ['active' => $moduleActive]] + $modules);
        ModuleSettings::getAllSettings(false);
        try {
            $buttons = $this->elementsWithClass($this->renderProductBlock($simple, 'variations'), 'fct-product-variant-item');
            $wrap = $this->elementsWithClass($this->renderProductBlock($advanced, 'variations'), 'fct-advanced-variation-wrap')->item(0);
        } finally {
            ModuleSettings::saveSettings($modules);
            ModuleSettings::getAllSettings(false);
        }

        $this->assertSame([$expected, $expected], array_map(function ($button) {
            return $button->getAttribute('data-item-stock');
        }, iterator_to_array($buttons)));
        $variantData = json_decode($wrap->getAttribute('data-variant-data'), true);
        $this->assertNotEmpty($variantData);
        $this->assertSame([$expected], array_values(array_unique(array_column($variantData, 'stock'))));
    }

    public function test_a_simple_product_with_one_variant_renders_nothing(): void
    {
        $product = (new ProductFactory())->create();

        $html = $this->renderProductBlock($product, 'variations');

        $this->assertSame(0, $this->elementsWithClass($html, 'fct-product-variations-block')->length);
        $this->assertStringNotContainsString('data-fluent-cart-product-variant', $html);
    }

    public function test_part_styles_go_on_the_root_as_safe_css_variables(): void
    {
        $product = (new ProductFactory())->withDetailAttributes(['variation_type' => Helper::PRODUCT_TYPE_SIMPLE_VARIATION])
            ->createWithVariants([['variation_title' => 'Small'], ['variation_title' => 'Large']]);

        $root = $this->elementsWithClass($this->renderProductBlock($product, 'variations', [
            'selected_bg_color' => '#ff0000',
            'button_font_size'  => '14px',
            'tab_active_color'  => 'var(--wp--preset--color--primary)',
            'button_color'      => 'red;}body{display:none',
            'label_font_size'   => '1rem;}body{display:none',
        ]), 'fct-product-variations-block')->item(0);

        $style = $root->getAttribute('style');
        $this->assertStringContainsString('--fct-vb-selected-bg-color:#ff0000', $style);
        $this->assertStringContainsString('--fct-vb-button-size:14px', $style);
        $this->assertStringContainsString('--fct-vb-tab-active-color:var(--wp--preset--color--primary)', $style);
        $this->assertStringNotContainsString('display', $style);
        $this->assertStringNotContainsString('--fct-vb-button-color', $style);
        $this->assertStringNotContainsString('--fct-vb-label-size', $style);
    }

    // WordPress dequeues what an empty block render queued, so this renders a picker.
    public function test_render_loads_the_single_product_and_advanced_selector_assets(): void
    {
        $product = (new ProductFactory())->withDetailAttributes(['variation_type' => Helper::PRODUCT_TYPE_SIMPLE_VARIATION])
            ->createWithVariants([['variation_title' => 'Small'], ['variation_title' => 'Large']]);
        $advancedAssets = did_action('fluent_cart/advanced_variation/enqueue_assets');

        $this->assertRenderLoadsSingleProductStyles(function () use ($product) {
            $this->renderProductBlock($product, 'variations');
        });
        // Once for the Buy Section around it, once for the block.
        $this->assertSame($advancedAssets + 2, did_action('fluent_cart/advanced_variation/enqueue_assets'));
    }
}
