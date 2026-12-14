<?php

namespace Tests\Integration\Hooks;

use FluentCart\Api\Resource\FrontendResource\CartResource;
use FluentCart\App\Hooks\Cart\WebCheckoutHandler;
use FluentCart\Framework\Support\Arr;
use Tests\Support\DatabaseTestCase;
use FluentCart\App\Helpers\CartHelper;
use Tests\Support\Factory\CartFactory;
use Tests\Support\Factory\ProductFactory;
use Tests\Support\Factory\ShippingMethodFactory;
use Tests\Support\Factory\ShippingZoneFactory;

/**
 * applyCheckoutChanges() is public so other callers can save
 * checkout fields. It must save the cart it is given, not whatever cart the
 * request has cached.
 */
class ApplyCheckoutChangesCartTest extends DatabaseTestCase
{
    protected function tearDown(): void
    {
        CartResource::resetCartCache();
        parent::tearDown();
    }

    public function test_it_saves_the_cart_it_is_given_not_the_cached_one(): void
    {
        $cached = (new CartFactory())->create();
        $given = (new CartFactory())->create();
        CartResource::primeCache($cached);

        $result = (new WebCheckoutHandler())->applyCheckoutChanges($given, ['order_notes' => 'Leave at the door']);

        $this->assertIsArray($result, 'A real change returns the result array.');
        $this->assertSame($given->cart_hash, $result['cart']->cart_hash, 'The result carries the given cart.');
        $this->assertSame('Leave at the door', Arr::get($given->fresh()->checkout_data, 'form_data.order_notes'), 'The given cart is saved.');
        $this->assertNull(Arr::get($cached->fresh()->checkout_data, 'form_data.order_notes'), 'The cached cart is left alone.');
    }

    public function test_it_saves_the_given_cart_when_no_cart_is_cached(): void
    {
        $given = (new CartFactory())->create();
        CartResource::resetCartCache();

        $result = (new WebCheckoutHandler())->applyCheckoutChanges($given, ['order_notes' => 'Ring twice']);

        $this->assertIsArray($result, 'A real change returns the result array.');
        $this->assertSame('Ring twice', Arr::get($given->fresh()->checkout_data, 'form_data.order_notes'), 'The given cart is saved.');
    }

    public function test_a_refused_value_is_reported_through_the_errors_argument(): void
    {
        $given = (new CartFactory())->create();
        CartResource::primeCache($given);
        $errors = [];

        $result = (new WebCheckoutHandler())->applyCheckoutChanges($given, ['_fct_pay_method' => 'no_such_gateway'], '', '', $errors);

        $this->assertNull($result, 'A change with nothing valid left saves nothing.');
        $this->assertArrayHasKey('_fct_pay_method', $errors, 'The caller learns why the payment method was not saved.');
    }

    public function test_a_shipping_method_is_checked_against_the_cart_it_is_given(): void
    {
        $zone = (new ShippingZoneFactory())->create(['region' => 'US']);
        $method = (new ShippingMethodFactory())->create([
            'zone_id'  => (int) $zone->id,
            'type'     => 'flat_rate',
            'amount'   => 5,
            'settings' => ['configure_rate' => 'per_order'],
        ]);
        $variation = (new ProductFactory())
            ->withDetailAttributes(['fulfillment_type' => 'physical'])
            ->withVariantAttributes(['item_price' => 2500, 'manage_stock' => 0, 'fulfillment_type' => 'physical'])
            ->create()->variants->first();
        $given = (new CartFactory())->withCartItems([CartHelper::generateCartItemFromVariation($variation, 1)])->create();
        // No cart in the request cache: the check must price the given cart's items, not an empty cart
        CartResource::resetCartCache();
        $onlyForItems = function ($rates, $context) {
            return empty($context['items']) ? [] : $rates;
        };
        add_filter('fluent_cart/shipping/available_rates', $onlyForItems, 10, 2);
        $errors = [];

        $result = (new WebCheckoutHandler())->applyCheckoutChanges($given, [
            'billing_country'    => 'US',
            'billing_state'      => 'NY',
            'billing_city'       => 'New York',
            'billing_postcode'   => '10001',
            'shipping_method_id' => (string) $method->id,
        ], '', '', $errors);
        remove_filter('fluent_cart/shipping/available_rates', $onlyForItems, 10);

        $this->assertIsArray($result, 'The change is saved.');
        $this->assertSame((string) $method->id, $result['changes']['shipping_method_id'], 'The method that ships the given cart is kept. Errors: ' . wp_json_encode($errors));
    }
}
