<?php

namespace Tests\Integration\Checkout;

use FluentCart\Api\Checkout\CheckoutApi;
use FluentCart\Api\Resource\FrontendResource\CartResource;
use FluentCart\App\App;
use FluentCart\App\Helpers\CartCheckoutHelper;
use FluentCart\App\Helpers\CartHelper;
use FluentCart\App\Hooks\Cart\WebCheckoutHandler;
use FluentCart\App\Models\Cart;
use FluentCart\App\Models\Order;
use FluentCart\App\Models\Subscription;
use FluentCart\App\Modules\PaymentMethods\Core\GatewayManager;
use FluentCart\Framework\Http\Request\Request as FluentRequest;
use Tests\Support\DatabaseTestCase;
use Tests\Support\Doubles\CheckoutGateway;
use Tests\Support\Factory\CartFactory;
use Tests\Support\Factory\ProductFactory;
use Tests\Support\WpDieCapture;

/**
 * CHK-01: an order holds one subscription at most. Two subscription lines
 * used to place an order with no subscription row at all.
 */
class SingleSubscriptionPerOrderTest extends DatabaseTestCase
{
    public function setUp(): void
    {
        parent::setUp();
        $stub = new CheckoutGateway();
        $stub->supportedFeatures[] = 'subscriptions';
        GatewayManager::getInstance()->register('wp_browser_stub', $stub);
        CartResource::resetCartCache();
        CartCheckoutHelper::resetInstance();
    }

    public function tearDown(): void
    {
        $gateway = GatewayManager::getInstance('wp_browser_stub');
        if ($gateway) {
            remove_filter('fluent_cart/transaction/url_wp_browser_stub', [$gateway, 'getTransactionUrl'], 10);
            remove_filter('fluent_cart/subscription/url_wp_browser_stub', [$gateway, 'getSubscriptionUrl'], 10);
        }
        GatewayManager::getInstance()->remove('wp_browser_stub');
        CartResource::resetCartCache();
        CartCheckoutHelper::resetInstance();
        $this->bindRequest([]);
        parent::tearDown();
    }

    private function subscriptionVariation()
    {
        return (new ProductFactory())->withVariantAttributes([
            'item_price'   => 1000,
            'manage_stock' => 0,
            'payment_type' => 'subscription',
            'other_info'   => ['payment_type' => 'subscription', 'repeat_interval' => 'monthly'],
        ])->create()->variants->first();
    }

    private function oneTimeVariation()
    {
        return (new ProductFactory())->withVariantAttributes(['item_price' => 500, 'manage_stock' => 0])->create()->variants->first();
    }

    private function cartWith(array $variations): Cart
    {
        $items = [];
        foreach ($variations as $variation) {
            $items[] = CartHelper::generateCartItemFromVariation($variation, 1);
        }

        return (new CartFactory())->withCartItems($items)->create(['cart_group' => 'instant']);
    }

    private function placeOrder(string $cartHash): array
    {
        $data = [
            'fct_cart_hash'      => $cartHash,
            '_fct_pay_method'    => 'wp_browser_stub',
            'billing_full_name'  => 'Plan Buyer',
            'billing_first_name' => 'Plan',
            'billing_last_name'  => 'Buyer',
            'billing_email'      => 'plan-buyer@example.test',
            'billing_address_1'  => '10 Checkout Way',
            'billing_city'       => 'New York',
            'billing_state'      => 'NY',
            'billing_postcode'   => '10001',
            'billing_country'    => 'US',
            'ship_to_different'  => 'no',
            'agree_terms'        => 'yes',
        ];
        $this->bindRequest($data);

        return WpDieCapture::capture(function () use ($data) {
            CheckoutApi::placeOrder($data, true);
        });
    }

    public function test_a_subscription_with_a_one_time_item_still_places_one_subscription(): void
    {
        $cart = $this->cartWith([$this->subscriptionVariation(), $this->oneTimeVariation()]);
        $ordersBefore = Order::query()->count();
        $subscriptionsBefore = Subscription::query()->count();

        $result = $this->placeOrder($cart->cart_hash);

        $this->assertSame($ordersBefore + 1, Order::query()->count(), 'the order must be placed. Body: ' . $result['body']);
        $this->assertSame($subscriptionsBefore + 1, Subscription::query()->count(), 'the order must carry its one subscription');
    }

    public function test_a_swap_can_not_add_a_second_subscription(): void
    {
        $inCart = $this->subscriptionVariation();
        $second = $this->subscriptionVariation();
        $cart = $this->cartWith([$inCart]);

        // upgrade_form names an item the cart does not hold, so nothing is swapped out.
        $result = $this->swap($cart, 999999, (int) $second->id);

        $this->assertWPError($result, 'a second subscription must be refused');
        $this->assertSame('subscription_items_can_not_combined', $result->get_error_code());
        $this->assertCount(1, Cart::query()->find($cart->cart_hash)->cart_data, 'the cart keeps its one subscription');
    }

    public function test_a_swap_still_replaces_one_subscription_with_another(): void
    {
        $inCart = $this->subscriptionVariation();
        $target = $this->subscriptionVariation();
        $cart = $this->cartWith([$inCart, $this->oneTimeVariation()]);

        $result = $this->swap($cart, (int) $inCart->id, (int) $target->id);

        $this->assertNotWPError($result, 'swapping the cart\'s own subscription must work');
        $objectIds = array_map('intval', array_column(Cart::query()->find($cart->cart_hash)->cart_data, 'object_id'));
        $this->assertContains((int) $target->id, $objectIds, 'the new plan is in the cart');
        $this->assertNotContains((int) $inCart->id, $objectIds, 'the old plan is gone');
    }

    private function swap(Cart $cart, int $from, int $to)
    {
        CartResource::primeCache($cart);
        $this->bindRequest(['upgrade_form' => $from, 'upgrade_to' => $to, 'is_upgraded' => 'yes']);

        return (new WebCheckoutHandler())->handleOrderBumpRequest();
    }

    private function bindRequest(array $params): void
    {
        $app = App::getInstance();
        $request = new FluentRequest($app, $params, []);
        $app->instance(FluentRequest::class, $request);
        $app->instance('request', $request);
    }
}
