<?php

namespace Tests\Integration\Renderer;

use FluentCart\App\Services\Renderer\ModalCheckoutRenderer;
use Tests\Support\DatabaseTestCase;
use Tests\Support\Factory\CartFactory;

/**
 * The pop-up checkout term must show a recurring coupon, as the main checkout does.
 */
class ModalCheckoutRecurringTermTest extends DatabaseTestCase
{
    public function test_the_modal_term_strikes_the_full_price_and_shows_the_recurring_discount()
    {
        $item = CartFactory::makeCartItem([
            'unit_price'          => 5900,
            'other_info'          => ['payment_type' => 'subscription', 'repeat_interval' => 'yearly'],
            'recurring_discounts' => ['signup' => 0, 'amount' => 2950],
        ]);
        $cart = (new CartFactory())->create(['cart_data' => [$item]]);

        ob_start();
        (new ModalCheckoutRenderer($cart))->renderPaymentTypeInfo();
        $html = ob_get_clean();

        $this->assertStringContainsString('<del>', $html, 'The term strikes through the full price');
        $this->assertStringContainsString('29.50', $html, 'The term shows the discounted price');
    }
}
