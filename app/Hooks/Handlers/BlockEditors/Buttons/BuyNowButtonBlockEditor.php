<?php

namespace FluentCart\App\Hooks\Handlers\BlockEditors\Buttons;

use FluentCart\Api\StoreSettings;
use FluentCart\App\Helpers\CartHelper;
use FluentCart\App\Helpers\Helper;
use FluentCart\App\Hooks\Cart\WebCheckoutHandler;
use FluentCart\App\Hooks\Handlers\BlockEditors\BlockEditor;
use FluentCart\App\Http\Routes\WebRoutes;
use FluentCart\App\Models\Cart;
use FluentCart\App\Models\Product;
use FluentCart\App\Models\ProductVariation;
use FluentCart\App\Modules\Templating\AssetLoader;
use FluentCart\App\Services\Renderer\ModalCheckoutRenderer;
use FluentCart\App\Services\Renderer\ProductRenderer;
use FluentCart\App\Services\Theme\FrontendTheme;
use FluentCart\App\Services\Translations\TransStrings;
use FluentCart\Framework\Support\Arr;

class BuyNowButtonBlockEditor extends BlockEditor
{
    protected static string $editorName = 'buy-now-button';

    public function getScripts(): array
    {
        return [
            [
                'source'       => 'admin/BlockEditor/Buttons/BuyNowButtonBlockEditor.jsx',
                'dependencies' => ['wp-blocks', 'wp-components']
            ]
        ];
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

    // The preview is the storefront button, so it needs the storefront styles (under their storefront handle).
    public function getStyles(): array
    {
        $styles = ['admin/BlockEditor/Buttons/style/button-block-editor.scss'];

        // The editor canvas never gets the fluent-cart-no-colors body class, so leave the colour rules out instead.
        if (!FrontendTheme::suppliesNoColors()) {
            $styles[] = ['source' => 'public/buttons/direct-checkout/style/style.scss', 'handle' => 'fluentcart-direct-checkout-btn-css'];
        }

        return $styles;
    }


    public function localizeData(): array
    {
        return [
            $this->getLocalizationKey()     => [
                'slug'              => $this->slugPrefix,
                'name'              => static::getEditorName(),
                'title'             => __('Buy Now', 'fluent-cart'),
                'description'       => __('A custom button block with product selection and automatic link assignment.', 'fluent-cart'),
                'placeholder_image' => Helper::getProductPlaceholderUrl(),
            ],
            'fluent_cart_block_translation' => TransStrings::blockStrings(),
            'fluent_cart_block_editor_asset' => [
                'placeholder_image' => Helper::getProductPlaceholderUrl(),
            ],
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
            (new ProductRenderer($product))->renderBuyNowButton([
                'buy_now_text'          => Arr::get($shortCodeAttribute, 'text', __('Buy Now', 'fluent-cart')),
                'enable_modal_checkout' => Arr::get($shortCodeAttribute, 'enable_modal_checkout', false),
            ]);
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
        // Its stock and gate describe the block's variant, as Add To Cart's do.
        (new ProductRenderer($product, ['default_variation_id' => $variant->id]))->renderBuyNowButtonBlock($shortCodeAttribute);
        return ob_get_clean();
    }


}
