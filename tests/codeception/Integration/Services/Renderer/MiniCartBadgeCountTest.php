<?php

namespace Tests\Integration\Services\Renderer;

use FluentCart\App\Services\Renderer\MiniCartRenderer;
use lucatume\WPBrowser\TestCase\WPTestCase;

/**
 * The mini cart badge is an item count, also before the page script updates it.
 */
class MiniCartBadgeCountTest extends WPTestCase
{
    public function test_an_empty_cart_badge_shows_zero()
    {
        $badge = $this->badgeText(0, ['show_item_count' => 'always']);

        $this->assertSame('0', $badge);
    }

    public function test_the_badge_shows_the_item_count()
    {
        $badge = $this->badgeText(3, ['show_item_count' => 'always'], 'total_quantity');

        $this->assertSame('3', $badge);
    }

    public function test_an_empty_cart_has_no_badge_when_it_shows_only_with_items()
    {
        $badge = $this->badgeText(0, ['show_item_count' => 'has_items']);

        $this->assertNull($badge);
    }

    private function badgeText(int $itemCount, array $atts, string $countMode = 'distinct_products')
    {
        $renderer = new MiniCartRenderer([], ['item_count' => $itemCount, 'count_mode' => $countMode]);

        ob_start();
        $renderer->renderMiniCart(array_merge(['is_shortcode' => true], $atts));
        $html = (string) ob_get_clean();

        if (!preg_match('/<span\s+class="fct-mini-cart-badge"[^>]*>(.*?)<\/span>/s', $html, $match)) {
            return null;
        }

        return trim($match[1]);
    }
}
