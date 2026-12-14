<?php

namespace Tests\Functional\Frontend\Checkout;

use FluentCart\App\Helpers\CartHelper;
use FluentCart\App\Helpers\Status;
use FluentCart\App\Models\Cart;
use FluentCart\App\Models\Order;
use FluentCart\App\Models\ProductVariation;
use FluentCart\App\Modules\PaymentMethods\Cod\Cod;
use FluentCart\App\Modules\PaymentMethods\Core\BaseGatewaySettings;
use FluentCart\App\Modules\PaymentMethods\Core\GatewayManager;
use FluentCart\App\Modules\PaymentMethods\PayPalGateway\PayPal;
use FluentCart\App\Modules\PaymentMethods\StripeGateway\Stripe;
use FluentCart\App\Services\Payments\PaymentInstance;
use FluentCart\Framework\Support\Arr;
use PHPUnit\Framework\Assert;
use Tests\Support\Doubles\CheckoutGateway;
use Tests\Support\Factory\CustomerFactory;
use Tests\Support\Factory\OrderFactory;
use Tests\Support\Factory\ProductFactory;
use Tests\Support\FunctionalTester;
use Tests\Support\Traits\ConfiguresStripeTestMode;
use Tests\Support\Traits\MocksPayPalHttp;
use Tests\Support\Traits\PlacesCheckoutOrders;

/**
 * The theme `place-order` response (status code and JSON body) for each
 * gateway and each refusal, through the REST route and the admin-ajax action,
 * compared with a snapshot recorded before the body moved into CheckoutService.
 * Any change of key, message, status or hook order fails here.
 *
 * Re-record only on purpose, and only against the pre-refactor code (the merge
 * base's CheckoutApi.php and PaymentHelper.php put in place):
 * FCT_RECORD_PLACE_ORDER_SNAPSHOT=1 rewrites the file.
 */
class PlaceOrderResponseSnapshotCest
{
    use PlacesCheckoutOrders;
    use ConfiguresStripeTestMode;
    use MocksPayPalHttp;

    private const SNAPSHOT = __DIR__ . '/../../../Support/Snapshots/place-order-responses.json';

    private const ROUTE = '/fluent-cart/v2/checkout/place-order';

    /** @var callable|null */
    private $stripeHttp;

    public function _before(FunctionalTester $I): void
    {
        $I->logout();
        $I->clearRateLimiterWindows();
        $this->registerStubCheckoutGateway();
    }

    public function _after(FunctionalTester $I): void
    {
        $this->removeStubCheckoutGateway();
        $this->removeOfflinePaymentFee();
        $this->removePayPalHttpMock();
        if ($this->stripeHttp) {
            remove_filter('pre_http_request', $this->stripeHttp, 10);
            $this->stripeHttp = null;
        }
        foreach (['offline_payment' => Cod::class, 'stripe' => Stripe::class, 'paypal' => PayPal::class] as $slug => $class) {
            unset(BaseGatewaySettings::$allSettings['fluent_cart_payment_settings_' . $slug]);
            GatewayManager::getInstance()->register($slug, new $class());
        }
        $I->clearRateLimiterWindows();
    }

    public function stubGatewaySuccess(FunctionalTester $I): void
    {
        $cart = $this->cartOf($I,2400);
        $this->assertSnapshot('stub_success', $I->postCapturingJsonDie(self::ROUTE, $this->checkoutPayload($cart->cart_hash)));
    }

    public function codSuccess(FunctionalTester $I): void
    {
        $this->activateGateway('offline_payment', Cod::class, ['is_active' => 'yes']);
        $cart = $this->cartOf($I,1500);

        $this->assertSnapshot('cod_success', $I->postCapturingJsonDie(self::ROUTE, $this->checkoutPayload($cart->cart_hash, ['_fct_pay_method' => 'offline_payment'])));
    }

