<?php

namespace FluentCart\App\Hooks\Handlers\BlockEditors\BuySection;

use FluentCart\App\Hooks\Handlers\BlockEditors\BlockEditor;
use FluentCart\App\Modules\Templating\AssetLoader;
use FluentCart\App\Services\Renderer\ProductRenderer;
use FluentCart\App\Services\Renderer\RenderHelper;
use FluentCart\App\Services\Translations\TransStrings;
use FluentCart\Framework\Support\Arr;

class QuantityBlockEditor extends BlockEditor
{
    protected static string $editorName = 'quantity';

    public function supports(): array
    {
        return [
            'html'    => false,
            'color'   => [
                'text'       => true,
                'background' => true,
            ],
            'spacing' => [
                'margin'  => true,
                'padding' => true,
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
            'product_id'      => ['type' => ['string', 'number'], 'default' => ''],
            'show_label'      => ['type' => 'boolean', 'default' => true],
            'label'           => ['type' => 'string', 'default' => __('Quantity', 'fluent-cart')],
            'label_color'     => ['type' => 'string', 'default' => ''],
            'label_font_size' => ['type' => 'string', 'default' => ''],
            'input_color'     => ['type' => 'string', 'default' => ''],
            'button_color'    => ['type' => 'string', 'default' => ''],
            'button_bg_color' => ['type' => 'string', 'default' => ''],
            'border_radius'   => ['type' => 'string', 'default' => ''],
        ];
    }

    public function getScripts(): array
    {
        return [
            [
                'source'       => 'admin/BlockEditor/Quantity/QuantityBlockEditor.jsx',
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
                'slug'        => $this->slugPrefix,
                'name'        => static::getEditorName(),
                'title'       => __('Quantity', 'fluent-cart'),
                'description' => __('Lets shoppers choose how many to buy.', 'fluent-cart'),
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

        $style = RenderHelper::partStyleVars($shortCodeAttribute, 'fct-qty', ['label', 'input', 'button', 'button_bg']);
        $radius = RenderHelper::cssSize(Arr::get($shortCodeAttribute, 'border_radius', ''));
        if ($radius) {
            // The stepper already reads this variable.
            $style .= '--fct-input-radius:' . $radius . ';';
        }

        ob_start();
        (new ProductRenderer($product))->renderQuantity([
            'is_block'   => true,
            'input_id'   => wp_unique_id('fct-product-qty-input-'),
            'show_label' => (bool) Arr::get($shortCodeAttribute, 'show_label', true),
            'label'      => sanitize_text_field(Arr::get($shortCodeAttribute, 'label', __('Quantity', 'fluent-cart'))),
            'style'      => $style,
        ]);
        return ob_get_clean();
    }
}
