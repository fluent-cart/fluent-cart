<?php

namespace Tests\Functional\Frontend\Shop;

use PHPUnit\Framework\Assert;
use Tests\Support\Factory\ProductFactory;
use Tests\Support\FunctionalTester;
use Tests\Support\Traits\ResetsRenderIds;

/**
 * Shop App "load more" markup joins a page that already holds the plain ids, so it never prints them.
 */
class ProductViewsUniqueIdsCest
{
    use ResetsRenderIds;

    public function loadedCardsNeverPrintThePlainQuantityId(FunctionalTester $I): void
    {
        $I->logout();
        $product = (new ProductFactory())->create(['post_title' => 'Rest ids', 'post_status' => 'publish']);
        $markup = '<!-- wp:fluent-cart/buy-section ' . wp_json_encode(['query_type' => 'custom', 'product_id' => (string) $product->ID]) . ' /-->';
        set_transient('fct_product_loop_client_rest-ids', ['markup' => $markup], HOUR_IN_SECONDS);
        // The page itself has printed nothing yet, so only the request decides the suffix.
        self::resetIds();

        [$status, $body] = $I->get('/fluent-cart/v2/public/product-views', ['client_id' => 'rest-ids']);
        delete_transient('fct_product_loop_client_rest-ids');

        $views = (string) ($body['products']['views'] ?? '');
        Assert::assertSame(200, $status, 'Body: ' . wp_json_encode($body));
        Assert::assertStringContainsString('id="fct-product-qty-input', $views, 'precondition: the buy section printed its quantity input');
        Assert::assertStringNotContainsString('id="fct-product-qty-input"', $views);
    }
}