    public function stripeOnsiteIntent(FunctionalTester $I): void
    {
        $this->enableStripeTestMode();
        $this->activateGateway('stripe', Stripe::class, ['is_active' => 'yes', 'payment_mode' => 'test', 'checkout_mode' => 'onsite']);
        $this->stripeHttp = function ($preempt, $args, $url) {
            if (strpos($url, 'api.stripe.com') === false) {
                return $preempt;
            }
            $path = preg_replace('#^https://api\.stripe\.com/v1/#', '', strtok($url, '?'));
            $responses = [
                'customers'       => ['id' => 'cus_snapshot', 'object' => 'customer'],
                'payment_intents' => ['id' => 'pi_snapshot', 'object' => 'payment_intent', 'status' => 'requires_payment_method', 'client_secret' => 'pi_snapshot_secret'],
            ];

            return [
                'headers'  => [],
                'body'     => wp_json_encode(Arr::get($responses, $path, ['error' => ['message' => 'No such object: ' . $path]])),
                'response' => ['code' => isset($responses[$path]) ? 200 : 404, 'message' => ''],
                'cookies'  => [],
                'filename' => null,
            ];
        };
        add_filter('pre_http_request', $this->stripeHttp, 10, 3);
        $cart = $this->cartOf($I,3100);

        $this->assertSnapshot('stripe_onsite', $I->postCapturingJsonDie(self::ROUTE, $this->checkoutPayload($cart->cart_hash, ['_fct_pay_method' => 'stripe'])));
    }

    public function payPalOrder(FunctionalTester $I): void
    {
        $this->activateGateway('paypal', PayPal::class, [
            'is_active'      => 'yes',
            'payment_mode'   => 'test',
            'test_client_id' => 'snapshot-client',
            'test_client_secret' => 'snapshot-secret',
        ]);
        $this->installPayPalHttpMock();
        $this->scriptPayPal('v2/checkout/orders', 201, ['id' => 'PPSNAPSHOT', 'status' => 'CREATED']);
        $cart = $this->cartOf($I,2700);

        $this->assertSnapshot('paypal', $I->postCapturingJsonDie(self::ROUTE, $this->checkoutPayload($cart->cart_hash, ['_fct_pay_method' => 'paypal'])));
    }

    public function completedCart(FunctionalTester $I): void
    {
        $cart = $this->cartOf($I,1000);
        Cart::query()->where('cart_hash', $cart->cart_hash)->update(['stage' => 'completed']);

        $this->assertSnapshot('completed_cart', $I->postCapturingJsonDie(self::ROUTE, $this->checkoutPayload($cart->cart_hash)));
    }

    public function invalidEmail(FunctionalTester $I): void
    {
        $cart = $this->cartOf($I,1000);

        $this->assertSnapshot('invalid_email', $I->postCapturingJsonDie(self::ROUTE, $this->checkoutPayload($cart->cart_hash, ['billing_email' => 'not-an-email'])));
    }

    public function rateLimited(FunctionalTester $I): void
    {
        $result = [];
        for ($i = 0; $i < 6; $i++) {
            $result = $I->postCapturingJsonDie(self::ROUTE, $this->checkoutPayload('no-such-cart'));
        }

        $this->assertSnapshot('rate_limited', $result);
    }

    public function cartLockedByAnotherSubmission(FunctionalTester $I): void
    {
        $cart = $this->cartOf($I,1900);
        $other = $this->holdCheckoutLock($cart->cart_hash);
        try {
            $result = $I->postCapturingJsonDie(self::ROUTE, $this->checkoutPayload($cart->cart_hash));
        } finally {
            $this->releaseCheckoutLock($other, $cart->cart_hash);
        }

        $this->assertSnapshot('cart_locked', $result);
    }

    public function validateBeforeProcessRefusal(FunctionalTester $I): void
    {
        $cart = $this->cartOf($I,1000);
        $refuse = function () {
            return new \WP_Error('snapshot_refused', 'Refused by snapshot filter');
        };
        add_filter('fluent_cart/checkout/validate_before_process', $refuse);
        try {
            $result = $I->postCapturingJsonDie(self::ROUTE, $this->checkoutPayload($cart->cart_hash));
        } finally {
            remove_filter('fluent_cart/checkout/validate_before_process', $refuse);
        }

        $this->assertSnapshot('validate_before_process', $result);
    }

