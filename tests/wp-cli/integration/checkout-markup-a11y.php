<?php
/**
 * Checkout markup accessibility (board 23279): the axe-core findings from November.
 */

use FluentCart\App\Helpers\CartHelper;
use FluentCart\App\Models\Cart;
use FluentCart\App\Models\ProductVariation;
use FluentCart\App\Modules\Tax\TaxModule;
use FluentCart\App\Services\Renderer\CartDrawerRenderer;
use FluentCart\App\Services\Renderer\CartSummaryRender;
use FluentCart\App\Services\Renderer\CheckoutRenderer;
use FluentCart\App\Services\Renderer\ModalCheckoutRenderer;
use FluentCart\App\Services\Renderer\ShippingMethodsRender;
use FluentCart\App\Services\Renderer\TaxRenderer;
use FluentCart\App\Services\Renderer\VatFieldRenderer;

$capture = static function (callable $render) {
    ob_start();
    $render();
    return (string) ob_get_clean();
};

// Unsaved cart: rendering must not write a row
$makeCart = static function () {
    $variation = ProductVariation::query()
        ->where('payment_type', 'onetime')
        ->where('item_price', '>', 0)
        ->whereHas('product', function ($query) {
            $query->where('post_status', 'publish');
        })
        ->first();

    FcTest::assert((bool) $variation, 'the store has a published one-time product to put in the cart');

    $cart = new Cart();
    $cart->cart_data = [CartHelper::generateCartItemFromVariation($variation, 1)];
    $cart->checkout_data = [
        'tax_data' => [
            'tax_total'           => 413,
            'exclusive_tax_total' => 413,
            'tax_lines'           => [
                5 => ['rate_id' => 5, 'label' => 'VAT', 'rate_percent' => 15, 'tax_amount' => 413],
            ],
        ],
    ];

    return $cart;
};

return [
    [
        'id'            => 'checkout-a11y-landmark-and-toggle',
        'name'          => 'Checkout is not a second main landmark, and the order summary toggle is a keyboard button',
        'kind'          => 'behavior',
        'known_failure' => false,
        'run'           => function () use ($capture, $makeCart) {
            $cart = $makeCart();

            $wrapper = $capture(function () use ($cart) {
                (new CheckoutRenderer($cart))->wrapperStart();
            });
            FcTest::assert(strpos($wrapper, 'role="main"') === false, 'the checkout wrapper does not declare role="main"');
            FcTest::assert(strpos($wrapper, 'role="region"') !== false, 'the checkout wrapper stays a named region');

            $heading = $capture(function () use ($cart) {
                (new CartSummaryRender($cart))->renderOrderSummarySectionHeading();
            });
            FcTest::assert(
                (bool) preg_match('/<div[^>]*data-fluent-cart-checkout-cart-items-toggle[^>]*>/', $heading, $toggle),
                'the order summary toggle renders'
            );
            FcTest::assert(strpos($toggle[0], 'role="button"') !== false, 'the toggle has role="button"');
            FcTest::assert(strpos($toggle[0], 'tabindex="0"') !== false, 'the toggle is in the tab order');
            FcTest::assert(strpos($toggle[0], 'aria-expanded="true"') !== false, 'the toggle reports the open panel');
            FcTest::assert(!preg_match('/<h[1-6][^>]*id="order_summary_label"/', $heading), 'no heading element sits inside the button');
            FcTest::assert(strpos($heading, 'id="order_summary_label"') !== false, 'the label keeps the id the panel and Pro point at');
        },
    ],
    [
        'id'            => 'checkout-a11y-items-and-vat',
        'name'          => 'Checkout line items sit in a list, and the VAT field uses no invalid autocomplete token',
        'kind'          => 'behavior',
        'known_failure' => false,
        'run'           => function () use ($capture, $makeCart) {
            $cart = $makeCart();

            $items = $capture(function () use ($cart) {
                (new CartSummaryRender($cart))->renderItemsLists();
            });
            FcTest::assert(strpos($items, 'role="listitem"') !== false, 'the line item is a listitem');
            FcTest::assert(
                (bool) preg_match('/class="fct_line_items"[^>]*role="list"/', $items),
                'the line items wrapper is a list'
            );

            $vat = $capture(function () {
                (new VatFieldRenderer('NL'))->renderInner([]);
            });
            FcTest::assert(strpos($vat, 'id="fct_billing_tax_id"') !== false, 'the VAT input renders');
            FcTest::assert(strpos($vat, 'autocomplete="tax-id"') === false, 'the VAT input has no autocomplete="tax-id"');
        },
    ],
    [
        'id'            => 'checkout-a11y-section-headings',
        'name'          => 'Checkout section headings are h2, one level under the page title',
        'kind'          => 'behavior',
        'known_failure' => false,
        'run'           => function () use ($capture, $makeCart) {
            $checkout = new CheckoutRenderer($makeCart());

            $sections = [
                'billing address' => $capture(function () use ($checkout) {
                    $checkout->renderBillingAddressFields();
                }),
                'shipping options' => $capture(function () {
                    (new ShippingMethodsRender([]))->render();
                }),
                'payment' => $capture(function () use ($checkout) {
                    $checkout->renderPaymentMethods();
                }),
            ];

            foreach ($sections as $name => $html) {
                FcTest::assert(
                    (bool) preg_match('/<h2[^>]*class="fct_form_section_header_label"/', $html),
                    'the ' . $name . ' section heading is an h2'
                );
                FcTest::assert(
                    !preg_match('/<h[3-6][^>]*class="fct_form_section_header_label"/', $html),
                    'the ' . $name . ' section heading skips no level'
                );
            }
        },
    ],
    [
        'id'            => 'checkout-a11y-modal-and-drawer-heading-levels',
        'name'          => 'The modal billing title and the cart drawer title do not skip a heading level after the h2 sections',
        'kind'          => 'behavior',
        'known_failure' => false,
        'run'           => function () use ($capture, $makeCart) {
            $billing = $capture(function () use ($makeCart) {
                (new ModalCheckoutRenderer($makeCart()))->renderCheckoutBilling();
            });
            FcTest::assert(
                (bool) preg_match('/<h2[^>]*class="fct-modal-billing-title"/', $billing),
                'the modal billing title is an h2, like the modal section headings'
            );

            $drawer = $capture(function () {
                (new CartDrawerRenderer([]))->renderHeader();
            });
            FcTest::assert(
                (bool) preg_match('/<h3[^>]*class="title"/', $drawer),
                'the cart drawer title is an h3, under the h2 checkout sections'
            );
        },
    ],
    [
        'id'            => 'checkout-a11y-tax-summary-contrast',
        'name'          => 'Checkout tax summary columns take the themeable text colour, not a low-contrast inline grey',
        'kind'          => 'behavior',
        'known_failure' => false,
        'run'           => function () use ($capture, $makeCart) {
            $cart = $makeCart();
            $itemized = function ($settings) {
                $settings = (array) $settings;
                $settings['checkout_tax_breakdown_display'] = 'itemized';
                return $settings;
            };

            add_filter('option_fluent_cart_tax_configuration_settings', $itemized);
            try {
                $html = $capture(function () use ($cart) {
                    (new TaxRenderer(new TaxModule()))->renderTaxSummaryBox($cart);
                });
            } finally {
                remove_filter('option_fluent_cart_tax_configuration_settings', $itemized);
            }

            FcTest::assert(strpos($html, 'fct_tax_summary_row--head') !== false, 'the rate breakdown with its column headers renders');
            FcTest::assert(stripos($html, '#94a3b8') === false, 'no tax summary cell sets the 2.35:1 grey inline');
        },
    ],
];
