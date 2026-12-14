<?php

namespace FluentCart\App\Hooks\Handlers\BlockEditors\BuySection;

use FluentCart\App\Hooks\Handlers\BlockEditors\BlockEditor;
use FluentCart\App\Modules\Templating\AssetLoader;
use FluentCart\App\Services\Renderer\ProductRenderer;
use FluentCart\App\Services\Renderer\RenderHelper;
use FluentCart\App\Services\Translations\TransStrings;

class VariationPriceBlockEditor extends BlockEditor
{
    protected static string $editorName = 'variation-price';

    // No anchor: the wrapper repeats on every variant root, so an id would repeat too.
    public function supports(): array
    {
        return [
            'html'                 => false,
            'typography'           => [
                'fontSize'                      => true,
                'lineHeight'                    => true,
                '__experimentalFontFamily'      => true,
                '__experimentalFontWeight'      => true,
                '__experimentalFontStyle'       => true,
                '__experimentalTextTransform'   => true,
                '__experimentalLetterSpacing'   => true,
                '__experimentalDefaultControls' => [
                    'fontSize' => true,
                ],
            ],
            'color'                => [
                'text'       => true,
                'background' => true,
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
        ];
    }

    // Inside a Buy Section only, so SingleProduct.js always has the section's container to bind.
    public function ancestor(): array
    {
        return ['fluent-cart/buy-section'];
    }

    // Mirror the JS: the editor preview's REST render rejects attributes missing here.
    public function blockAttributes(): array
    {
        return [
            // Editor preview only: the section's product.
            'product_id'          => ['type' => ['string', 'number'], 'default' => ''],
            'compare_color'       => ['type' => 'string', 'default' => ''],
            'compare_font_size'   => ['type' => 'string', 'default' => ''],
            'terms_color'         => ['type' => 'string', 'default' => ''],
            'terms_font_size'     => ['type' => 'string', 'default' => ''],
            'suffix_color'        => ['type' => 'string', 'default' => ''],
            'suffix_font_size'    => ['type' => 'string', 'default' => ''],
            'sale_color'          => ['type' => 'string', 'default' => ''],
        ];
    }

    public function getScripts(): array
    {
        return [
            [
                'source'       => 'admin/BlockEditor/VariationPrice/VariationPriceBlockEditor.jsx',
                'dependencies' => ['wp-blocks', 'wp-components', 'wp-data', 'wp-block-editor', 'wp-element', 'wp-server-side-render']
            ]
        ];
    }

    // The preview is the storefront markup, so it needs the storefront styles (is-hidden, sr-only).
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
                'title'       => __('Variation Price', 'fluent-cart'),
                'description' => __('Shows the price of the selected variation.', 'fluent-cart'),
            ],
            'fluent_cart_block_translation' => TransStrings::blockStrings(),
        ];
    }

    public function render(array $shortCodeAttribute, $block = null)
    {
        $product = $this->buySectionProduct($shortCodeAttribute, $block);

        if (!$product) {
            return '';
        }

        $product->loadMissing(['detail', 'variants']);

        AssetLoader::loadSingleProductAssetsWithoutReviews();

        ob_start();
        (new ProductRenderer($product))->renderVariationPrice(RenderHelper::partStyleVars($shortCodeAttribute, 'fct-vp', ['compare', 'terms', 'suffix', 'sale']));
        return ob_get_clean();
    }
}