    public function unknownPaymentMethod(FunctionalTester $I): void
    {
        $cart = $this->cartOf($I,1000);

        $this->assertSnapshot('unknown_pay_method', $I->postCapturingJsonDie(self::ROUTE, $this->checkoutPayload($cart->cart_hash, ['_fct_pay_method' => 'no_such_gateway'])));
    }

    public function inactivePaymentMethod(FunctionalTester $I): void
    {
        $cart = $this->cartOf($I,1000);

        $this->assertSnapshot('inactive_pay_method', $I->postCapturingJsonDie(self::ROUTE, $this->checkoutPayload($cart->cart_hash, ['_fct_pay_method' => 'offline_payment'])));
    }

    public function gatewayDecline(FunctionalTester $I): void
    {
        $cart = $this->cartOf($I,1000);
        $this->declineStubPayments('Declined for the snapshot');

        $this->assertSnapshot('gateway_decline', $I->postCapturingJsonDie(self::ROUTE, $this->checkoutPayload($cart->cart_hash)));
    }

    public function unavailableProduct(FunctionalTester $I): void
    {
        $variation = (new ProductFactory())->create()->variants->first();
        $cart = $this->buildInstantCart($I, [[$variation, 1]]);
        ProductVariation::query()->where('id', $variation->id)->delete();

        $this->assertSnapshot('unavailable_product', $I->postCapturingJsonDie(self::ROUTE, $this->checkoutPayload($cart->cart_hash)));
    }

    public function overflowingQuantity(FunctionalTester $I): void
    {
        $variation = (new ProductFactory())->withVariantAttributes(['item_price' => 1000, 'manage_stock' => 0])->create()->variants->first();
        $cart = $this->buildInstantCart($I, [[$variation, CartHelper::MAX_QUANTITY + 1]]);

        $this->assertSnapshot('quantity_overflow', $I->postCapturingJsonDie(self::ROUTE, $this->checkoutPayload($cart->cart_hash)));
    }

    public function changedPrice(FunctionalTester $I): void
    {
        $variation = (new ProductFactory())->withVariantAttributes(['item_price' => 1000, 'manage_stock' => 0])->create()->variants->first();
        $cart = $this->buildInstantCart($I, [[$variation, 1]]);
        ProductVariation::query()->where('id', $variation->id)->update(['item_price' => 1300]);

        $this->assertSnapshot('prices_changed', $I->postCapturingJsonDie(self::ROUTE, $this->checkoutPayload($cart->cart_hash)));
    }

    public function lockedCartOfAPaidOrder(FunctionalTester $I): void
    {
        $customer = (new CustomerFactory())->create();
        $order = (new OrderFactory())->create(['customer_id' => $customer->id, 'status' => Status::ORDER_COMPLETED, 'payment_status' => Status::PAYMENT_PAID]);
        $cart = $this->cartOf($I,1000);
        $checkoutData = $cart->checkout_data ?: [];
        $checkoutData['is_locked'] = 'yes';
        Cart::query()->where('cart_hash', $cart->cart_hash)->update([
            'order_id'      => $order->id,
            'checkout_data' => wp_json_encode($checkoutData),
        ]);

        $this->assertSnapshot('locked_cart_paid_order', $I->postCapturingJsonDie(self::ROUTE, $this->checkoutPayload($cart->cart_hash)));
    }

    public function shownCurrencyChanged(FunctionalTester $I): void
    {
        $cart = $this->cartOf($I, 1000);

        $this->assertSnapshot('currency_changed', $I->postCapturingJsonDie(self::ROUTE, $this->checkoutPayload($cart->cart_hash, ['fct_shown_currency' => 'ZZZ'])));
    }

    public function renewalInvoicePaidByAnotherOrder(FunctionalTester $I): void
    {
        $customer = (new CustomerFactory())->create();
        $order = (new OrderFactory())->create([
            'customer_id'    => $customer->id,
            'type'           => Status::ORDER_TYPE_RENEWAL,
            'status'         => Status::ORDER_ON_HOLD,
            'payment_status' => Status::PAYMENT_PENDING,
        ]);
        $order->updateMeta('replaced_by_order_id', $order->id + 1);
        $cart = $this->cartOf($I, 1000);
        Cart::query()->where('cart_hash', $cart->cart_hash)->update(['order_id' => $order->id]);

        $this->assertSnapshot('invoice_already_paid', $I->postCapturingJsonDie(self::ROUTE, $this->checkoutPayload($cart->cart_hash)));
    }

