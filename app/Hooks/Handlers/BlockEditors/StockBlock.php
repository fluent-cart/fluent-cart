<?php

namespace FluentCart\App\Hooks\Handlers\BlockEditors;

use FluentCart\App\Helpers\Helper;
use FluentCart\App\Modules\Templating\AssetLoader;
use FluentCart\App\Services\Renderer\ProductRenderer;
use FluentCart\App\Services\Renderer\RenderHelper;
use FluentCart\App\Services\Translations\TransStrings;
use FluentCart\Framework\Support\Arr;

class StockBlock extends BlockEditor
{
    protected static string $editorName = 'stock';

    public function supports(): array
    {
        return [
            'html'                 => false,
            'align'                => ['left', 'center', 'right'],
            'typography'           => [
                'fontSize'   => true,
                'lineHeight' => true
            ],
            'color'                => [
                'text' => true,
            ],
            'spacing'              => [
                'margin'  => true,
                'padding' => true,
            ],
            '__experimentalBorder' => [
                'color'  => true,
                'radius' => true,
                'style'  => true,
                'width'  => true,
            ],
            'shadow'               => true,
        ];
    }

    // Mirror the JS: the editor preview's REST render rejects attributes missing here.
    public function blockAttributes(): array
    {
        return [
            'product_id'          => ['type' => ['string', 'number'], 'default' => ''],
            'variant_id'          => ['type' => 'string', 'default' => ''],
            'query_type'          => ['type' => 'string', 'default' => 'default'],
            'inside_product_info' => ['type' => 'string', 'default' => '-'],
            'in_stock_color'      => ['type' => 'string', 'default' => ''],
            'out_of_stock_color'  => ['type' => 'string', 'default' => ''],
            'status_font_size'    => ['type' => 'string', 'default' => ''],
        ];
    }

    public function getScripts(): array
    {
        return [
            [
                'source'       => 'admin/BlockEditor/Stock/StockBlock.jsx',
                'dependencies' => ['wp-blocks', 'wp-components', 'wp-data', 'wp-block-editor', 'wp-element', 'wp-server-side-render']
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
                'slug'              => $this->slugPrefix,
                'name'              => static::getEditorName(),
                'title'             => __('Stock', 'fluent-cart'),
                'description'       => __('This block will display the stock.', 'fluent-cart'),
                'placeholder_image' => Helper::getProductPlaceholderUrl(),
                'supports'          => $this->supports()
            ],
            'fluent_cart_block_translation' => TransStrings::blockStrings(),
        ];
    }

    public function render(array $shortCodeAttribute, $block = null)
    {
        // Its state styles live in the single product stylesheet, which a page without a Buy Section lacks.
        AssetLoader::loadSingleProductAssetsWithoutReviews();
        // In a Buy Section, at any depth, the section's product is the current one.
        if (static::insideBuySection($block)) {
            $shortCodeAttribute['inside_product_info'] = 'yes';
        }
        $product = Arr::get($shortCodeAttribute, 'inside_product_info') === 'yes'
            ? fluent_cart_get_current_product()
            : $this->resolveProduct($shortCodeAttribute);

        if (!$product) {
            return '';
        }

        $product->loadMissing(['detail', 'variants']);

        $wrapper = [
            'class' => 'fct-product-stock wc-block-grid__product-stock',
            'style' => RenderHelper::partStyleVars($shortCodeAttribute, 'fct-stock', ['in_stock', 'out_of_stock', 'status']),
        ];

        // Standalone, the picked variant is the starting state; a variant of another product is ignored.
        $config = [];
        $variantId = absint(Arr::get($shortCodeAttribute, 'variant_id'));
        if ($variantId && Arr::get($shortCodeAttribute, 'inside_product_info') !== 'yes' && $product->variants->contains('id', $variantId)) {
            $config['default_variation_id'] = $variantId;
            // Page load leaves it on its own variant; a shopper's pick still moves it.
            $wrapper['data-fct-pinned-variant'] = $variantId;
        }

        $wrapper_attributes = get_block_wrapper_attributes($wrapper);

        ob_start();
        (new ProductRenderer($product, $config))
            ->renderStockAvailability($wrapper_attributes);

        return ob_get_clean();
    }

}
