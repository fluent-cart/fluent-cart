<?php

namespace FluentCart\App\Hooks\Handlers\BlockEditors\BuySection;

use FluentCart\App\Hooks\Handlers\BlockEditors\BlockEditor;
use FluentCart\App\Modules\Templating\AssetLoader;
use FluentCart\App\Services\Renderer\ProductRenderer;
use FluentCart\App\Services\Renderer\RenderHelper;
use FluentCart\App\Services\Translations\TransStrings;

class BundleItemsBlockEditor extends BlockEditor
{
    protected static string $editorName = 'bundle-items';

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
            'title_color'         => ['type' => 'string', 'default' => ''],
            'title_font_size'     => ['type' => 'string', 'default' => ''],
            'item_color'          => ['type' => 'string', 'default' => ''],
            'item_font_size'      => ['type' => 'string', 'default' => ''],
            'toggle_color'        => ['type' => 'string', 'default' => ''],
            'toggle_font_size'    => ['type' => 'string', 'default' => ''],
        ];
    }

    public function getScripts(): array
    {
        return [
            [
                'source'       => 'admin/BlockEditor/BundleItems/BundleItemsBlockEditor.jsx',
                'dependencies' => ['wp-blocks', 'wp-components', 'wp-data', 'wp-block-editor', 'wp-element', 'wp-server-side-render']
            ]
        ];
    }

    // The preview is the storefront markup, so it needs the storefront styles (is-hidden, the collapse, the part variables).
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
                'title'       => __('Bundle Items', 'fluent-cart'),
                'description' => __('Shows the items in the bundle of the selected variation.', 'fluent-cart'),
            ],
            'fluent_cart_block_translation' => TransStrings::blockStrings(),
        ];
    }

    public function render(array $shortCodeAttribute, $block = null)
    {
        AssetLoader::loadSingleProductAssetsWithoutReviews();

        $product = $this->buySectionProduct($shortCodeAttribute, $block);

        if (!$product) {
            return '';
        }

        $product->loadMissing(['detail', 'variants']);

        ob_start();
        (new ProductRenderer($product))->renderBundleItems(RenderHelper::partStyleVars($shortCodeAttribute, 'fct-bi', ['title', 'item', 'toggle']));
        return ob_get_clean();
    }
}
