<?php

namespace Tests\Integration\Checkout;

use FluentCart\App\Services\Renderer\CheckoutFieldsSchema;
use FluentCart\App\Services\Renderer\CheckoutRenderContext;
use FluentCart\App\Services\Renderer\CheckoutRenderer;
use Tests\Support\DatabaseTestCase;
use Tests\Support\Traits\RendersCheckoutInnerBlocks;

/**
 * The checkout field hooks fire once per render on the block and the shortcode. Customer details wrap
 * the basic info card, business details hooks wrap the business card, wherever each card sits.
 */
class CheckoutFieldHooksTest extends DatabaseTestCase
{
    use RendersCheckoutInnerBlocks;

    private $fieldSettings;

    public function setUp(): void
    {
        parent::setUp();
        CheckoutRenderContext::reset();
        $this->fieldSettings = fluent_cart_get_option('_fc_checkout_fields', [], false);
        $settings = CheckoutFieldsSchema::getFieldsSettings();
        $settings['business_details']['company_name']['enabled'] = 'yes';
        fluent_cart_update_option('_fc_checkout_fields', $settings);
        CheckoutFieldsSchema::resetFieldsCache();
        \WP_Block_Supports::$block_to_render = ['blockName' => 'fluent-cart/checkout-fields'];
    }

    public function tearDown(): void
    {
        foreach ($this->checkoutFieldHooks() as $hook) {
            remove_all_filters($hook);
        }
        delete_option(CheckoutFieldsSchema::addressFieldOrderKey('section'));
        fluent_cart_update_option('_fc_checkout_fields', $this->fieldSettings);
        CheckoutFieldsSchema::resetFieldsCache();
        \WP_Block_Supports::$block_to_render = null;
        parent::tearDown();
    }

    public function test_the_shortcode_default_order_fires_the_hooks_like_before(): void
    {
        $cart = $this->checkoutCart(['fulfillment_type' => 'physical']);
        $this->assertTrue($cart->requireShipping(), 'A physical cart renders the shipping address.');
        $fired = &$this->recordCheckoutHooks($this->checkoutFieldHooks());

        ob_start();
        (new CheckoutRenderer($cart))->renderCheckoutForm();
        ob_end_clean();

        // The default order is basic info, business details, address, terms.
        $this->assertSame($this->checkoutFieldHooks(), $fired, 'Each hook fires once in the default card order.');
    }

    public function test_the_fields_block_fires_the_same_hooks_as_the_shortcode(): void
    {
        $innerBlocks = $this->checkoutInnerBlocks($this->checkoutCart(['fulfillment_type' => 'physical']));
        $fired = &$this->recordCheckoutHooks($this->checkoutFieldHooks());

        $this->renderInCheckoutPass(function () use ($innerBlocks) {
            return $innerBlocks->renderCheckoutFields([], '', null);
        }, ['has_fields_block' => true]);

        $this->assertSame($this->checkoutFieldHooks(), $fired, 'The block fires the same hooks once, in the same order.');
    }

    public function test_each_card_keeps_its_own_hooks_when_address_sits_between(): void
    {
        update_option(CheckoutFieldsSchema::addressFieldOrderKey('section'), ['basic_info', 'address', 'business_details', 'agree_terms']);
        $cart = $this->checkoutCart(['fulfillment_type' => 'physical']);
        $fired = &$this->recordCheckoutHooks($this->checkoutFieldHooks());

        ob_start();
        (new CheckoutRenderer($cart))->renderCheckoutForm();
        ob_end_clean();

        $this->assertSame([
            'fluent_cart/before_customer_details',
            'fluent_cart/after_customer_details',
            'fluent_cart/before_billing_fields',
            'fluent_cart/checkout_renderer/billing_fields',
            'fluent_cart/before_billing_fields_section',
            'fluent_cart/after_billing_fields_section',
            'fluent_cart/checkout_renderer/shipping_fields',
            'fluent_cart/before_shipping_fields_section',
            'fluent_cart/after_shipping_fields_section',
            'fluent_cart/before_business_details',
            'fluent_cart/checkout/b2b_extra_fields',
            'fluent_cart/after_business_details',
        ], $fired, 'Customer details wrap only basic info; the address stays outside both pairs.');
    }
}
