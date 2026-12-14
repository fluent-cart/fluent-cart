<?php

namespace FluentCart\App\Hooks\Handlers\BlockEditors;

use FluentCart\App\Hooks\Handlers\ShortCodes\ProductCardShortCode;
use FluentCart\App\Modules\Templating\AssetLoader;
use FluentCart\App\Services\Renderer\ProductRenderer;
use FluentCart\App\Services\Translations\TransStrings;
use FluentCart\App\Vite;
use FluentCart\Framework\Support\Arr;
use FluentCart\App\Models\Product;
use FluentCart\App\Helpers\Helper;
use FluentCart\App\App;
use FluentCart\Api\StoreSettings;

class ProductGalleryBlockEditor extends BlockEditor
{
    protected static string $editorName = 'product-gallery';

    public function getScripts(): array
    {
        return [
            [
                'source'       => 'admin/BlockEditor/ProductGallery/ProductGalleryBlockEditor.jsx',
                'dependencies' => ['wp-blocks', 'wp-components']
            ]
        ];
    }

    public function getStyles(): array
    {
        return [
            'admin/BlockEditor/ProductGallery/style/product-gallery-block-editor.scss'
        ];
    }

    public function localizeData(): array
    {
        return [
            $this->getLocalizationKey()     => [
                'slug'              => $this->slugPrefix,
                'name'              => static::getEditorName(),
                'title'             => __('Product Gallery', 'fluent-cart'),
                'description'       => __('This block will display the product gallery.', 'fluent-cart'),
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

        $product = null;
        $insideProductInfo = Arr::get($shortCodeAttribute, 'inside_product_info', 'no');
        $queryType = Arr::get($shortCodeAttribute, 'query_type', 'default');
        $enableImageZoom = Arr::get($shortCodeAttribute, 'enableImageZoom', 'yes');
        
        if ($insideProductInfo === 'yes' || $queryType === 'default') {
            $product = fluent_cart_get_current_product();

        } else {
            $productId = Arr::get($shortCodeAttribute, 'product_id', false);
            if ($productId) {
                $product = Product::query()->with(['variants'])->find($productId);
            }
        }

        if (!$product) {
            return '';
        }
        // import xzoom
//        Vite::enqueueStaticScript(
//            'fluentcart-zoom-js',
//            'public/lib/xzoom/xzoom.js',
//            []
//        );
//        Vite::enqueueStaticStyle(
//            'fluentcart-zoom-css',
//            'public/lib/xzoom/xzoom.css',
//        );
//
//        wp_enqueue_style(
//            'fluentcart-single-product',
//            Vite::getAssetUrl('public/single-product/single-product.scss'),
//            [],
//            ''
//        );
//
//
//        Vite::enqueueStyle(
//            'fluentcart-add-to-cart-btn-css',
//            'public/buttons/add-to-cart/style/style.scss'
//        );
//        Vite::enqueueStyle(
//            'fluentcart-direct-checkout-btn-css',
//            'public/buttons/direct-checkout/style/style.scss'
//        );

        $thumbPosition = Arr::get($shortCodeAttribute, 'thumbPosition', 'bottom');
        if (!in_array($thumbPosition, ['bottom', 'top', 'left', 'right'], true)) {
            $thumbPosition = 'bottom';
        }
        $scrollableThumbs = Arr::get($shortCodeAttribute, 'scrollableThumbs', 'no');
        if (!in_array($scrollableThumbs, ['yes', 'no'], true)) {
            $scrollableThumbs = 'no';
        }
        $maxThumbnails = Arr::get($shortCodeAttribute, 'maxThumbnails', '');
        $maxThumbnails = $maxThumbnails !== '' ? (int) $maxThumbnails : null;

        $renderer = new ProductRenderer($product);
        ob_start();
        // With inner blocks they are the layout, so the gallery's own layout settings do not apply.
        if ($block instanceof \WP_Block && !empty($block->inner_blocks)) {
            if ($renderer->canRenderGallery()) {
                $renderer->renderGalleryWrapperStart([
                    'thumb_position' => '',
                    // Zoom is each Gallery Content's own setting here.
                    'media_data'     => true,
                ]);
                echo $this->renderChildren($product, $block, [self::PRODUCT_GALLERY_CONTEXT => (int) $product->ID], 'product_gallery'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- rendered blocks
                $renderer->renderGalleryWrapperEnd();
            }
            return ob_get_clean();
        }

        $renderer->renderGallery([
            'thumbnail_mode'    => Arr::get($shortCodeAttribute, 'thumbnailMode') === 'by-variants' ? 'by-variants' : 'all',
            'thumb_position'    => $thumbPosition,
            'scrollable_thumbs' => $scrollableThumbs,
            'max_thumbnails'    => $maxThumbnails,
            'enable_zoom'       => $enableImageZoom === 'no' ? 'no' : 'yes',
        ]);
        return ob_get_clean();
    }


}
