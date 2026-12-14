<?php

namespace FluentCart\App\Hooks\Handlers\BlockEditors;

use FluentCart\App\Hooks\Handlers\ShortCodes\ProductCardShortCode;
use FluentCart\App\Services\Renderer\ProductRenderer;
use FluentCart\App\Services\Renderer\RenderHelper;
use FluentCart\App\Services\Translations\TransStrings;
use FluentCart\Framework\Support\Arr;
use FluentCart\App\Models\Product;
use FluentCart\App\Helpers\Helper;
use FluentCart\App\App;
use FluentCart\Api\StoreSettings;
use FluentCart\App\Modules\Templating\AssetLoader;

class ProductInfoBlockEditor extends BlockEditor
{
    protected static string $editorName = 'product-info';

    public function getScripts(): array
    {
        return [
            [
                'source'       => 'admin/BlockEditor/ProductInfo/ProductInfoBlockEditor.jsx',
                'dependencies' => ['wp-blocks', 'wp-components']
            ]
        ];
    }

    public function getStyles(): array
    {
        return [
            'admin/BlockEditor/ProductInfo/style/product-info-block-editor.scss'
        ];
    }

    public function localizeData(): array
    {
        return [
            $this->getLocalizationKey()     => [
                'slug'              => $this->slugPrefix,
                'name'              => static::getEditorName(),
                'title'             => __('Product Info', 'fluent-cart'),
                'description'       => __('This block will display the product information.', 'fluent-cart'),
                'placeholder_image' => Helper::getProductPlaceholderUrl(),
            ],
            'fluent_cart_block_translation' => TransStrings::blockStrings(),
        ];
    }


    protected function skipInnerBlocks(): bool
    {
        return true;
    }

    public function render(array $shortCodeAttribute, $block = null)
    {
        AssetLoader::loadSingleProductAssetsWithoutReviews();
        AssetLoader::enqueueProductInfoFrontendStyles();

        $queryType = Arr::get($shortCodeAttribute, 'query_type', 'default');
        $product = null;
        if ($queryType === 'default') {
            $product = fluent_cart_get_current_product();
            $product && setup_postdata($product->ID);
        } else {
            $productId = Arr::get($shortCodeAttribute, 'product_id', false);
            if ($productId) {
                $product = Product::query()->with(['detail', 'variants'])->find($productId);
                if ($product) {
                    setup_postdata($product->ID);
                }
            }
        }

        if (!$product) {
            return '';
        }

        do_action('fluent_cart/advanced_variation/enqueue_assets');

        $innerBlocksContent = '';
        if ($block instanceof \WP_Block && !empty($block->inner_blocks)) {
            $innerBlocksContent = RenderHelper::renderWithSharedTitle($product->ID, function () use ($block) {
                $html = '<div class="product-info-block-wrapper">';
                foreach ($block->inner_blocks as $inner_block) {
                    if (isset($inner_block->parsed_block)) {
                        $html .= '<div class="product-info-child-block">';
                        $html .= RenderHelper::filterInnerBlock($inner_block, $block)->render();
                        $html .= '</div>';
                    }
                }
                return $html . '</div>';
            });
        }

        if ($queryType === 'custom') {
            wp_reset_postdata();
        }

        return $innerBlocksContent;
    }


}
