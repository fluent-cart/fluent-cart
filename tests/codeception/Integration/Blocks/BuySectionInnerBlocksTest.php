<?php

namespace Tests\Integration\Blocks;

use FluentCart\App\Helpers\Helper;
use FluentCart\App\Hooks\Handlers\BlockEditors\BuySectionBlockEditor;
use FluentCart\App\Models\Product;
use FluentCart\App\Models\ProductDetail;
use FluentCart\App\Models\ProductVariation;
use FluentCart\Api\ModuleSettings;
use FluentCart\App\Services\Renderer\ProductRenderer;
use lucatume\WPBrowser\TestCase\WPTestCase;
use Tests\Support\Factory\ProductFactory;
use Tests\Support\Traits\RendersVariantMetaBlocks;
use Tests\Support\Traits\ResetsRenderIds;

/**
 * The Buy Section: empty it renders its default layout; with inner blocks they lay it out.
 */
class BuySectionInnerBlocksTest extends WPTestCase
{
    use RendersVariantMetaBlocks;
    use ResetsRenderIds;

    private $product;

    public function setUp(): void
    {
        parent::setUp();
        $this->product = (new ProductFactory())->withDetailAttributes(['variation_type' => Helper::PRODUCT_TYPE_SIMPLE_VARIATION])
            ->createWithVariants([['variation_title' => 'Small', 'sku' => 'BS-S'], ['variation_title' => 'Large', 'sku' => 'BS-L']]);
    }

    private function withChildren(string $children, array $attributes = []): string
    {
        $attributes = array_merge(['query_type' => 'custom', 'product_id' => (string) $this->product->ID], $attributes);

        return do_blocks('<!-- wp:fluent-cart/buy-section ' . wp_json_encode($attributes) . ' -->' . $children . '<!-- /wp:fluent-cart/buy-section -->');
    }

    private function inColumns(string $block): string
    {
        return '<!-- wp:columns --><div class="wp-block-columns"><!-- wp:column --><div class="wp-block-column">'
            . $block . '</div><!-- /wp:column --></div><!-- /wp:columns -->';
    }

    private function container(string $html): \DOMElement
    {
        $container = $this->elementsWithClass($html, 'fct_buy_section')->item(0);
        $this->assertNotNull($container);
        $this->assertSame((string) $this->product->ID, $container->getAttribute('data-product-id'));
        $this->assertTrue($container->hasAttribute('data-fluent-cart-product-pricing-section'));

        return $container;
    }

    // Byte-for-byte sameness with develop is checked on saved pages; this pins the path taken.
    public function test_an_empty_buy_section_renders_the_default_layout(): void
    {
        $attributes = ['query_type' => 'custom', 'product_id' => (string) $this->product->ID];
        self::resetIds();
        $html = do_blocks('<!-- wp:fluent-cart/buy-section ' . wp_json_encode($attributes) . ' /-->');

        $container = $this->container($html);
        foreach (['fct-product-variant-item', 'fct-product-quantity-container', 'fct-product-buttons-wrap', 'fluent-cart-direct-checkout-button', 'fluent-cart-add-to-cart-button'] as $class) {
            $this->assertGreaterThan(0, $this->elementsWithClass($html, $class)->length, $class);
        }
        $this->assertSame('fct-product-qty-input', $container->ownerDocument->getElementsByTagName('input')->item(0)->getAttribute('id'));
        $this->assertSame(0, $this->elementsWithClass($html, 'fct-quantity-block')->length);

        // WordPress adds its wrapper class to the saved-page markup, so compare the handler's own output.
        $product = Product::query()->with(['variants'])->find($this->product->ID);
        // Each render as the first on its page, so both print the plain ids.
        self::resetIds();
        ob_start();
        (new ProductRenderer($product))->renderBuySection();
        $expected = ob_get_clean();
        self::resetIds();
        $this->assertSame($expected, (new BuySectionBlockEditor())->render($attributes));
    }

