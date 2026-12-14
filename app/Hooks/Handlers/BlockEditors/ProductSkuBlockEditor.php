<?php

namespace FluentCart\App\Hooks\Handlers\BlockEditors;

use FluentCart\App\Modules\Templating\AssetLoader;
use FluentCart\App\Services\Renderer\ProductRenderer;
use FluentCart\App\Services\Renderer\RenderHelper;
use FluentCart\App\Services\Translations\TransStrings;
use FluentCart\Framework\Support\Arr;

class ProductSkuBlockEditor extends BlockEditor
{
    protected static string $editorName = 'product-sku';

    public function supports(): array
    {
        return [
            'html'                 => false,
            'align'                => ['left', 'center', 'right'],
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
            'shadow'               => true,
        ];
    }

    // Mirrors the JS attributes.
    public function blockAttributes(): array
    {
        return [
            'product_id'          => ['type' => ['string', 'number'], 'default' => ''],
            'variant_id'          => ['type' => ['string', 'number'], 'default' => ''],
            'show_label'          => ['type' => 'boolean', 'default' => true],
            'label'               => ['type' => 'string', 'default' => __('SKU:', 'fluent-cart')],
            'query_type'          => ['type' => 'string', 'default' => 'default'],
            'inside_product_info' => ['type' => 'string', 'default' => '-'],
            'label_color'         => ['type' => 'string', 'default' => ''],
            'label_font_size'     => ['type' => 'string', 'default' => ''],
            'value_color'         => ['type' => 'string', 'default' => ''],
            'value_font_size'     => ['type' => 'string', 'default' => ''],
        ];
    }

    public function getScripts(): array
    {
        return [
            [
                'source'       => 'admin/BlockEditor/ProductSku/ProductSkuBlockEditor.jsx',
                'dependencies' => ['wp-blocks', 'wp-components', 'wp-data', 'wp-block-editor', 'wp-element', 'wp-server-side-render']
            ]
        ];
    }

    // The preview is the storefront markup, so it takes the storefront styles.
    public function getStyles(): array
    {
        return [
            'public/single-product/single-product.scss',
            'admin/BlockEditor/ProductSku/style/product-sku-block-editor.scss',
        ];
    }

    public function localizeData(): array
    {
        return [
            $this->getLocalizationKey()     => [
                'slug'        => $this->slugPrefix,
                'name'        => static::getEditorName(),
                'title'       => __('Product SKU', 'fluent-cart'),
                'description' => __('Displays the product SKU (Stock Keeping Unit).', 'fluent-cart'),
            ],
            'fluent_cart_block_translation' => TransStrings::blockStrings(),
        ];
    }

    public function render(array $shortCodeAttribute, $block = null): string
    {
        // Its part styles live in the single product stylesheet, which a page without a Buy Section lacks.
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

        $showLabel = (bool) Arr::get($shortCodeAttribute, 'show_label', true);
        $label = sanitize_text_field(Arr::get($shortCodeAttribute, 'label', __('SKU:', 'fluent-cart')));

        $variant = null;
        $variantId = Arr::get($shortCodeAttribute, 'variant_id', '');
        if ($variantId) {
            $variant = $product->variants->firstWhere('id', (int) $variantId);
        }

        $wrapper_attributes = get_block_wrapper_attributes([
            'class' => 'fct-product-sku-info',
            'style' => RenderHelper::partStyleVars($shortCodeAttribute, 'fct-sku', ['label', 'value']),
        ]);

        ob_start();
        (new ProductRenderer($product))->renderSku(
            $wrapper_attributes,
            $showLabel,
            $label,
            $variant,
            Arr::get($shortCodeAttribute, 'inside_product_info') !== 'yes'
        );

        return ob_get_clean();
    }
}
