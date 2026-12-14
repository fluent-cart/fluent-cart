<?php

namespace FluentCart\App\Hooks\Handlers\BlockEditors\BuySection;

use FluentCart\App\Helpers\Helper;
use FluentCart\App\Hooks\Handlers\BlockEditors\BlockEditor;
use FluentCart\App\Modules\Templating\AssetLoader;
use FluentCart\App\Services\Renderer\ProductRenderer;
use FluentCart\App\Services\Renderer\RenderHelper;
use FluentCart\App\Services\Translations\TransStrings;
use FluentCart\Framework\Support\Arr;

class VariationsBlockEditor extends BlockEditor
{
    protected static string $editorName = 'variations';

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
            'product_id'            => ['type' => ['string', 'number'], 'default' => ''],
            'button_color'          => ['type' => 'string', 'default' => ''],
            'button_font_size'      => ['type' => 'string', 'default' => ''],
            'button_bg_color'       => ['type' => 'string', 'default' => ''],
            'button_border_color'   => ['type' => 'string', 'default' => ''],
            'selected_color'        => ['type' => 'string', 'default' => ''],
            'selected_bg_color'     => ['type' => 'string', 'default' => ''],
            'selected_border_color' => ['type' => 'string', 'default' => ''],
            'tab_color'             => ['type' => 'string', 'default' => ''],
            'tab_active_color'      => ['type' => 'string', 'default' => ''],
            'label_color'           => ['type' => 'string', 'default' => ''],
            'label_font_size'       => ['type' => 'string', 'default' => ''],
        ];
    }

    public function getScripts(): array
    {
        return [
            [
                'source'       => 'admin/BlockEditor/Variations/VariationsBlockEditor.jsx',
                'dependencies' => ['wp-blocks', 'wp-components', 'wp-data', 'wp-block-editor', 'wp-element', 'wp-server-side-render']
            ]
        ];
    }

    // The preview is the storefront markup, so it needs the storefront styles of both pickers.
    public function getStyles(): array
    {
        return [
            'public/single-product/single-product.scss',
            'public/single-product/advanced-variations.scss',
        ];
    }

    public function localizeData(): array
    {
        return [
            $this->getLocalizationKey()     => [
                'slug'        => $this->slugPrefix,
                'name'        => static::getEditorName(),
                'title'       => __('Variation Selector', 'fluent-cart'),
                'description' => __('Lets shoppers pick a variation of the product.', 'fluent-cart'),
            ],
            'fluent_cart_block_translation' => TransStrings::blockStrings(),
        ];
    }

    public function render(array $shortCodeAttribute, $block = null)
    {
        AssetLoader::loadSingleProductAssetsWithoutReviews();
        do_action('fluent_cart/advanced_variation/enqueue_assets');

        $product = $this->buySectionProduct($shortCodeAttribute, $block);

        if (!$product) {
            return '';
        }

        $product->loadMissing(['detail', 'variants']);

        // As the Buy Section: an advanced product with no options yet has nothing to pick.
        if ($product->detail->variation_type === Helper::PRODUCT_TYPE_ADVANCE_VARIATION
            && empty(Arr::get((array) $product->detail->other_info, 'attribute_config'))) {
            return '';
        }

        ob_start();
        (new ProductRenderer($product))->renderVariationDisplay();
        $picker = ob_get_clean();

        $rootAtts = [
            'class'           => 'fct-product-variations-block',
            'data-product-id' => $product->ID,
        ];
        $style = RenderHelper::partStyleVars($shortCodeAttribute, 'fct-vb', [
            'button', 'button_bg', 'button_border', 'selected', 'selected_bg', 'selected_border', 'tab', 'tab_active', 'label',
        ]);
        if ($style) {
            $rootAtts['style'] = $style;
        }

        return static::wrapUnlessEmpty(RenderHelper::getBlockWrapperAttributes($rootAtts), $picker);
    }
}
