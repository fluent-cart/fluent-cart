<?php

namespace Tests\Integration\Checkout;

use FluentCart\Api\Resource\FrontendResource\CartResource;
use FluentCart\App\Helpers\AddressHelper;
use FluentCart\App\Helpers\CartCheckoutHelper;
use FluentCart\App\Helpers\CartHelper;
use FluentCart\App\Models\Cart;
use FluentCart\App\Models\Order;
use FluentCart\App\Modules\PaymentMethods\Core\GatewayManager;
use FluentCart\App\Services\Checkout\CheckoutException;
use FluentCart\App\Services\Checkout\CheckoutService;
use FluentCart\App\Services\Payments\PaymentInstance;
use FluentCart\App\Services\RateLimiter;
use Tests\Support\DatabaseTestCase;
use Tests\Support\Doubles\CheckoutGateway;
use Tests\Support\Factory\CartFactory;
use Tests\Support\Factory\ProductFactory;
use Tests\Support\Traits\BindsFluentRequest;
use Tests\Support\Traits\RunsDyingRequests;

/**
 * CheckoutService::placeOrder() returns data or throws, and never
 * leaves the cart's checkout lock held after it gives up.
 */
class CheckoutServiceTest extends DatabaseTestCase
{
    use BindsFluentRequest;
    use RunsDyingRequests;

    /** @var callable|null */
    private $refusal = null;

    public function setUp(): void
    {
        parent::setUp();
        CartResource::resetCartCache();
        CartCheckoutHelper::resetInstance();
        $this->clearPlaceOrderWindow();
    }

    public function tearDown(): void
    {
        if ($this->refusal) {
            remove_filter('fluent_cart/checkout/validate_before_process', $this->refusal, 10);
        }
        $this->clearPlaceOrderWindow();
        CartResource::resetCartCache();
        CartCheckoutHelper::resetInstance();
        $this->bindFluentRequest([]);
        parent::tearDown();
    }

    public function test_a_refusal_throws_its_payload_and_status_and_releases_the_cart_lock(): void
    {
        $cart = $this->boundCart();
        $this->refusal = function () {
            return new \WP_Error('service_refused', 'Refused in the service test');
        };
        add_filter('fluent_cart/checkout/validate_before_process', $this->refusal, 10, 2);

        try {
            CheckoutService::placeOrder(['fct_cart_hash' => $cart->cart_hash], true);
            $this->fail('A refused checkout must throw CheckoutException.');
        } catch (CheckoutException $e) {
            $this->assertSame(403, $e->getStatus());
            $this->assertSame([
                'status'  => 'failed',
                'code'    => 'service_refused',
                'message' => 'Refused in the service test',
            ], $e->toPayload());
        }

        $this->assertTrue($this->lockIsFree($cart->cart_hash), 'The cart lock must be released when the service throws.');
        $this->assertSame(0, Order::query()->count(), 'A refused checkout creates no order.');
    }

    public function test_a_checkout_api_subclass_still_runs_its_own_validation(): void
    {
        $cart = $this->boundCart();

        $result = \Tests\Support\WpDieCapture::capture(function () use ($cart) {
            RefusingCheckoutApi::placeOrder(['fct_cart_hash' => $cart->cart_hash], true);
        });

        $this->assertSame('subclass_rule', \FluentCart\Framework\Support\Arr::get($result, 'json.errors.rule'), 'The subclass override of validateData() decides the checkout. Body: ' . $result['body']);
        $this->assertSame(0, Order::query()->count(), 'The refused checkout creates no order.');
    }

