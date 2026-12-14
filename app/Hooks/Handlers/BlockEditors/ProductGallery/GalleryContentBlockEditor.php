<?php

namespace FluentCart\App\Hooks\Handlers\BlockEditors\ProductGallery;

use FluentCart\App\Hooks\Handlers\BlockEditors\BlockEditor;
use FluentCart\App\Modules\Templating\AssetLoader;
use FluentCart\App\Services\Renderer\ProductRenderer;
use FluentCart\App\Services\Renderer\RenderHelper;
use FluentCart\App\Services\Translations\TransStrings;
use FluentCart\Framework\Support\Arr;

class GalleryContentBlockEditor extends BlockEditor
{
    protected static string $editorName = 'gallery-content';

    public function supports(): array
    {
        return [
            'html'    => false,
            'spacing' => [
                'margin'  => true,
                'padding' => true,
            ],
            'shadow'  => true,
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
            'product_id'      => ['type' => ['string', 'number'], 'default' => ''],
            'enableImageZoom' => ['type' => 'string', 'default' => 'yes'],
            'border_radius'   => ['type' => 'string', 'default' => ''],
            'border_width'    => ['type' => 'string', 'default' => ''],
            'border_color'    => ['type' => 'string', 'default' => ''],
            'bg_color'        => ['type' => 'string', 'default' => ''],
        ];
    }

    public function getScripts(): array
    {
        return [
            [
                'source'       => 'admin/BlockEditor/GalleryContent/GalleryContentBlockEditor.jsx',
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
                'title'       => __('Gallery Content', 'fluent-cart'),
                'description' => __('The main product image or video, with zoom and lightbox.', 'fluent-cart'),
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

        // The gallery CSS reads the variables on the image box and its <img>.
        $style = '';
        foreach (['border_radius' => '--fct-container-radius', 'border_width' => 'border-width'] as $key => $property) {
            $value = RenderHelper::cssSize(Arr::get($shortCodeAttribute, $key, ''));
            // CSS has no percentage border width.
            if ($key === 'border_width' && substr($value, -1) === '%') {
                $value = '';
            }
            $style .= $value ? $property . ':' . $value . ';' : '';
        }
        foreach (['border_color' => '--fct-single-product-border-color', 'bg_color' => 'background-color'] as $key => $property) {
            $value = RenderHelper::cssColor(Arr::get($shortCodeAttribute, $key, ''));
            $style .= $value ? $property . ':' . $value . ';' : '';
        }

        $wrapperAttributes = RenderHelper::getBlockWrapperAttributes(array_filter(['style' => $style]));
        if (Arr::get($shortCodeAttribute, 'enableImageZoom', 'yes') === 'no') {
            $wrapperAttributes .= ' data-enable-zoom="no"';
        }

        ob_start();
        (new ProductRenderer($product))->renderGalleryThumb($wrapperAttributes);
        return ob_get_clean();
    }
}