    public function rateChangedDuringCheckout(FunctionalTester $I): void
    {
        $cart = $this->cartOf($I, 1000);
        $checkoutData = $cart->checkout_data ?: [];
        $checkoutData['fx'] = ['currency' => 'USD', 'rate' => '1'];
        Cart::query()->where('cart_hash', $cart->cart_hash)->update(['checkout_data' => wp_json_encode($checkoutData)]);
        // Runs after the lock is accepted and before the final rate check.
        $changeRate = function ($behavior, $args) {
            $data = $args['cart']->checkout_data;
            $data['fx']['rate'] = '2';
            $args['cart']->checkout_data = $data;

            return $behavior;
        };
        add_filter('fluent_cart/cart/tax_behavior', $changeRate, 10, 2);
        try {
            $result = $I->postCapturingJsonDie(self::ROUTE, $this->checkoutPayload($cart->cart_hash));
        } finally {
            remove_filter('fluent_cart/cart/tax_behavior', $changeRate, 10);
        }

        $this->assertSnapshot('held_rate_changed', $result);
    }

    public function payableOrderWithNoPaymentMethod(FunctionalTester $I): void
    {
        $this->activateGateway('offline_payment', Cod::class, ['is_active' => 'yes']);
        $this->chargeForOfflinePayment(700);
        $cart = $this->cartOf($I, 0);
        $payload = $this->checkoutPayload($cart->cart_hash);
        unset($payload['_fct_pay_method']);

        $this->assertSnapshot('payable_without_pay_method', $I->postCapturingJsonDie(self::ROUTE, $payload));
    }

    public function draftOrderRefused(FunctionalTester $I): void
    {
        $cart = $this->cartOf($I, 1000);
        // An unsafe line total makes CheckoutProcessor::createDraftOrder() return a WP_Error.
        $overflow = function ($data) {
            $items = $data['cart']->cart_data;
            $items[0]['subtotal'] = 1e30;
            $data['cart']->cart_data = $items;
        };
        add_action('fluent_cart/checkout/before_order_processing', $overflow);
        try {
            $result = $I->postCapturingJsonDie(self::ROUTE, $this->checkoutPayload($cart->cart_hash));
        } finally {
            remove_action('fluent_cart/checkout/before_order_processing', $overflow);
        }

        $this->assertSnapshot('draft_order_refused', $result);
    }

    public function gatewayGoneBeforePayment(FunctionalTester $I): void
    {
        $cart = $this->cartOf($I, 1000);
        $removeGateway = function () {
            GatewayManager::getInstance()->remove($this->stubGatewaySlug);
        };
        add_action('fluent_cart/checkout/prepare_other_data', $removeGateway);
        try {
            $result = $I->postCapturingJsonDie(self::ROUTE, $this->checkoutPayload($cart->cart_hash));
        } finally {
            remove_action('fluent_cart/checkout/prepare_other_data', $removeGateway);
        }

        $this->assertSnapshot('gateway_not_found', $result);
    }

    public function paymentMethodHiddenForThisOrder(FunctionalTester $I): void
    {
        $cart = $this->cartOf($I, 1000);
        $hideAll = function () {
            return [];
        };
        add_filter('fluent_cart/checkout_active_payment_methods', $hideAll);
        try {
            $result = $I->postCapturingJsonDie(self::ROUTE, $this->checkoutPayload($cart->cart_hash));
        } finally {
            remove_filter('fluent_cart/checkout_active_payment_methods', $hideAll);
        }

        $this->assertSnapshot('pay_method_hidden', $result);
    }