    public function test_a_checkout_api_subclass_keeps_its_protected_shipping_overrides(): void
    {
        $cart = $this->boundCart();
        GatewayManager::getInstance()->register('wp_browser_stub', new CheckoutGateway());
        ProtectedShippingCheckoutApi::$snapshotted = false;

        try {
            $result = \Tests\Support\WpDieCapture::capture(function () use ($cart) {
                ProtectedShippingCheckoutApi::placeOrder([
                    'fct_cart_hash'      => $cart->cart_hash,
                    '_fct_pay_method'    => 'wp_browser_stub',
                    'billing_full_name'  => 'Happy Buyer',
                    'billing_first_name' => 'Happy',
                    'billing_last_name'  => 'Buyer',
                    'billing_email'      => 'happy-buyer@example.test',
                    'billing_address_1'  => '20 Checkout Way',
                    'billing_city'       => 'New York',
                    'billing_state'      => 'NY',
                    'billing_postcode'   => '10001',
                    'billing_country'    => 'US',
                    'ship_to_different'  => 'no',
                    'agree_terms'        => 'yes',
                ], true);
            });
        } finally {
            GatewayManager::getInstance()->remove('wp_browser_stub');
        }

        $this->assertSame('success', \FluentCart\Framework\Support\Arr::get($result, 'json.status'), 'Body: ' . $result['body']);
        $this->assertTrue(ProtectedShippingCheckoutApi::$snapshotted, 'The protected override of shippingQuoteSnapshot() runs.');
    }

    public function test_an_empty_cart_throws_without_taking_the_lock(): void
    {
        global $wpdb;
        $this->bindFluentRequest(['fct_cart_hash' => 'no-such-cart']);
        // Another session holds the lock: a service that tried to take it would wait, then refuse with cart_locked.
        $lockName = 'fct_checkout_' . md5($wpdb->prefix . 'no-such-cart');
        $other = new \wpdb(DB_USER, DB_PASSWORD, DB_NAME, DB_HOST);
        $this->assertSame('1', (string) $other->get_var($other->prepare('SELECT GET_LOCK(%s, 0)', $lockName)), 'The second session takes the cart lock.');

        try {
            CheckoutService::placeOrder(['fct_cart_hash' => 'no-such-cart'], true);
            $this->fail('An empty cart must throw CheckoutException.');
        } catch (CheckoutException $e) {
            $this->assertSame('cart_empty', $e->getErrorCode(), 'The refusal is the empty cart, not a lock wait.');
            $this->assertSame(200, $e->getStatus(), 'The theme checkout answers this refusal with HTTP 200.');
            $this->assertSame(['status' => 'failed', 'message' => 'Cart is empty or already completed'], $e->toPayload());
        } finally {
            $other->get_var($other->prepare('SELECT RELEASE_LOCK(%s)', $lockName));
            $other->close();
        }

        $this->assertTrue($this->lockIsFree('no-such-cart'), 'The service leaves no cart lock behind.');
    }

    public function test_a_successful_checkout_returns_the_gateway_answer_and_releases_the_cart_lock(): void
    {
        $cart = $this->boundCart();
        GatewayManager::getInstance()->register('wp_browser_stub', new CheckoutGateway());

        try {
            $result = CheckoutService::placeOrder([
                'fct_cart_hash'      => $cart->cart_hash,
                '_fct_pay_method'    => 'wp_browser_stub',
                'billing_full_name'  => 'Happy Buyer',
                'billing_first_name' => 'Happy',
                'billing_last_name'  => 'Buyer',
                'billing_email'      => 'happy-buyer@example.test',
                'billing_address_1'  => '20 Checkout Way',
                'billing_city'       => 'New York',
                'billing_state'      => 'NY',
                'billing_postcode'   => '10001',
                'billing_country'    => 'US',
                'ship_to_different'  => 'no',
                'agree_terms'        => 'yes',
            ], true);
        } finally {
            GatewayManager::getInstance()->remove('wp_browser_stub');
        }

        $order = Order::query()->first();
        $this->assertNotNull($order, 'A successful checkout persists the order.');
        $this->assertSame(2500, (int) $order->total_amount);
        $this->assertSame('success', $result['status']);
        $this->assertSame('Order placed through wp-browser checkout stub', $result['message']);
        $this->assertStringContainsString('trx_hash=', $result['redirect_to']);
        $this->assertTrue($this->lockIsFree($cart->cart_hash), 'The cart lock must be released after a success.');
    }

