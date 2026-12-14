<?php

namespace Tests\Integration\Checkout;

use FluentCart\App\Services\Renderer\CheckoutRenderContext;
use Tests\Support\DatabaseTestCase;
use Tests\Support\Traits\RendersCheckoutInnerBlocks;

/**
 * The custom fields section renders once per block checkout, even when the
 * payment-methods block was removed from the layout.
 */
class CheckoutBlockCustomFieldsPlacementTest extends DatabaseTestCase
{
    use RendersCheckoutInnerBlocks;

    public function setUp(): void
    {
        parent::setUp();
        CheckoutRenderContext::reset();
        add_filter('fluent_cart/checkout/custom_fields', function ($fields) {
            return array_merge($fields, [
                ['name' => 'gift_note', 'type' => 'text', 'label' => 'Gift note', 'required' => true, 'enabled' => true],
            ]);
        });
        \WP_Block_Supports::$block_to_render = ['blockName' => 'fluent-cart/checkout-payment-methods'];
    }

    public function tearDown(): void
    {
        remove_all_filters('fluent_cart/checkout/custom_fields');
        remove_all_filters('fluent_cart/checkout/custom_sections');
        \WP_Block_Supports::$block_to_render = null;
        parent::tearDown();
    }

    public function test_without_the_payment_block_the_section_renders_above_the_button(): void
    {
        $html = $this->checkoutInnerBlocks()->renderCheckoutSubmitButton([], '', null);

        $this->assertSame(1, substr_count($html, 'id="custom_fields_section"'));
        $this->assertLessThan(strpos($html, 'data-fluent-cart-checkout-page-checkout-button'), strpos($html, 'id="custom_fields_section"'));
        $this->assertStringNotContainsString('Additional information', $html);
    }

    public function test_with_the_payment_block_the_section_renders_once_before_payment(): void
    {
        $innerBlocks = $this->checkoutInnerBlocks();
        $payment = $innerBlocks->renderCheckoutPaymentMethods([], '', null);
        $button = $innerBlocks->renderCheckoutSubmitButton([], '', null);

        $this->assertSame(1, substr_count($payment, 'id="custom_fields_section"'));
        $this->assertLessThan(strpos($payment, 'data-fluent-cart-checkout-payment-methods'), strpos($payment, 'id="custom_fields_section"'));
        $this->assertSame(0, substr_count($button, 'id="custom_fields_section"'));
    }

    public function test_each_render_pass_renders_the_section_once(): void
    {
        $innerBlocks = $this->checkoutInnerBlocks();
        $renderPass = function () use ($innerBlocks) {
            return CheckoutRenderContext::rendering(null, [], function () use ($innerBlocks) {
                return $innerBlocks->renderCheckoutPaymentMethods([], '', null) . $innerBlocks->renderCheckoutSubmitButton([], '', null);
            });
        };

        $this->assertSame(1, substr_count($renderPass(), 'id="custom_fields_section"'));
        $this->assertSame(1, substr_count($renderPass(), 'id="custom_fields_section"'));
    }

    public function test_a_section_with_only_hidden_fields_renders_nothing(): void
    {
        remove_all_filters('fluent_cart/checkout/custom_fields');
        add_filter('fluent_cart/checkout/custom_fields', function () {
            return [['name' => 'src', 'type' => 'hidden', 'label' => 'Src', 'default_value' => 'utm-x', 'enabled' => true]];
        });

        $this->assertSame(0, substr_count($this->checkoutInnerBlocks()->renderCheckoutSubmitButton([], '', null), 'custom_fields_section'));

        CheckoutRenderContext::reset();
        add_filter('fluent_cart/checkout/custom_fields', function ($fields) {
            return array_merge($fields, [['name' => 'note', 'type' => 'text', 'label' => 'Note', 'enabled' => true]]);
        });
        $html = $this->checkoutInnerBlocks()->renderCheckoutSubmitButton([], '', null);
        $this->assertSame(1, substr_count($html, 'id="custom_fields_section"'));
        $this->assertStringContainsString('name="custom_fields[src]"', $html);
    }

    public function test_name_block_renders_every_card_and_the_button_none(): void
    {
        $fieldSettings = fluent_cart_get_option('_fc_checkout_fields', [], false);
        $settings = \FluentCart\App\Services\Renderer\CheckoutFieldsSchema::getFieldsSettings();
        $settings['business_details']['company_name']['enabled'] = 'no';
        fluent_cart_update_option('_fc_checkout_fields', $settings);
        \FluentCart\App\Services\Renderer\CheckoutFieldsSchema::resetFieldsCache();
        add_filter('fluent_cart/checkout/custom_sections', function () {
            return [['id' => 'gift', 'title' => 'Gift']];
        });
        add_filter('fluent_cart/checkout/custom_fields', function ($fields) {
            return array_merge($fields, [
                ['name' => 'nickname', 'type' => 'text', 'label' => 'Nickname', 'enabled' => true, 'section' => 'basic_info'],
                ['name' => 'contact', 'type' => 'radio', 'label' => 'Contact', 'enabled' => true, 'section' => 'basic_info', 'options' => ['Email']],
                ['name' => 'po_number', 'type' => 'text', 'label' => 'PO', 'enabled' => true, 'section' => 'business_details'],
                ['name' => 'wrap', 'type' => 'text', 'label' => 'Wrap', 'enabled' => true, 'section' => 'gift'],
            ]);
        });

        try {
            $innerBlocks = $this->checkoutInnerBlocks();
            $name = $innerBlocks->renderCheckoutNameFields([], '', null);
            $button = $innerBlocks->renderCheckoutSubmitButton([], '', null);
        } finally {
            fluent_cart_update_option('_fc_checkout_fields', $fieldSettings);
            \FluentCart\App\Services\Renderer\CheckoutFieldsSchema::resetFieldsCache();
        }

        $this->assertLessThan(strpos($name, 'name="custom_fields[nickname]"'), strpos($name, 'id="billing_email"'));
        // The name block joins the card's input run into the name/email group, the radio follows it.
        $this->assertMatchesRegularExpression('#id="billing_email"(?:(?!fct_checkout_input_group).)*name="custom_fields\[nickname\]"#s', $name);
        $this->assertLessThan(strpos($name, 'name="custom_fields[contact]"'), strpos($name, 'name="custom_fields[nickname]"'));
        $this->assertLessThan(strpos($name, 'name="custom_fields[po_number]"'), strpos($name, 'id="fct_b2b_business_section"'));
        // The name block renders every card like the shortcode, so custom cards and no-card fields leave the button.
        $this->assertStringContainsString('id="custom_fields_section_gift"', $name);
        $this->assertStringContainsString('name="custom_fields[wrap]"', $name);
        $this->assertStringContainsString('name="custom_fields[gift_note]"', $name);
        $this->assertStringNotContainsString('custom_fields', $button);
    }
}
