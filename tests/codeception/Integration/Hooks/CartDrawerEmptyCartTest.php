<?php

namespace Tests\Integration\Hooks;

use FluentCart\App\Hooks\Cart\CartLoader;
use lucatume\WPBrowser\TestCase\WPTestCase;

/**
 * The Mini Cart button opens the drawer that the footer prints. With an empty
 * cart on first load the footer printed nothing, so the click had no drawer
 * to open until an add-to-cart inserted one.
 */
class CartDrawerEmptyCartTest extends WPTestCase
{
    public function test_drawer_markup_is_printed_when_the_cart_is_empty()
    {
        ob_start();
        CartLoader::initCartDrawer();
        $html = ob_get_clean();

        $this->assertStringContainsString('data-fluent-cart-cart-drawer-container', $html, 'An empty cart still prints the drawer container.');
        $this->assertMatchesRegularExpression('/data-fluent-cart-cart-drawer\s/', $html, 'An empty cart still prints the drawer the Mini Cart opens.');
        $this->assertStringContainsString('fluent-cart-cart-empty-content', $html, 'The drawer shows the empty-cart state.');
    }
}
