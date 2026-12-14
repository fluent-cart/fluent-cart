<?php

namespace FluentCart\App\Hooks\Handlers\BlockEditors;

use FluentCart\App\Services\Translations\TransStrings;
use FluentCart\App\Vite;
use FluentCart\Framework\Support\Arr;
use FluentCart\App\Helpers\Helper;
use FluentCart\App\Models\Product;
use FluentCart\App\Services\Renderer\ProductRenderer;

class SaleBadgeBlockEditor extends BlockEditor
{
    protected static string $editorName = 'sale-badge';

    public function ancestor(): array
    {
        return [
            'fluent-cart/products',
            'fluent-cart/product-carousel',
            'fluent-cart/product-info',
            'fluent-cart/related-product',
            // A standalone Product Card holds its own image, so the badges can be added back there.
            'fluent-cart/product-card',
        ];
    }

    // A badge in a card stays one badge: the card has its own picks.
    public function useContext(): array
    {
        return array_merge(parent::useContext(), ['fluent-cart/product-card-loop', 'fluent-cart/price_format']);
    }

    public function supports(): array
    {
        return [
            'html'                 => false,
            'align'                => ['left', 'center', 'right'],
            'color'                => [
                'text'       => true,
                'background' => true,
                'gradients'  => true,
            ],
            'typography'           => [
                'fontSize'                      => true,
                '__experimentalFontWeight'      => true,
                '__experimentalLetterSpacing'   => true,
                '__experimentalTextTransform'   => true,
                '__experimentalDefaultControls' => [
                    'fontSize' => true,
                ],
            ],
            'spacing'              => [
                'padding' => true,
                'margin'  => true,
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

    public function getScripts(): array
    {
        return [
            [
                'source'       => 'admin/BlockEditor/SaleBadge/SaleBadgeBlockEditor.jsx',
                'dependencies' => ['wp-blocks', 'wp-components']
            ]
        ];
    }

    public function getStyles(): array
    {
        return [
            'admin/BlockEditor/SaleBadge/style/sale-badge-block-editor.scss'
        ];
    }

    public function localizeData(): array
    {
        return [
            $this->getLocalizationKey()     => [
                'slug'        => $this->slugPrefix,
                'name'        => static::getEditorName(),
                'title'       => __('Sale Badge', 'fluent-cart'),
                'description' => __('Displays a sale badge when a product is on sale.', 'fluent-cart'),
            ],
            'fluent_cart_block_translation' => TransStrings::blockStrings(),
        ];
    }

    public function render(array $shortCodeAttribute, $block = null): string
    {
        // Enqueue frontend styles
        Vite::enqueueStyle(
            'fluent-cart-sale-badge',
            'admin/BlockEditor/SaleBadge/style/sale-badge-block-editor.scss'
        );

        // 1. Validate attributes
        $badgeStyle = Arr::get($shortCodeAttribute, 'badge_style', 'badge');
        if (!in_array($badgeStyle, ['badge', 'ribbon', 'tag'], true)) {
            $badgeStyle = 'badge';
        }

        // Default to 'top-left' but allow empty string to pass through — when the block
        // is used outside a visual container (e.g. inline in a column), the JS editor clears
        // badge_position to '' so the badge renders inline without absolute positioning.
        // This differs intentionally from SoldOutBadgeBlockEditor which always forces a position.
        $badgePosition = Arr::get($shortCodeAttribute, 'badge_position', 'top-left');
        if ($badgePosition && !in_array($badgePosition, ['top-left', 'top-right', 'bottom-left', 'bottom-right'], true)) {
            $badgePosition = '';
        }

        $priceSource = Arr::get($shortCodeAttribute, 'price_source', 'default_variant');
        if (!in_array($priceSource, ['default_variant', 'best_discount'], true)) {
            $priceSource = 'default_variant';
        }

        $showPercentage = !empty($shortCodeAttribute['show_percentage']);
        $badgeText = sanitize_text_field(Arr::get($shortCodeAttribute, 'badge_text', __('Sale!', 'fluent-cart')));
        $percentageText = sanitize_text_field(Arr::get($shortCodeAttribute, 'percentage_text', '-{percent}%'));

        // 2. Get product — explicit product_id takes priority, then current context
        $productId = absint(Arr::get($shortCodeAttribute, 'product_id', 0));
        if ($productId) {
            $product = Product::query()->where('post_status', 'publish')->with(['detail', 'variants'])->find($productId);
        } else {
            $product = fluent_cart_get_current_product();
        }

        if (!$product || !$product->detail || !$product->variants || $product->variants->isEmpty()) {
            return '';
        }

        // 3. Determine sale status based on price_source setting
        $isOnSale = false;
        $discountPercent = 0;
        $percentOff = function ($variant) {
            return max(0, min(100, round((($variant->compare_price - $variant->item_price) / $variant->compare_price) * 100)));
        };

        if ($priceSource === 'default_variant') {
            // The variant the product page starts on.
            $startVariant = ProductRenderer::startingVariant($product);
            $inCard = static::hasBlockContext($block, 'fluent-cart/product-card-loop') || static::hasBlockContext($block, 'fluent-cart/price_format');
            // A product part may load the variant switch after this badge, so any singular page qualifies; where nothing
            // switches, only the starting badge shows anyway. Emails, feeds and REST previews get one badge.
            $canSwitch = !is_feed() && !doing_filter('fluent_cart/parse_email_block_content')
                && (is_singular() || did_action('fluent_cart/advanced_variation/enqueue_assets'));
            // As startingVariant(): an advanced product never shows an inactive variant.
            $isAdvanced = $product->detail->variation_type === Helper::PRODUCT_TYPE_ADVANCE_VARIATION;

            // On a product page, a badge per variant on sale: the variant switch shows the shown variant's.
            if ($product->variants->count() > 1 && !$inCard && $canSwitch) {
                $html = '';
                foreach ($product->variants as $variant) {
                    if ($variant->compare_price > $variant->item_price && $variant->compare_price > 0 && (!$isAdvanced || $variant->item_status === 'active')) {
                        $shown = $startVariant && $startVariant->id == $variant->id;
                        // `hidden` as well: on classic themes the stylesheet behind is-hidden loads in the footer.
                        $html .= $this->badgeHtml($percentOff($variant), $showPercentage, $badgeText, $percentageText, $badgeStyle, $badgePosition, [
                            'class'             => 'fluent-cart-product-variation-content' . ($shown ? '' : ' is-hidden'),
                            'data-product-id'   => $product->ID,
                            'data-variation-id' => $variant->id,
                        ] + ($shown ? [] : ['hidden' => '']));
                    }
                }

                return $html;
            }

            if ($startVariant && $startVariant->compare_price > $startVariant->item_price && $startVariant->compare_price > 0) {
                $isOnSale = true;
                $discountPercent = $percentOff($startVariant);
            }
        } else {
            // best_discount — scan all variants, use highest discount
            foreach ($product->variants as $variant) {
                if ($variant->compare_price > $variant->item_price && $variant->compare_price > 0) {
                    $isOnSale = true;
                    $discountPercent = max($discountPercent, $percentOff($variant));
                }
            }
        }

        // 4. If not on sale, render nothing
        if (!$isOnSale) {
            return '';
        }

        return $this->badgeHtml($discountPercent, $showPercentage, $badgeText, $percentageText, $badgeStyle, $badgePosition);
    }

    private function badgeHtml($discountPercent, $showPercentage, $badgeText, $percentageText, $badgeStyle, $badgePosition, array $extra = []): string
    {
        // 5. Build badge text
        if ($showPercentage && $discountPercent > 0) {
            $displayText = str_replace('{percent}', $discountPercent, $percentageText);
        } else {
            $displayText = $badgeText;
        }

        // 6. Build CSS classes (values are pre-validated via in_array above)
        $classes = ['fct-sale-badge'];
        $classes[] = 'fct-sale-badge--' . esc_attr($badgeStyle);
        if ($badgePosition) {
            $classes[] = 'fct-sale-badge--' . esc_attr($badgePosition);
        }
        if (!empty($extra['class'])) {
            $classes[] = $extra['class'];
        }

        $wrapper_attributes = get_block_wrapper_attributes(array_merge($extra, [
            'class' => implode(' ', $classes),
        ]));

        return sprintf(
            '<span %s>%s</span>',
            $wrapper_attributes,
            esc_html($displayText)
        );
    }
}