    /**
     * A gateway such as Pro's Authorize.Net answers with wp_send_json(), which dies:
     * placeOrder()'s `finally` never runs, so only the shutdown release that
     * acquireCartLock() registers frees the lock.
     */
    public function test_a_gateway_that_sends_its_own_json_leaves_the_cart_lock_free_when_the_request_ends(): void
    {
        $cart = $this->boundCart();
        GatewayManager::getInstance()->register('wp_browser_stub', new class extends CheckoutGateway {
            public function makePaymentFromPaymentInstance(PaymentInstance $paymentInstance)
            {
                wp_send_json(['status' => 'success', 'sent_by' => 'gateway'], 200);
            }
        });
        // Fires after acquireCartLock(), so the kill runs after the lock release.
        $killAtShutdown = function () {
            $this->killChildAtShutdown();
        };
        add_action('fluent_cart/checkout/prepare_other_data', $killAtShutdown);

        try {
            $signal = $this->runDyingRequest(function () use ($cart) {
                CheckoutService::placeOrder([
                    'fct_cart_hash'      => $cart->cart_hash,
                    '_fct_pay_method'    => 'wp_browser_stub',
                    'billing_full_name'  => 'Happy Buyer',
                    'billing_first_name' => 'Happy',
                    'billing_last_name'  => 'Buyer',
                    'billing_email'      => 'happy-buyer@example.test',
                    'billing_address_1'  => '20 Checkout Way',
                    'billing_city'       => 'New York',
                    'billing_state'      => 'NY',
                    'billing_postcode'   => '10001',
                    'billing_country'    => 'US',
                    'ship_to_different'  => 'no',
                    'agree_terms'        => 'yes',
                ], true);
            });
        } finally {
            remove_action('fluent_cart/checkout/prepare_other_data', $killAtShutdown);
            GatewayManager::getInstance()->remove('wp_browser_stub');
        }

        $this->assertSame(SIGKILL, $signal, 'The gateway died inside the payment call and every shutdown function ran.');
        $this->assertTrue($this->lockIsFree($cart->cart_hash), 'The shutdown release frees the cart lock after the gateway dies.');
    }

    // The theme's per-IP attempt limit belongs to the theme route; other callers bring their own.
    public function test_the_service_does_not_apply_the_theme_attempt_limit(): void
    {
        $this->bindFluentRequest(['fct_cart_hash' => 'no-such-cart']);
        for ($i = 0; $i < 6; $i++) {
            RateLimiter::isSpamming('place_order_attempt', 5, 60);
        }

        try {
            CheckoutService::placeOrder(['fct_cart_hash' => 'no-such-cart'], true);
            $this->fail('An empty cart must throw CheckoutException.');
        } catch (CheckoutException $e) {
            $this->assertSame('cart_empty', $e->getErrorCode());
        }
    }

    private function boundCart(): Cart
    {
        $variation = (new ProductFactory())->withVariantAttributes(['item_price' => 2500, 'manage_stock' => 0])->create()->variants->first();
        $cart = (new CartFactory())
            ->withCartItems([CartHelper::generateCartItemFromVariation($variation, 1)])
            ->create(['cart_group' => 'instant']);
        $this->bindFluentRequest(['fct_cart_hash' => $cart->cart_hash]);

        return $cart;
    }

    // Asked from a second connection: MySQL named locks are re-entrant for the holder.
    private function lockIsFree(string $cartHash): bool
    {
        global $wpdb;
        $other = new \wpdb(DB_USER, DB_PASSWORD, DB_NAME, DB_HOST);
        $free = $other->get_var($other->prepare('SELECT IS_FREE_LOCK(%s)', 'fct_checkout_' . md5($wpdb->prefix . $cartHash)));
        $other->close();

        return (string) $free === '1';
    }

    private function clearPlaceOrderWindow(): void
    {
        delete_transient('fct_rate_limit_' . md5(AddressHelper::getIpAddress()) . '_place_order_attempt');
    }
}

/**
 * A third-party extension of the theme checkout that adds its own rule.
 */
class RefusingCheckoutApi extends \FluentCart\Api\Checkout\CheckoutApi
{
    public static function validateData($data, Cart $cart, \FluentCart\App\Services\CheckoutService $cartCheckoutService, $prevOrder)
    {
        return new \WP_Error('subclass_rule', 'Refused by the subclass', ['rule' => 'subclass_rule']);
    }
}

/**
 * A subclass written against develop, where the shipping helpers are protected.
 */
class ProtectedShippingCheckoutApi extends \FluentCart\Api\Checkout\CheckoutApi
{
    /** @var bool */
    public static $snapshotted = false;

    protected static function shippingQuoteSnapshot(?array $rate): array
    {
        static::$snapshotted = true;
        return parent::shippingQuoteSnapshot($rate);
    }
}
