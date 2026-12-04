<?php

namespace Tests\Integration\Checkout;

use FluentCart\App\Hooks\Cart\WebCheckoutHandler;
use lucatume\WPBrowser\TestCase\WPTestCase;

class CheckoutStateSanitizationTest extends WPTestCase
{
    /**
     * @dataProvider stateValues
     */
    public function test_checkout_states_are_plain_text_and_known_state_codes_are_validated($country, $value, $expected): void
    {
        $handler = new WebCheckoutHandler();
        $data = [
            'billing_country' => $country,
            'shipping_country' => $country,
            'ship_to_different' => 'yes',
        ];

        $result = $handler->normalizeCheckoutChangeData([
            'billing_state' => $value,
            'shipping_state' => $value,
        ], $data);

        $this->assertSame($expected, $result['billing_state'], 'Billing state must contain only accepted plain text.');
        $this->assertSame($expected, $result['shipping_state'], 'Shipping state must contain only accepted plain text.');
    }

    public static function stateValues(): array
    {
        return [
            'Poland HTML' => ['PL', '<img src=x onerror="window.__fctStateTest=1">Mazowieckie', 'Mazowieckie'],
            'UK HTML' => ['GB', '<svg onload="window.__fctStateTest=1"></svg>Kent', 'Kent'],
            'Poland plain text' => ['PL', 'Łódzkie', 'Łódzkie'],
            'UK plain text' => ['GB', 'Greater London', 'Greater London'],
            'empty state' => ['PL', '', ''],
            'valid US code' => ['US', 'CA', 'CA'],
            'invalid US code' => ['US', 'Unknown', null],
            'US HTML' => ['US', '<img src=x onerror="window.__fctStateTest=1">CA', null],
        ];
    }

    public function test_shipping_state_uses_billing_country_when_addresses_are_shared(): void
    {
        $result = (new WebCheckoutHandler())->normalizeCheckoutChangeData([
            'shipping_state' => '<img src=x onerror="window.__fctStateTest=1">Mazowieckie',
        ], [
            'billing_country' => 'PL',
            'shipping_country' => 'US',
            'ship_to_different' => 'no',
        ]);

        $this->assertSame('Mazowieckie', $result['shipping_state'], 'Shared addresses must sanitize free-text shipping states.');
    }
}
