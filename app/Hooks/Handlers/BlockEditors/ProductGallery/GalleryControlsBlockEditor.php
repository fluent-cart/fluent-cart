<?php

namespace FluentCart\App\Hooks\Handlers\BlockEditors\ProductGallery;

use FluentCart\App\Hooks\Handlers\BlockEditors\BlockEditor;
use FluentCart\App\Modules\Templating\AssetLoader;
use FluentCart\App\Services\Renderer\ProductRenderer;
use FluentCart\App\Services\Renderer\RenderHelper;
use FluentCart\App\Services\Translations\TransStrings;
use FluentCart\Framework\Support\Arr;

class GalleryControlsBlockEditor extends BlockEditor
{
    protected static string $editorName = 'gallery-controls';

    public function supports(): array
    {
        return [
            'html'    => false,
            'spacing' => [
                'margin'  => true,
                'padding' => true,
            ],
        ];
    }

    // Inside a Product Gallery only, so ImageGallery.js always has the gallery's container to bind.
    public function ancestor(): array
    {
        return ['fluent-cart/product-gallery'];
    }

    public function useContext()
    {
        return [self::PRODUCT_GALLERY_CONTEXT];
    }

    // Mirror the JS: the editor preview's REST render rejects attributes missing here.
    public function blockAttributes(): array
    {
        return [
            // Editor preview only: the gallery's product.
            'product_id'          => ['type' => ['string', 'number'], 'default' => ''],
            'orientation'         => ['type' => 'string', 'default' => 'horizontal'],
            'scrollableThumbs'    => ['type' => 'string', 'default' => 'no'],
            'maxThumbnails'       => ['type' => 'string', 'default' => ''],
            'thumbnailMode'       => ['type' => 'string', 'default' => 'all'],
            'thumb_size'          => ['type' => 'string', 'default' => ''],
            'gap'                 => ['type' => 'string', 'default' => ''],
            'border_radius'       => ['type' => 'string', 'default' => ''],
            'border_color'        => ['type' => 'string', 'default' => ''],
            'active_border_color' => ['type' => 'string', 'default' => ''],
        ];
    }

    public function getScripts(): array
    {
        return [
            [
                'source'       => 'admin/BlockEditor/GalleryControls/GalleryControlsBlockEditor.jsx',
                'dependencies' => ['wp-blocks', 'wp-components', 'wp-data', 'wp-block-editor', 'wp-element', 'wp-server-side-render', 'wp-hooks']
            ]
        ];
    }

    // The preview is the storefront markup, so it needs the storefront styles.
    public function getStyles(): array
    {
        return [
            'public/single-product/single-product.scss',
        ];
    }

    public function localizeData(): array
    {
        return [
            $this->getLocalizationKey()     => [
                'slug'        => $this->slugPrefix,
                'name'        => static::getEditorName(),
                'title'       => __('Gallery Controls', 'fluent-cart'),
                'description' => __('The product gallery thumbnails.', 'fluent-cart'),
            ],
            'fluent_cart_block_translation' => TransStrings::blockStrings(),
        ];
    }

    public function render(array $shortCodeAttribute, $block = null)
    {
        AssetLoader::loadSingleProductAssetsWithoutReviews();

        $product = $this->containerProduct($shortCodeAttribute, $block, self::PRODUCT_GALLERY_CONTEXT);
        if (!$product) {
            return '';
        }

        $product->loadMissing(['detail', 'variants']);

        // The variables reach each thumbnail; gap sits on the strip itself.
        $style = '';
        foreach (['thumb_size' => '--fct-gallery-thumb-size', 'gap' => 'gap', 'border_radius' => '--fct-container-radius'] as $key => $property) {
            $value = RenderHelper::cssSize(Arr::get($shortCodeAttribute, $key, ''));
            $style .= $value ? $property . ':' . $value . ';' : '';
        }
        foreach (['border_color' => '--fct-single-product-border-color', 'active_border_color' => '--fct-single-product-active-border-color'] as $key => $property) {
            $value = RenderHelper::cssColor(Arr::get($shortCodeAttribute, $key, ''));
            $style .= $value ? $property . ':' . $value . ';' : '';
        }

        $vertical = Arr::get($shortCodeAttribute, 'orientation') === 'vertical';
        $wrapperAttributes = RenderHelper::getBlockWrapperAttributes(array_filter([
            'class' => $vertical ? 'is-vertical' : '',
            'style' => $style,
        ]));
        $wrapperAttributes .= ' data-scrollable-thumbs="' . (Arr::get($shortCodeAttribute, 'scrollableThumbs') === 'yes' ? 'yes' : 'no') . '"';

        $maxThumbnails = Arr::get($shortCodeAttribute, 'maxThumbnails', '');
        $maxThumbnails = $maxThumbnails !== '' ? (int) $maxThumbnails : null;

        ob_start();
        $thumbnailMode = Arr::get($shortCodeAttribute, 'thumbnailMode') === 'by-variants' ? 'by-variants' : 'all';
        (new ProductRenderer($product))->renderGalleryThumbControls($maxThumbnails, $wrapperAttributes, $thumbnailMode);
        return ob_get_clean();
    }
}
