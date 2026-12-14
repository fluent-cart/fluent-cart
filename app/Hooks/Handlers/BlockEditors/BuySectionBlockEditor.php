<?php

namespace FluentCart\App\Hooks\Handlers\BlockEditors;

use FluentCart\App\Modules\Templating\AssetLoader;
use FluentCart\App\Services\Renderer\ProductRenderer;
use FluentCart\App\Services\Translations\TransStrings;
use FluentCart\Framework\Support\Arr;
use FluentCart\App\Models\Product;
use FluentCart\App\Helpers\Helper;
use FluentCart\App\App;
use FluentCart\Api\StoreSettings;

class BuySectionBlockEditor extends BlockEditor
{
    protected static string $editorName = 'buy-section';

    public function getScripts(): array
    {
        return [
            [
                'source'       => 'admin/BlockEditor/BuySection/BuySectionBlockEditor.jsx',
                'dependencies' => ['wp-blocks', 'wp-components']
            ]
        ];
    }

    public function getStyles(): array
    {
        return [
            'admin/BlockEditor/BuySection/style/buy-section-block-editor.scss'
        ];
    }

    public function localizeData(): array
    {
        return [
            $this->getLocalizationKey()     => [
                'slug'              => $this->slugPrefix,
                'name'              => static::getEditorName(),
                'title'             => __('Buy Section', 'fluent-cart'),
                'description'       => __('This block will display the buy section.', 'fluent-cart'),
                'placeholder_image' => Helper::getProductPlaceholderUrl(),
            ],
            'fluent_cart_block_translation' => TransStrings::blockStrings(),
        ];
    }

    public function useContext(): array
    {
        // The editor previews the product page's own product in Default mode.
        return ['postId', 'postType', self::BUY_SECTION_CONTEXT];
    }

    protected function skipInnerBlocks(): bool
    {
        return true;
    }

    public function render(array $shortCodeAttribute, $block = null)
    {
        AssetLoader::loadSingleProductAssetsWithoutReviews();

        // Two sections would bind the same product's controls twice.
        if (static::insideBuySection($block)) {
            if (Helper::isAdminUser()) {
                return '<p class="fct-admin-notice">' . esc_html__('A Buy Section cannot go inside another Buy Section.', 'fluent-cart') . '</p>';
            }
            return '';
        }

        $product = null;
        $insideProductInfo = Arr::get($shortCodeAttribute, 'inside_product_info', 'no');
        $queryType = Arr::get($shortCodeAttribute, 'query_type', 'default');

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

        // The Buy Section renders the single-product purchase UI, including
        // Pro's advanced-variation selector — fire the asset hook so Pro
        // enqueues the selector CSS/JS (without it the selector is unstyled and
        // its price/variant JS never wires up). Pro dedupes by enqueue handle.
        do_action('fluent_cart/advanced_variation/enqueue_assets');

        $renderer = new ProductRenderer($product);
        ob_start();
        // No inner blocks: the default layout.
        if (!$block instanceof \WP_Block || empty($block->inner_blocks)) {
            $renderer->renderBuySection();
        } elseif ($renderer->canRenderBuySection()) {
            $renderer->renderBuySectionWrapperStart();
            echo $this->renderChildren($product, $block, [self::BUY_SECTION_CONTEXT => (int) $product->ID], 'buy_section'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- rendered blocks
            $renderer->renderBuySectionWrapperEnd();
        }
        return ob_get_clean();
    }
}