    /**
     * Gateways such as Pro's Authorize.Net answer the request themselves with
     * wp_send_json(); their answer must still reach the shopper unchanged.
     */
    public function gatewayThatSendsItsOwnJson(FunctionalTester $I): void
    {
        GatewayManager::getInstance()->register($this->stubGatewaySlug, new class extends CheckoutGateway {
            public function makePaymentFromPaymentInstance(PaymentInstance $paymentInstance)
            {
                wp_send_json(['status' => 'success', 'sent_by' => 'gateway', 'order_total' => (int) $paymentInstance->order->total_amount], 200);
            }
        });
        $cart = $this->cartOf($I, 4200);

        $this->assertSnapshot('gateway_sends_json', $I->postCapturingJsonDie(self::ROUTE, $this->checkoutPayload($cart->cart_hash)));
    }

    public function checkoutHooksFireInOrderWithTheSameArgs(FunctionalTester $I): void
    {
        $cart = $this->cartOf($I, 1800);
        [$result, $seen] = $this->recordingCheckoutHooks(function () use ($I, $cart) {
            return $I->postCapturingJsonDie(self::ROUTE, $this->checkoutPayload($cart->cart_hash));
        });

        $this->assertStockChangedNamesTheCartProduct($seen, $cart);
        $this->assertSnapshot('hook_order', [$result[0], ['hooks' => $this->withoutRawArgs($seen), 'response' => $result[1]]]);
    }

    public function checkoutHooksFireInOrderForAFreeOrder(FunctionalTester $I): void
    {
        $this->activateGateway('offline_payment', Cod::class, ['is_active' => 'yes']);
        $cart = $this->cartOf($I, 0);
        $payload = $this->checkoutPayload($cart->cart_hash);
        unset($payload['_fct_pay_method']);

        [$result, $seen] = $this->recordingCheckoutHooks(function () use ($I, $payload) {
            return $I->postCapturingJsonDie(self::ROUTE, $payload);
        });

        $this->assertStockChangedNamesTheCartProduct($seen, $cart);
        $this->assertSnapshot('hook_order_free', [$result[0], ['hooks' => $this->withoutRawArgs($seen), 'response' => $result[1]]]);
    }

    public function ajaxStubGatewaySuccess(FunctionalTester $I): void
    {
        $cart = $this->cartOf($I, 2400);

        $this->assertSnapshot('ajax_stub_success', $I->checkoutAjax(array_merge(['action' => 'fluent_cart_place_order'], $this->checkoutPayload($cart->cart_hash))));
    }

    public function ajaxInvalidEmail(FunctionalTester $I): void
    {
        $cart = $this->cartOf($I, 1000);

        $this->assertSnapshot('ajax_invalid_email', $I->checkoutAjax(array_merge(['action' => 'fluent_cart_place_order'], $this->checkoutPayload($cart->cart_hash, ['billing_email' => 'not-an-email']))));
    }

    public function ajaxCompletedCart(FunctionalTester $I): void
    {
        $cart = $this->cartOf($I, 1000);
        Cart::query()->where('cart_hash', $cart->cart_hash)->update(['stage' => 'completed']);

        $this->assertSnapshot('ajax_completed_cart', $I->checkoutAjax(array_merge(['action' => 'fluent_cart_place_order'], $this->checkoutPayload($cart->cart_hash))));
    }

    /**
     * Runs $place with a recorder on each hook listed below, filters and actions alike.
     *
     * @return array{0: array, 1: array} the place-order result and the hooks seen, in order
     */
    private function recordingCheckoutHooks(callable $place): array
    {
        $seen = [];
        $hooks = [
            'fluent_cart/checkout/validate_before_process',
            'fluent_cart/checkout/validate_data',
            'fluent_cart/default_payment_method_for_zero_payment',
            'fluent_cart/checkout/order_shipping_charge',
            'fluent_cart/cart/cart_data_items_updated',
            'fluent_cart/cart/tax_behavior',
            'fluent_cart/cart/shipping_total',
            'fluent_cart/checkout/before_order_processing',
            'fluent_cart/order/after_items_calculated',
            'fluent_cart/checkout/prepare_other_data',
            'fluent_cart/order_created',
            'fluent_cart/product_stock_changed',
        ];
        $recorders = [];
        foreach ($hooks as $hook) {
            $recorders[$hook] = function (...$args) use ($hook, &$seen) {
                $seen[] = ['hook' => $hook, 'args' => $this->describe($args), 'raw' => $args];

                return $args[0];
            };
            add_filter($hook, $recorders[$hook], 10, 2);
        }

        try {
            $result = $place();
        } finally {
            foreach ($recorders as $hook => $recorder) {
                remove_filter($hook, $recorder, 10);
            }
        }

        return [$result, $seen];
    }

