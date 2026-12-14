<?php

namespace Tests\Integration\Checkout;

use FluentCart\App\Hooks\Handlers\BlockEditors\Checkout\CheckoutBlockEditor;
use FluentCart\App\Services\Renderer\CheckoutFieldsSchema;
use FluentCart\App\Services\Renderer\CheckoutRenderContext;
use Tests\Support\DatabaseTestCase;
use Tests\Support\Traits\RendersCheckoutInnerBlocks;

/**
 * The block checkout follows the saved card order: the Checkout Fields block (and the deprecated
 * name block) render the whole form once, the other deprecated field blocks render nothing.
 */
class CheckoutFieldsBlockTest extends DatabaseTestCase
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
        $settings['agree_terms']['enabled'] = 'yes';
        fluent_cart_update_option('_fc_checkout_fields', $settings);
        CheckoutFieldsSchema::resetFieldsCache();

        add_filter('fluent_cart/checkout/custom_sections', function () {
            return [['id' => 'gift', 'title' => 'Gift']];
        });
        add_filter('fluent_cart/checkout/custom_fields', function () {
            return [
                ['name' => 'wrap', 'type' => 'text', 'label' => 'Wrap', 'enabled' => true, 'section' => 'gift'],
                ['name' => 'loose', 'type' => 'text', 'label' => 'Loose', 'enabled' => true],
            ];
        });
        update_option(CheckoutFieldsSchema::addressFieldOrderKey('section'), ['business_details', 'gift', 'basic_info', 'address', 'agree_terms']);
        \WP_Block_Supports::$block_to_render = ['blockName' => 'fluent-cart/checkout-fields'];
    }

    public function tearDown(): void
    {
        remove_all_filters('fluent_cart/checkout/custom_sections');
        remove_all_filters('fluent_cart/checkout/custom_fields');
        remove_all_filters('render_block_core/heading');
        delete_option(CheckoutFieldsSchema::addressFieldOrderKey('section'));
        fluent_cart_update_option('_fc_checkout_fields', $this->fieldSettings);
        CheckoutFieldsSchema::resetFieldsCache();
        \WP_Block_Supports::$block_to_render = null;
        parent::tearDown();
    }

    public function test_fields_block_renders_every_card_in_the_saved_order(): void
    {
        $innerBlocks = $this->checkoutInnerBlocks();
        $html = $this->renderInCheckoutPass(function () use ($innerBlocks) {
            return $innerBlocks->renderCheckoutFields([], '', null);
        });

        $markers = ['data-fluent-cart-b2b-toggle', 'id="custom_fields_section_gift"', 'id="billing_email"', 'class="fct_checkout_billing_and_shipping"', 'fct_checkout_shipping_methods', 'id="agree_terms"', 'name="custom_fields[loose]"'];
        $last = -1;
        foreach ($markers as $marker) {
            $this->assertSame(1, substr_count($html, $marker), $marker . ' must render once.');
            $this->assertGreaterThan($last, strpos($html, $marker), $marker . ' is out of order.');
            $last = strpos($html, $marker);
        }
    }

    public function test_name_block_renders_the_same_form(): void
    {
        $innerBlocks = $this->checkoutInnerBlocks();
        $fields = $this->renderInCheckoutPass(function () use ($innerBlocks) {
            return $innerBlocks->renderCheckoutFields([], '', null);
        });
        $name = $this->renderInCheckoutPass(function () use ($innerBlocks) {
            return $innerBlocks->renderCheckoutNameFields([], '', null);
        });

        $this->assertNotSame('', $fields);
        $this->assertSame($fields, $name);
    }

    public function test_address_and_terms_blocks_render_nothing_beside_a_fields_block(): void
    {
        $innerBlocks = $this->checkoutInnerBlocks();
        foreach (['renderCheckoutAddressFields', 'renderCheckoutBillingAddressField', 'renderCheckoutShippingAddressField', 'renderCheckoutShipToDifferentField', 'renderCheckoutAgreeTermsField'] as $method) {
            $html = $this->renderInCheckoutPass(function () use ($innerBlocks, $method) {
                return $innerBlocks->{$method}([], '', null);
            }, ['has_fields_block' => true]);
            $this->assertSame('', $html, $method . ' renders nothing when a fields block exists.');
        }
    }

    public function test_without_a_fields_block_the_first_old_field_block_renders_the_form_once(): void
    {
        $innerBlocks = $this->checkoutInnerBlocks();
        $parts = [];
        $this->renderInCheckoutPass(function () use ($innerBlocks, &$parts) {
            foreach (['billing' => 'renderCheckoutBillingAddressField', 'address' => 'renderCheckoutAddressFields', 'terms' => 'renderCheckoutAgreeTermsField'] as $key => $method) {
                $parts[$key] = $innerBlocks->{$method}([], '', null);
            }
            return '';
        }, ['has_fields_block' => false]);

        $this->assertSame('', $parts['billing'], 'Address children stay empty.');
        foreach (['id="billing_email"', 'class="fct_checkout_billing_and_shipping"', 'id="agree_terms"', 'id="custom_fields_section_gift"'] as $marker) {
            $this->assertSame(1, substr_count($parts['address'], $marker), $marker . ' renders in the address block.');
        }
        $this->assertSame('', $parts['terms'], 'The terms block after it renders nothing.');
    }

    public function test_without_a_fields_block_the_address_or_terms_block_alone_renders_the_form(): void
    {
        $innerBlocks = $this->checkoutInnerBlocks();
        foreach (['renderCheckoutAddressFields', 'renderCheckoutAgreeTermsField'] as $method) {
            $html = $this->renderInCheckoutPass(function () use ($innerBlocks, $method) {
                return $innerBlocks->{$method}([], '', null);
            }, ['has_fields_block' => false, 'has_legacy_form_block' => true]);
            foreach (['id="billing_email"', 'class="fct_checkout_billing_and_shipping"', 'id="agree_terms"'] as $marker) {
                $this->assertSame(1, substr_count($html, $marker), $method . ' alone renders ' . $marker . ' once.');
            }
        }
    }

    public function test_the_checkout_knows_when_old_address_or_terms_blocks_hold_the_form(): void
    {
        $this->assertTrue(CheckoutBlockEditor::hasLegacyFormBlock(parse_blocks('<!-- wp:core/group --><!-- wp:fluent-cart/checkout-agree-terms-field /--><!-- /wp:core/group -->')), 'Terms block found when nested.');
        $this->assertTrue(CheckoutBlockEditor::hasLegacyFormBlock(parse_blocks('<!-- wp:fluent-cart/checkout-address-fields /-->')), 'Address block found.');
        $this->assertFalse(CheckoutBlockEditor::hasLegacyFormBlock(parse_blocks('<!-- wp:fluent-cart/checkout-payment-methods /-->')), 'No old field block.');
    }

    public function test_the_fallback_form_keeps_custom_cards_when_payment_sits_above_it(): void
    {
        $innerBlocks = $this->checkoutInnerBlocks();
        $parts = [];
        $this->renderInCheckoutPass(function () use ($innerBlocks, &$parts) {
            $parts['payment'] = $innerBlocks->renderCheckoutPaymentMethods([], '', null);
            $parts['button'] = $innerBlocks->renderCheckoutSubmitButton([], '', null);
            $parts['address'] = $innerBlocks->renderCheckoutAddressFields([], '', null);
            return '';
        }, ['has_fields_block' => false, 'has_legacy_form_block' => true]);

        $this->assertStringNotContainsString('custom_fields', $parts['payment'] . $parts['button'], 'Payment and submit leave custom cards to the form.');
        $this->assertSame(1, substr_count($parts['address'], 'id="custom_fields_section_gift"'), 'Custom card renders in the fallback form.');
        $this->assertSame(1, substr_count($parts['address'], 'name="custom_fields[loose]"'), 'No-card field renders in the fallback form.');
    }

    public function test_a_page_with_old_and_new_blocks_renders_the_form_once(): void
    {
        $innerBlocks = $this->checkoutInnerBlocks();
        $html = $this->renderInCheckoutPass(function () use ($innerBlocks) {
            return $innerBlocks->renderCheckoutNameFields([], '', null)
                . $innerBlocks->renderCheckoutFields([], '', null)
                . $innerBlocks->renderCheckoutShippingMethods([], '', null)
                . $innerBlocks->renderCheckoutPaymentMethods([], '', null)
                . $innerBlocks->renderCheckoutSubmitButton([], '', null);
        });

        foreach (['id="billing_email"', 'id="agree_terms"', 'fct_checkout_shipping_methods', 'name="custom_fields[wrap]"', 'name="custom_fields[loose]"'] as $marker) {
            $this->assertSame(1, substr_count($html, $marker), $marker . ' must render once.');
        }
    }

    public function test_the_checkout_knows_when_it_holds_a_fields_block(): void
    {
        $nested = parse_blocks('<!-- wp:core/columns --><!-- wp:core/column --><!-- wp:fluent-cart/checkout-name-fields /--><!-- /wp:core/column --><!-- /wp:core/columns -->');
        $without = parse_blocks('<!-- wp:fluent-cart/checkout-payment-methods /--><!-- wp:fluent-cart/checkout-submit-button /-->');

        $this->assertTrue(CheckoutBlockEditor::hasFieldsBlock($nested));
        $this->assertFalse(CheckoutBlockEditor::hasFieldsBlock($without));
    }

    public function test_the_fields_block_keeps_custom_cards_when_placed_below_payment_and_shipping(): void
    {
        $innerBlocks = $this->checkoutInnerBlocks();
        $parts = [];
        $this->renderInCheckoutPass(function () use ($innerBlocks, &$parts) {
            $parts['shipping'] = $innerBlocks->renderCheckoutShippingMethods([], '', null);
            $parts['payment'] = $innerBlocks->renderCheckoutPaymentMethods([], '', null);
            $parts['button'] = $innerBlocks->renderCheckoutSubmitButton([], '', null);
            $parts['fields'] = $innerBlocks->renderCheckoutFields([], '', null);
            return '';
        }, ['has_fields_block' => true]);

        $this->assertStringNotContainsString('custom_fields', $parts['payment'] . $parts['button'], 'The fields block owns custom cards.');
        $this->assertSame(1, substr_count($parts['fields'], 'id="custom_fields_section_gift"'), 'Custom card renders in the form.');
        $this->assertSame(1, substr_count($parts['fields'], 'name="custom_fields[loose]"'), 'No-card field renders in the form.');
        // Shipping Methods above the form keeps the shipping options; the form leaves them out.
        $this->assertSame(1, substr_count($parts['shipping'], 'fct_checkout_shipping_methods'), 'Shipping block above the form renders.');
        $this->assertStringNotContainsString('fct_checkout_shipping_methods', $parts['fields'], 'The form omits shipping options.');
    }

    public function test_shipping_methods_below_the_form_renders_nothing(): void
    {
        $innerBlocks = $this->checkoutInnerBlocks();
        $parts = [];
        $this->renderInCheckoutPass(function () use ($innerBlocks, &$parts) {
            $parts['fields'] = $innerBlocks->renderCheckoutFields([], '', null);
            $parts['shipping'] = $innerBlocks->renderCheckoutShippingMethods([], '', null);
            return '';
        }, ['has_fields_block' => true]);

        $this->assertSame(1, substr_count($parts['fields'], 'fct_checkout_shipping_methods'), 'The form renders shipping options after the address.');
        $this->assertSame('', $parts['shipping'], 'Shipping block below the form renders nothing.');
    }

    public function test_titles_from_the_old_field_blocks_carry_into_the_form(): void
    {
        $tree = parse_blocks(
            '<!-- wp:core/columns --><!-- wp:core/column -->'
            . '<!-- wp:fluent-cart/checkout-address-fields --><div>'
            . '<!-- wp:fluent-cart/checkout-billing-address-field {"addressTitle":"Invoice to"} /-->'
            . '<!-- wp:fluent-cart/checkout-ship-to-different-field {"ship_to_different_title":"Send elsewhere?"} /-->'
            . '<!-- wp:fluent-cart/checkout-shipping-address-field {"addressTitle":"Deliver to"} /-->'
            . '</div><!-- /wp:fluent-cart/checkout-address-fields -->'
            . '<!-- wp:fluent-cart/checkout-agree-terms-field {"terms_title":"I accept the Acme sales terms."} /-->'
            . '<!-- /wp:core/column --><!-- /wp:core/columns -->'
        );
        $titles = CheckoutBlockEditor::legacyFieldTitles($tree);
        $this->assertSame(['terms' => 'I accept the Acme sales terms.', 'billing' => 'Invoice to', 'shipping' => 'Deliver to', 'ship_to_different' => 'Send elsewhere?'], $titles, 'Every customised title is found.');
        $this->assertSame([], CheckoutBlockEditor::legacyFieldTitles(parse_blocks('<!-- wp:fluent-cart/checkout-agree-terms-field /-->')), 'Default titles are not saved, so nothing carries over.');

        $innerBlocks = $this->checkoutInnerBlocks();
        $html = $this->renderInCheckoutPass(function () use ($innerBlocks) {
            return $innerBlocks->renderCheckoutFields([], '', null);
        }, ['has_fields_block' => true, 'field_titles' => $titles]);

        $this->assertStringContainsString('I accept the Acme sales terms.', $html, 'Terms card keeps the old block text.');
        $this->assertStringContainsString('Invoice to', $html, 'Billing heading keeps the old block title.');
    }

    public function test_the_address_block_keeps_merchant_content_and_drops_the_address(): void
    {
        $headingRenders = 0;
        add_filter('render_block_core/heading', function ($html) use (&$headingRenders) {
            $headingRenders++;
            return $html;
        });
        $render = function ($markup) {
            return $this->renderInCheckoutPass(function () use ($markup) {
                return render_block(parse_blocks($markup)[0]);
            }, ['has_fields_block' => true]);
        };
        $html = $render(
            '<!-- wp:fluent-cart/checkout-address-fields --><div class="wp-block-fluent-cart-checkout-address-fields">'
            . '<!-- wp:heading --><h2 class="wp-block-heading">Where to?</h2><!-- /wp:heading -->'
            . '<!-- wp:fluent-cart/checkout-billing-address-field /--></div><!-- /wp:fluent-cart/checkout-address-fields -->'
        );

        $this->assertStringContainsString('Where to?', $html, 'Merchant heading still renders.');
        $this->assertSame(1, $headingRenders, 'WordPress renders the merchant child once.');
        $this->assertStringNotContainsString('billing_', $html, 'Billing fields come from the fields block.');
        $this->assertSame('', $render('<!-- wp:fluent-cart/checkout-address-fields --><!-- wp:fluent-cart/checkout-billing-address-field /--><!-- /wp:fluent-cart/checkout-address-fields -->'), 'Only address children: nothing renders.');
    }
}
