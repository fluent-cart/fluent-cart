<?php

namespace Tests\Support\Traits;

use FluentCart\Api\ModuleSettings;
use FluentCart\App\App;
use FluentCart\App\Hooks\Handlers\BlockEditors\StockBlock;
use FluentCart\App\Models\Product;
use FluentCart\App\Models\ProductDetail;
use Tests\Support\Factory\ProductFactory;

/**
 * Renders a product block for the current product and finds elements by class.
 */
trait RendersVariantMetaBlocks
{
    protected function renderProductBlock(Product $product, string $blockName, array $attributes = []): string
    {
        $GLOBALS['fct_product'] = Product::query()->with(['detail', 'variants'])->find($product->ID);

        $markup = '<!-- wp:fluent-cart/' . $blockName . ' ' . ($attributes ? wp_json_encode($attributes) . ' ' : '') . '/-->';
        // These render only inside a Buy Section.
        if (in_array($blockName, ['variations', 'variation-price', 'bundle-items', 'quantity'], true)) {
            $markup = '<!-- wp:fluent-cart/buy-section -->' . $markup . '<!-- /wp:fluent-cart/buy-section -->';
        }

        try {
            return do_blocks($markup);
        } finally {
            unset($GLOBALS['fct_product']);
        }
    }

    protected function elementsWithClass(string $html, string $class): \DOMNodeList
    {
        $dom = new \DOMDocument();
        @$dom->loadHTML('<html><body>' . $html . '</body></html>');

        return (new \DOMXPath($dom))->query('//*[contains(concat(" ", @class, " "), " ' . $class . ' ")]');
    }

    protected function createStockedProduct(): Product
    {
        $product = (new ProductFactory())->withDetailAttributes(['manage_stock' => 1])->create();
        ProductDetail::query()->where('post_id', $product->ID)->update(['manage_stock' => 1]);

        return $product;
    }

    // The Stock block exists only with the stock module on, so turn it on and register the block for the call.
    protected function withStockModule(callable $callback)
    {
        $saved = get_option(ModuleSettings::MODULE_SETTINGS_OPTION, []);
        ModuleSettings::saveSettings(array_merge((array) $saved, ['stock_management' => ['active' => 'yes']]));
        ModuleSettings::getAllSettings(false);
        $registered = \WP_Block_Type_Registry::get_instance()->is_registered('fluent-cart/stock');
        if (!$registered) {
            StockBlock::make()->init();
        }

        try {
            return $callback();
        } finally {
            if (!$registered) {
                unregister_block_type('fluent-cart/stock');
            }
            update_option(ModuleSettings::MODULE_SETTINGS_OPTION, $saved, true);
            ModuleSettings::getAllSettings(false);
        }
    }

    // Empties the single product bundle's queue, so a render that loads it shows up. Dev mode needs no built manifest.
    protected function assertRenderLoadsSingleProductStyles(callable $render): void
    {
        $env = App::config()->get('app.env');
        App::config()->set('app.env', 'dev');
        wp_dequeue_script('fluent-cart-single-product-page_1');
        wp_dequeue_style('fluentcart-single-product-css');

        try {
            $render();
        } finally {
            App::config()->set('app.env', $env);
        }

        $this->assertTrue(wp_style_is('fluentcart-single-product-css', 'enqueued'));
    }
}