    public function test_children_render_inside_the_container_with_the_section_product_at_any_depth(): void
    {
        $other = (new ProductFactory())->create();
        $GLOBALS['fct_product'] = $other;
        try {
            $html = $this->withChildren('<!-- wp:fluent-cart/variations /-->' . $this->inColumns('<!-- wp:fluent-cart/product-sku /--><!-- wp:fluent-cart/quantity /-->'));
            // The section restores the product it found.
            $this->assertSame($other, $GLOBALS['fct_product']);
        } finally {
            unset($GLOBALS['fct_product']);
        }

        $container = $this->container($html);
        $productId = (string) $this->product->ID;
        $xpath = new \DOMXPath($container->ownerDocument);
        // The SKU prints one root per variant.
        foreach (['fct-product-variations-block' => 1, 'fct-product-sku-info' => 2, 'fct-quantity-block' => 1] as $class => $count) {
            $nodes = $xpath->query('.//*[contains(concat(" ", @class, " "), " ' . $class . ' ")]', $container);
            $this->assertSame($count, $nodes->length, $class);
        }
        $this->assertSame(2, $xpath->query('.//*[contains(@class, "wp-block-column")]//*[contains(concat(" ", @class, " "), " fct-product-sku-info ")]', $container)->length);
        // Only the section is a pricing section, so the JS binds once.
        $this->assertSame(1, substr_count($html, 'data-fluent-cart-product-pricing-section'));
        $this->assertSame([$productId], array_values(array_unique(array_map(function ($node) {
            return $node->getAttribute('data-product-id');
        }, iterator_to_array($xpath->query('.//*[@data-product-id]', $container))))));
    }

    public function test_a_section_with_inner_blocks_keeps_the_buy_section_gate(): void
    {
        $hide = function () {
            return false;
        };
        add_filter('fluent_cart/product/show_buy_section', $hide);
        try {
            $html = $this->withChildren('<!-- wp:fluent-cart/quantity /-->');
        } finally {
            remove_filter('fluent_cart/product/show_buy_section', $hide);
        }

        $this->assertStringNotContainsString('fct_buy_section', $html);
        $this->assertStringNotContainsString('fct-quantity-block', $html);
    }

    public function test_buy_section_only_blocks_need_a_buy_section_ancestor(): void
    {
        $registry = \WP_Block_Type_Registry::get_instance();
        foreach (['variations', 'variation-price', 'bundle-items', 'quantity'] as $name) {
            $this->assertSame(['fluent-cart/buy-section'], $registry->get_registered('fluent-cart/' . $name)->ancestor, $name);
        }

        // Outside a section they render nothing.
        $GLOBALS['fct_product'] = $this->product;
        try {
            $this->assertSame('', trim(preg_replace('/<style[^>]*>.*?<\/style>/s', '', do_blocks('<!-- wp:fluent-cart/quantity /--><!-- wp:fluent-cart/variations /-->'))));
        } finally {
            unset($GLOBALS['fct_product']);
        }
    }

    public function test_quantity_block_matches_the_section_quantity_with_its_own_input_id(): void
    {
        $fired = [];
        $record = function () use (&$fired) {
            $fired[] = current_filter();
        };
        add_action('fluent_cart/product/single/before_quantity_block', $record);
        add_action('fluent_cart/product/single/after_quantity_block', $record);
        try {
            $html = $this->withChildren('<!-- wp:fluent-cart/quantity {"label":"How many"} /--><!-- wp:fluent-cart/quantity {"show_label":false,"border_radius":"6px","button_bg_color":"#ff0000"} /-->');
        } finally {
            remove_action('fluent_cart/product/single/before_quantity_block', $record);
            remove_action('fluent_cart/product/single/after_quantity_block', $record);
        }

        $this->assertSame(['fluent_cart/product/single/before_quantity_block', 'fluent_cart/product/single/after_quantity_block',
            'fluent_cart/product/single/before_quantity_block', 'fluent_cart/product/single/after_quantity_block'], $fired);

        $blocks = $this->elementsWithClass($html, 'fct-quantity-block');
        $this->assertSame(2, $blocks->length);
        $first = $blocks->item(0);
        $label = $first->getElementsByTagName('label')->item(0);
        $input = $first->getElementsByTagName('input')->item(0);
        $this->assertSame('How many', trim($label->textContent));
        $this->assertSame($input->getAttribute('id'), $label->getAttribute('for'));
        $this->assertTrue($first->hasAttribute('data-fluent-cart-product-quantity-container'));
        $this->assertTrue($input->hasAttribute('data-fluent-cart-single-product-page-product-quantity-input'));

        $second = $blocks->item(1);
        $this->assertSame(0, $second->getElementsByTagName('label')->length);
        $this->assertNotSame($input->getAttribute('id'), $second->getElementsByTagName('input')->item(0)->getAttribute('id'));
        $this->assertStringContainsString('--fct-input-radius:6px', $second->getAttribute('style'));
        $this->assertStringContainsString('--fct-qty-button-bg-color:#ff0000', $second->getAttribute('style'));
    }

