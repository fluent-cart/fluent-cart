<?php

namespace FluentCart\App\Hooks\Handlers\BlockEditors\Buttons;

use FluentCart\App\Helpers\Helper;
use FluentCart\App\Hooks\Handlers\BlockEditors\BlockEditor;
use FluentCart\App\Models\Product;
use FluentCart\App\Models\ProductVariation;
use FluentCart\App\Modules\Templating\AssetLoader;
use FluentCart\App\Services\Renderer\ProductRenderer;
use FluentCart\App\Services\Theme\FrontendTheme;
use FluentCart\App\Services\Translations\TransStrings;
use FluentCart\Framework\Support\Arr;

class AddToCartButtonBlockEditor extends BlockEditor
{
    protected static string $editorName = 'add-to-cart-button';



    public function getScripts(): array
    {
        return [
            [
                'source'       => 'admin/BlockEditor/Buttons/AddToCartButtonBlockEditor.jsx',
                'dependencies' => ['wp-blocks', 'wp-components']
            ]
        ];
    }

    // The preview is the storefront button, so it needs the storefront styles (under their storefront handle).
    public function getStyles(): array
    {
        $styles = ['admin/BlockEditor/Buttons/style/button-block-editor.scss'];

        // The editor canvas never gets the fluent-cart-no-colors body class, so leave the colour rules out instead.
        if (!FrontendTheme::suppliesNoColors()) {
            $styles[] = ['source' => 'public/buttons/add-to-cart/style/style.scss', 'handle' => 'fluentcart-add-to-cart-btn-css'];
        }

        return $styles;
    }


    public function supports(): array
    {
        return [
            'html'       => false,
            'typography' => [
                'fontSize'   => true,
                'lineHeight' => true
            ],
            'spacing'    => [
                'margin' => true,
                'padding' => true
            ],
            'color'      => [
                'text' => true,
                'background' => true,
            ],
            '__experimentalBorder' => [
                'color'  => true,
                'radius' => true,
                'style'  => true,
                'width'  => true,
            ],
            'shadow'     => true
        ];
    }

    public function localizeData(): array
    {
        return [
            $this->getLocalizationKey()     => [
                'slug'              => $this->slugPrefix,
                'name'              => static::getEditorName(),
                'title'             => __('Add to Cart', 'fluent-cart'),
                'description'       => __('A custom button block with product selection and automatic link assignment.', 'fluent-cart'),
                'placeholder_image' => Helper::getProductPlaceholderUrl(),
            ],
            'fluent_cart_block_translation' => TransStrings::blockStrings(),
        ];
    }

    public function render(array $shortCodeAttribute, $block = null)
    {
        AssetLoader::loadSingleProductAssetsWithoutReviews();

        if (static::insideBuySection($block)) {
            $product = fluent_cart_get_current_product();
            if (!$product) {
                return '';
            }
            ob_start();
            // The default section's own button, so it keeps every state the section's JS switches.
            (new ProductRenderer($product))->renderAddToCartButton(['add_to_cart_text' => Arr::get($shortCodeAttribute, 'text', __('Add To Cart', 'fluent-cart'))]);
            return ob_get_clean();
        }

        $variantIds = Arr::get($shortCodeAttribute, 'variant_ids', []);

        $variantId  = Arr::get($variantIds, 0);

        if (!$variantId) {
            if(Helper::isAdminUser()){
                return '<p class="fct-admin-notice">' . esc_html__('No variant selected', 'fluent-cart') . '</p>';
            }

            return '';
        }

        $variant = ProductVariation::query()->find($variantId);

        if (!$variant) {
            if(Helper::isAdminUser()){
                return '<p class="fct-admin-notice">' . esc_html__('Invalid variant', 'fluent-cart') . '</p>';
            }

            return '';
        }

        $product = Product::query()->find($variant->post_id);

        if (!$product) {
            if(Helper::isAdminUser()){
                return '<p class="fct-admin-notice">' . esc_html__('Product not found', 'fluent-cart') . '</p>';
            }

            return '';
        }

        ob_start();
        // Pass the block's selected variant as the renderer's default variation
        // so the button's data-cart-id (and stock/price) reflect that variant.
        // Without this the renderer falls back to the product's first/default
        // variant, and the button always adds the wrong variant to the cart.
        (new ProductRenderer($product, ['default_variation_id' => $variant->id]))
            ->renderAddToCartButtonBlock($shortCodeAttribute);
        return ob_get_clean();
    }

}
