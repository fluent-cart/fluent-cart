<?php

namespace Tests\Integration\Services\Renderer;

use FluentCart\App\Services\Renderer\CartItemRenderer;
use lucatume\WPBrowser\TestCase\WPTestCase;

/**
 * The setup fee name and amount are store data. They are printed as they are,
 * not looked up as translatable WordPress strings.
 */
class CartItemSetupFeeTextTest extends WPTestCase
{
    public function tearDown(): void
    {
        remove_filter('gettext', [$this, 'markDefaultDomain'], 10);
        parent::tearDown();
    }

    public function test_setup_fee_name_and_amount_do_not_go_through_translation(): void
    {
        add_filter('gettext', [$this, 'markDefaultDomain'], 10, 3);

        $item = [
            'id'         => 1,
            'post_id'    => 1,
            'post_title' => 'Velocity Club',
            'title'      => 'Monthly',
            'quantity'   => 1,
            'unit_price' => 5000,
            'subtotal'   => 5000,
            'line_total' => 5000,
            'other_info' => [
                'payment_type'     => 'subscription',
                'manage_setup_fee' => 'yes',
                'signup_fee'       => 1500,
                'signup_fee_name'  => 'Onboarding fee',
            ],
        ];

        ob_start();
        (new CartItemRenderer($item))->render();
        $html = ob_get_clean();

        $this->assertStringContainsString('<span class="setup-fee">Onboarding fee</span>', $html);
        $this->assertStringNotContainsString('TRANSLATED:', $html);
    }

    public function markDefaultDomain($translation, $text, $domain)
    {
        return $domain === 'default' ? 'TRANSLATED:' . $text : $translation;
    }
}
