<?php

namespace Tests\Integration\Blocks;

use FluentCart\Api\ModuleSettings;
use FluentCart\App\Models\AttributeGroup;
use FluentCart\App\Models\AttributeRelation;
use FluentCart\App\Models\AttributeTerm;
use FluentCart\App\Models\ProductDetail;
use FluentCart\App\Models\ProductVariation;
use FluentCart\App\Services\Renderer\AdvancedVariationRenderer;
use FluentCart\App\Services\Renderer\ProductRenderer;
use Tests\Support\Factory\ProductFactory;
use lucatume\WPBrowser\TestCase\WPTestCase;

/**
 * The Quantity cap each variant carries, in the advanced selector's variant data
 * and on the simple variation buttons. Checkout caps only when the stock module,
 * the product and the variant all manage stock.
 */
class AdvancedVariationStockDataTest extends WPTestCase
{
    public function tearDown(): void
    {
        parent::tearDown();
        ModuleSettings::getAllSettings(false); // the option rolled back; drop the static copy
    }

    public function stockCases(): array
    {
        $unlimited = ['S' => 'unlimited', 'M' => 'unlimited', 'L' => 'unlimited'];
        return [
            'all managed'           => ['yes', 1, ['S' => 2, 'M' => 0, 'L' => 'unlimited']],
            'stock module off'      => ['no', 1, $unlimited],
            'product not managed'   => ['yes', 0, $unlimited],
        ];
    }

    /** @dataProvider stockCases */
    public function test_variant_stock_cap_follows_the_checkout_rule($moduleActive, $productManaged, $expected): void
    {
        $modules = ModuleSettings::getAllSettings(false);
        $modules['stock_management']['active'] = $moduleActive;
        ModuleSettings::saveSettings($modules);
        ModuleSettings::getAllSettings(false);

        $product = (new ProductFactory())->createWithVariants([['variation_title' => 'S'], ['variation_title' => 'M'], ['variation_title' => 'L']]);
        $size = AttributeGroup::query()->create(['title' => 'Size', 'slug' => 'size-' . wp_generate_password(6, false)]);
        $stock = ['S' => [1, 2], 'M' => [1, 0], 'L' => [0, 7]]; // [manage_stock, available]
        $termIds = [];
        $titleById = [];
        foreach ($product->variants->values() as $index => $variant) {
            $title = ['S', 'M', 'L'][$index];
            $titleById[$variant->id] = $title;
            ProductVariation::query()->where('id', $variant->id)->update(['manage_stock' => $stock[$title][0], 'available' => $stock[$title][1]]);
            $term = AttributeTerm::query()->create(['title' => $title, 'slug' => 'size-' . strtolower($title) . '-' . $size->id, 'group_id' => $size->id]);
            AttributeRelation::query()->create(['group_id' => $size->id, 'term_id' => $term->id, 'object_id' => $variant->id]);
            $termIds[] = $term->id;
        }
        $detail = ProductDetail::query()->where('post_id', $product->ID)->first();
        $detail->variation_type = 'advanced_variations';
        $detail->manage_stock = $productManaged;
        $detail->other_info = ['attribute_config' => [['group_id' => $size->id, 'variants' => $termIds]]];
        $detail->save();
        $product->load('detail', 'variants');

        ob_start();
        (new AdvancedVariationRenderer($product))->render();
        $html = ob_get_clean();

        $this->assertSame(1, preg_match('/data-variant-data="([^"]+)"/', $html, $match));
        $variantData = json_decode(html_entity_decode($match[1]), true);
        $this->assertSame($expected, array_column($variantData, 'available_stock', 'title'));

        $product->load('detail', 'variants');
        ob_start();
        (new ProductRenderer($product))->renderVariants();
        $html = ob_get_clean();

        preg_match_all('/data-cart-id="(\d+)"[^>]*?data-available-stock="([^"]*)"/s', $html, $buttons, PREG_SET_ORDER);
        $simple = [];
        foreach ($buttons as $button) {
            $simple[$titleById[$button[1]]] = $button[2];
        }
        ksort($simple);
        $this->assertSame(array_map('strval', ['L' => $expected['L'], 'M' => $expected['M'], 'S' => $expected['S']]), $simple);
    }
}