    public function test_quantity_block_keeps_the_quantity_gate_and_hides_for_subscriptions(): void
    {
        $hide = function () {
            return false;
        };
        add_filter('fluent_cart/product/show_quantity', $hide);
        try {
            $html = $this->withChildren('<!-- wp:fluent-cart/quantity /-->');
        } finally {
            remove_filter('fluent_cart/product/show_quantity', $hide);
        }
        $this->assertSame(0, $this->elementsWithClass($html, 'fct-quantity-block')->length);

        $this->product = (new ProductFactory())->createWithVariants([[
            'variation_title' => 'Monthly',
            'payment_type'    => 'subscription',
            'other_info'      => ['payment_type' => 'subscription', 'repeat_interval' => 'monthly', 'times' => 0],
        ]]);
        $this->assertSame(0, $this->elementsWithClass($this->withChildren('<!-- wp:fluent-cart/quantity /-->'), 'fct-quantity-block')->length);
    }

    public function test_buttons_inside_follow_the_section_and_stay_unchanged_outside(): void
    {
        $product = Product::query()->with(['variants'])->find($this->product->ID);
        $default = (int) $product->variants->first()->id;
        $picked = (int) $product->variants->last()->id;
        ProductDetail::query()->where('post_id', $product->ID)->update(['default_variation_id' => $default]);
        $buttons = '<!-- wp:fluent-cart/buy-now-button {"variant_ids":["' . $picked . '"]} /--><!-- wp:fluent-cart/add-to-cart-button {"variant_ids":["' . $picked . '"]} /-->';

        $inside = $this->container($this->withChildren($this->inColumns($buttons)));
        $buyNow = $inside->ownerDocument->getElementsByTagName('a')->item(0);
        $addToCart = $inside->getElementsByTagName('button')->item(0);

        // The section JS appends the picked variant and quantity to the bare URL.
        $this->assertSame(site_url('?fluent-cart=instant_checkout&item_id='), $buyNow->getAttribute('data-url'));
        $this->assertSame((string) $default, $buyNow->getAttribute('data-cart-id'));
        // Like the default section's Buy Now it has no data-product-id; the section's JS finds it in the container.
        $this->assertSame($buyNow, $inside->getElementsByTagName('a')->item(0));
        $this->assertSame((string) $default, $addToCart->getAttribute('data-cart-id'));

        $outside = do_blocks($buttons);
        $this->assertStringContainsString('item_id=' . $picked . '&amp;quantity=1', $outside);
        $this->assertStringContainsString('data-cart-id="' . $picked . '"', $outside);
        $this->assertStringNotContainsString('fct_buy_section', $outside);
    }

    public function test_buttons_inside_wear_the_section_look_and_keep_block_styles(): void
    {
        $buttons = '<!-- wp:fluent-cart/buy-now-button {"backgroundColor":"vivid-red"} /-->'
            . '<!-- wp:fluent-cart/add-to-cart-button {"style":{"color":{"text":"#00aa00"}}} /-->';

        $inside = $this->container($this->withChildren($this->inColumns($buttons)));
        $buyNow = $inside->ownerDocument->getElementsByTagName('a')->item(0);
        $addToCart = $inside->getElementsByTagName('button')->item(0);

        $this->assertSame('fluent-cart-direct-checkout-button wp-block-fluent-cart-buy-now-button has-background has-vivid-red-background-color', $buyNow->getAttribute('class'));
        $this->assertSame('fluent-cart-add-to-cart-button wp-block-fluent-cart-add-to-cart-button has-text-color', $addToCart->getAttribute('class'));
        $this->assertStringContainsString('color:#00aa00', $addToCart->getAttribute('style'));

        $variant = (int) $this->product->variants->first()->id;
        $outside = do_blocks('<!-- wp:fluent-cart/buy-now-button {"variant_ids":["' . $variant . '"]} /--><!-- wp:fluent-cart/add-to-cart-button {"variant_ids":["' . $variant . '"]} /-->');
        $this->assertStringContainsString('class="wp-block-button__link wp-element-button wp-block-fluent-cart-buy-now-button"', $outside);
        $this->assertStringContainsString('class="fct-loader wp-block-button__link wp-element-button wp-block-fluent-cart-add-to-cart-button"', $outside);
        $this->assertDoesNotMatchRegularExpression('/[" ]fluent-cart-(direct-checkout|add-to-cart)-button[ "]/', $outside);
    }

    public function test_a_buy_section_inside_another_renders_nothing(): void
    {
        $inner = '<!-- wp:fluent-cart/buy-section ' . wp_json_encode(['query_type' => 'custom', 'product_id' => (string) $this->product->ID]) . ' -->'
            . '<!-- wp:fluent-cart/quantity /--><!-- /wp:fluent-cart/buy-section -->';

        $html = $this->withChildren($this->inColumns($inner));
        $this->assertSame(1, $this->elementsWithClass($html, 'fct_buy_section')->length);
        $this->assertSame(0, $this->elementsWithClass($html, 'fct-quantity-block')->length);
        $this->assertStringNotContainsString('fct-admin-notice', $html);

        wp_set_current_user(self::factory()->user->create(['role' => 'administrator']));
        try {
            $html = $this->withChildren($inner);
        } finally {
            wp_set_current_user(0);
        }
        $this->assertSame(1, $this->elementsWithClass($html, 'fct_buy_section')->length);
        $this->assertSame(1, $this->elementsWithClass($html, 'fct-admin-notice')->length);
    }

