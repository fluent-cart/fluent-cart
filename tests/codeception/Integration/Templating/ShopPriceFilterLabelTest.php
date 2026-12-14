<?php

namespace Tests\Integration\Templating;

use FluentCart\App\Models\Product;
use FluentCart\App\Services\Renderer\ShopAppRenderer;
use lucatume\WPBrowser\TestCase\WPTestCase;

/**
 * The price filter label is shown to shoppers, so it is translated like the other shop strings.
 */
class ShopPriceFilterLabelTest extends WPTestCase
{
    public function test_the_price_filter_label_is_translated(): void
    {
        $translate = function ($translation, $text, $domain) {
            return $text === 'Price' && $domain === 'fluent-cart' ? 'Prijs' : $translation;
        };
        add_filter('gettext', $translate, 10, 3);

        ob_start();
        $products = Product::query()->with(['detail', 'variants'])->paginate(10);
        (new ShopAppRenderer($products, ['custom_filters' => ['price_range' => true]]))->render();
        $html = ob_get_clean();

        remove_filter('gettext', $translate, 10);

        $this->assertStringContainsString('Prijs', $html, 'the price filter label goes through __()');
    }
}
