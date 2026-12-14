<?php

namespace FluentCart\App\Hooks\Handlers\BlockEditors;

use FluentCart\App\Modules\Templating\AssetLoader;
use FluentCart\App\Services\Renderer\PackageDescriptionRenderer;
use FluentCart\App\Services\Renderer\RenderHelper;
use FluentCart\App\Services\Translations\TransStrings;
use FluentCart\Framework\Support\Arr;

class ProductPackageDescriptionBlockEditor extends BlockEditor
{
    protected static string $editorName = 'product-package-description';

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
            'show_name'           => ['type' => 'boolean', 'default' => true],
            'show_dimensions'     => ['type' => 'boolean', 'default' => true],
            'show_product_weight' => ['type' => 'boolean', 'default' => true],
            'show_total_weight'   => ['type' => 'boolean', 'default' => true],
            'query_type'          => ['type' => 'string', 'default' => 'default'],
            'inside_product_info' => ['type' => 'string', 'default' => 'yes'],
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
                'source'       => 'admin/BlockEditor/ProductPackageDescription/ProductPackageDescriptionBlockEditor.jsx',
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
                'title'       => __('Product Package Description', 'fluent-cart'),
                'description' => __('Displays the product packaging details (name, type, dimensions, weight).', 'fluent-cart'),
            ],
            'fluent_cart_block_translation' => TransStrings::blockStrings(),
        ];
    }

    public function render(array $shortCodeAttribute, $block = null): string
    {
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

        // Standalone: the picked variant shows on load; a variant picker of the same product still switches it.
        $startVariant = null;
        $variantId = (int) Arr::get($shortCodeAttribute, 'variant_id', 0);
        if ($variantId && Arr::get($shortCodeAttribute, 'inside_product_info') !== 'yes') {
            $startVariant = $product->variants->firstWhere('id', $variantId);
        }

        $showName = (bool) Arr::get($shortCodeAttribute, 'show_name', true);
        $showDimensions = (bool) Arr::get($shortCodeAttribute, 'show_dimensions', true);
        $showProductWeight = (bool) Arr::get($shortCodeAttribute, 'show_product_weight', true);
        $showTotalWeight = (bool) Arr::get($shortCodeAttribute, 'show_total_weight', true);

        $wrapper = [
            'class' => 'fct-package-description',
            'data-fluent-cart-package-description' => '',
            'style' => RenderHelper::partStyleVars($shortCodeAttribute, 'fct-package', ['label', 'value']),
        ];
        if ($startVariant) {
            // Page load leaves it on its own variant; a shopper's pick still moves it.
            $wrapper['data-fct-pinned-variant'] = $startVariant->id;
        }
        $wrapper_attributes = get_block_wrapper_attributes($wrapper);

        ob_start();
        (new PackageDescriptionRenderer($product))->renderPackageDescription(
            $wrapper_attributes,
            $showName,
            $showDimensions,
            $showProductWeight,
            $showTotalWeight,
            null,
            $startVariant
        );

        return ob_get_clean();
    }
}