    // The advanced selector shows this hidden button as "Not Available" when the picked combination is out of stock.
    public function test_add_to_cart_inside_keeps_the_hidden_button_of_a_subscription_only_advanced_product(): void
    {
        $this->product = (new ProductFactory())->createWithVariants([[
            'variation_title' => 'Monthly',
            'payment_type'    => 'subscription',
            'other_info'      => ['payment_type' => 'subscription', 'repeat_interval' => 'monthly', 'times' => 0],
        ]]);
        $detail = ProductDetail::query()->where('post_id', $this->product->ID)->first();
        $detail->variation_type = Helper::PRODUCT_TYPE_ADVANCE_VARIATION;
        $detail->other_info = ['attribute_config' => [['group_id' => 1, 'variants' => [1]]]];
        $detail->save();

        $button = $this->container($this->withChildren('<!-- wp:fluent-cart/add-to-cart-button {"text":"Grab it"} /-->'))
            ->getElementsByTagName('button')->item(0);

        $this->assertNotNull($button);
        $this->assertSame('fluent-cart-add-to-cart-button is-hidden wp-block-fluent-cart-add-to-cart-button', $button->getAttribute('class'));
        $this->assertSame('Grab it', trim($button->getElementsByTagName('span')->item(0)->textContent));
    }

    public function test_buy_now_inside_keeps_the_block_modal_checkout_setting(): void
    {
        $plain = $this->container($this->withChildren('<!-- wp:fluent-cart/buy-now-button /-->'))->getElementsByTagName('a')->item(0);
        $this->assertFalse($plain->hasAttribute('data-fct-instant-checkout-button'));

        $modal = $this->container($this->withChildren('<!-- wp:fluent-cart/buy-now-button {"enable_modal_checkout":true} /-->'))->getElementsByTagName('a')->item(0);
        $this->assertTrue($modal->hasAttribute('data-fct-instant-checkout-button'));
        $this->assertSame('yes', $modal->getAttribute('data-enable-modal-checkout'));
    }

    // The JS reads data-cart-text to restore the block's own text when an in-stock variant is picked.
    public function test_add_to_cart_inside_keeps_its_text_when_the_default_variant_is_sold_out(): void
    {
        $savedModules = get_option(ModuleSettings::MODULE_SETTINGS_OPTION, null);
        $modules = ModuleSettings::getAllSettings(false);
        $modules['stock_management']['active'] = 'yes';
        update_option(ModuleSettings::MODULE_SETTINGS_OPTION, $modules);
        ModuleSettings::getAllSettings(false);

        try {
            $default = $this->product->variants->first();
            ProductDetail::query()->where('post_id', $this->product->ID)->update(['default_variation_id' => $default->id]);
            ProductVariation::query()->where('id', $default->id)->update(['manage_stock' => 1, 'available' => 0, 'stock_status' => Helper::OUT_OF_STOCK]);

            $button = $this->container($this->withChildren('<!-- wp:fluent-cart/add-to-cart-button {"text":"Grab it"} /-->'))
                ->getElementsByTagName('button')->item(0);
        } finally {
            if ($savedModules === null) {
                delete_option(ModuleSettings::MODULE_SETTINGS_OPTION);
            } else {
                update_option(ModuleSettings::MODULE_SETTINGS_OPTION, $savedModules);
            }
            ModuleSettings::getAllSettings(false);
        }

        $this->assertStringContainsString('out-of-stock', $button->getAttribute('class'));
        $this->assertSame('Not Available', trim($button->getElementsByTagName('span')->item(0)->textContent));
        $this->assertSame('Grab it', $button->getAttribute('data-cart-text'));
    }

    public function test_the_buy_section_registers_as_a_parent_for_its_children(): void
    {
        $seen = null;
        $spy = function ($html, $block) use (&$seen) {
            if ($block['blockName'] === 'core/paragraph') {
                $seen = \FluentCart\App\Services\Renderer\RenderHelper::parentProduct('buy_section');
            }
            return $html;
        };
        add_filter('render_block', $spy, 10, 2);
        $this->withChildren('<!-- wp:paragraph --><p>x</p><!-- /wp:paragraph -->');
        remove_filter('render_block', $spy, 10);

        $this->assertNotNull($seen);
        $this->assertSame($this->product->ID, (int) $seen->ID);
        $this->assertNull(\FluentCart\App\Services\Renderer\RenderHelper::parentProduct('buy_section'));
    }
}