    // The snapshot writes ids as {id}, so check here that the stock event names the product.
    private function assertStockChangedNamesTheCartProduct(array $seen, Cart $cart): void
    {
        $productId = (int) Arr::get($cart->cart_data, '0.post_id');
        $events = array_values(array_filter($seen, function ($entry) {
            return $entry['hook'] === 'fluent_cart/product_stock_changed';
        }));

        Assert::assertCount(1, $events, 'fluent_cart/product_stock_changed fires once per placed order');
        Assert::assertGreaterThan(0, $productId, 'the cart line carries its product id');
        Assert::assertSame([$productId], array_map('intval', $events[0]['raw'][0]['post_ids']), 'the stock event names the cart product');
    }

    private function withoutRawArgs(array $seen): array
    {
        return array_map(function ($entry) {
            unset($entry['raw']);

            return $entry;
        }, $seen);
    }

    // A model becomes its class name, and an id becomes {id}: row ids depend on what ran before.
    private function describe($value, string $key = '')
    {
        if (is_object($value)) {
            return get_class($value);
        }
        if (is_array($value)) {
            $described = [];
            foreach ($value as $childKey => $child) {
                $described[$childKey] = $this->describe($child, is_int($childKey) ? $key : (string) $childKey);
            }

            return $described;
        }
        if (is_numeric($value) && preg_match('/(^|_)ids?$/', $key)) {
            return '{id}';
        }
        // The factory numbers each product it makes, so the title depends on run order.
        if (in_array($key, ['post_title', 'view_url'], true)) {
            return '{' . $key . '}';
        }

        return $value;
    }

    private function cartOf(FunctionalTester $I, int $priceCents): Cart
    {
        $variation = (new ProductFactory())->withVariantAttributes(['item_price' => $priceCents, 'manage_stock' => 0])->create()->variants->first();

        return Cart::query()->find($this->buildInstantCart($I, [[$variation, 1]])->cart_hash);
    }

    private function activateGateway(string $slug, string $class, array $settings): void
    {
        new $class(); // loads the shared settings once, so the change below is not overwritten
        BaseGatewaySettings::$allSettings['fluent_cart_payment_settings_' . $slug] = $settings;
        GatewayManager::getInstance()->register($slug, new $class());
    }

    /**
     * @param array{0:int, 1:array} $result [status, body] from postCapturingJsonDie()
     */
    private function assertSnapshot(string $name, array $result): void
    {
        $actual = ['status' => (int) $result[0], 'body' => $this->normalize($result[1])];
        $all = file_exists(self::SNAPSHOT) ? json_decode((string) file_get_contents(self::SNAPSHOT), true) : [];

        if (getenv('FCT_RECORD_PLACE_ORDER_SNAPSHOT')) {
            $all[$name] = $actual;
            ksort($all);
            file_put_contents(self::SNAPSHOT, wp_json_encode($all, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
        }

        Assert::assertArrayHasKey($name, (array) $all, 'No recorded snapshot for ' . $name);
        Assert::assertSame($all[$name], $actual, 'place-order response for ' . $name . ' changed');
    }

    // Ids, hashes and hosts differ per run; everything else must match exactly.
    private function normalize($value)
    {
        if (is_array($value)) {
            return array_map([$this, 'normalize'], $value);
        }
        if (!is_string($value)) {
            return $value;
        }

        $value = str_replace(home_url(), '{home}', $value);
        $value = str_replace(Order::query()->pluck('uuid')->all() ?: ['{order_uuid}'], '{order_uuid}', $value);
        $value = preg_replace('/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/i', '{uuid}', $value);

        return preg_replace('/\b[0-9a-f]{32}\b/i', '{hash}', $value);
    }
}
