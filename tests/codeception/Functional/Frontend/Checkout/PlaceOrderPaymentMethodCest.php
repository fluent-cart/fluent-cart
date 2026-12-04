<?php

namespace Tests\Functional\Frontend\Checkout;

use FluentCart\App\Helpers\CartHelper;
use FluentCart\App\Models\Cart;
use FluentCart\App\Models\Order;
use FluentCart\App\Models\OrderTransaction;
use FluentCart\App\Modules\PaymentMethods\Core\GatewayManager;
use FluentCart\Framework\Support\Arr;
use PHPUnit\Framework\Assert;
use Tests\Support\Doubles\CheckoutGateway;
use Tests\Support\Factory\CartFactory;
use Tests\Support\Factory\ProductFactory;
use Tests\Support\FunctionalTester;
use Tests\Support\Traits\PlacesCheckoutOrders;

/**
 * Place-order prices the order for the method it is paid with.
 *
 * The checkout page saves the radio the shopper clicks into
 * `form_data._fct_pay_method`; place-order pays with the method the form
 * submits. Those can differ — a click whose save had not landed, a method no
 * longer offered, a crafted request — so place-order records the submitted
 * method in both places before anything prices the order, and the listeners
 * that do (the order shipping charge, before_order_processing) see it.
 */
class PlaceOrderPaymentMethodCest
{
    use PlacesCheckoutOrders;

    public function _before(FunctionalTester $I): void
    {
        $I->resetFluentCartTables();
        GatewayManager::getInstance()->register('wp_browser_stub', new CheckoutGateway());
    }

    public function _after(FunctionalTester $I): void
    {
        remove_all_filters('fluent_cart/checkout/order_shipping_charge');
        remove_all_actions('fluent_cart/checkout/before_order_processing');
        remove_all_filters('fluent_cart/cart/item_dynamic_discount');
        $this->removeOfflinePaymentFee();

        $gateway = GatewayManager::getInstance('wp_browser_stub');
        if ($gateway) {
            remove_filter('fluent_cart/transaction/url_wp_browser_stub', [$gateway, 'getTransactionUrl'], 10);
            remove_filter('fluent_cart/subscription/url_wp_browser_stub', [$gateway, 'getSubscriptionUrl'], 10);
        }
        GatewayManager::getInstance()->remove('wp_browser_stub');
        $I->disarmStockListeners();
    }

    public function theOrderIsPricedForTheSubmittedMethodNotAnEarlierSavedChoice(FunctionalTester $I): void
    {
        $I->logout();

        $product = (new ProductFactory())->withVariantAttributes(['item_price' => 5000])->create();
        $variation = $product->variants->first();

        // The page saved PayPal; the form below submits the stub gateway.
        $cart = (new CartFactory())->withCartItems([
            CartHelper::generateCartItemFromVariation($variation, 1),
        ])->create([
            'cart_group'    => 'instant',
            'checkout_data' => ['form_data' => ['_fct_pay_method' => 'paypal']],
        ]);
        $I->rebindCheckoutHelperToCart($cart->cart_hash);

        $seen = [];

        add_filter('fluent_cart/checkout/order_shipping_charge', function ($charge, $data) use (&$seen) {
            $seen['shipping'] = $this->methodsOn(Arr::get($data, 'cart'));

            return $charge;
        }, 10, 2);

        add_action('fluent_cart/checkout/before_order_processing', function ($data) use (&$seen) {
            $seen['order'] = $this->methodsOn(Arr::get($data, 'cart'));
        });

        [$status, $body] = $I->postCapturingJsonDie('/fluent-cart/v2/checkout/place-order', [
            'fct_cart_hash'      => $cart->cart_hash,
            '_fct_pay_method'    => 'wp_browser_stub',
            'billing_full_name'  => 'Method Buyer',
            'billing_first_name' => 'Method',
            'billing_last_name'  => 'Buyer',
            'billing_email'      => 'place-order-method@example.test',
            'billing_address_1'  => '10 Checkout Way',
            'billing_city'       => 'New York',
            'billing_state'      => 'NY',
            'billing_postcode'   => '10001',
            'billing_country'    => 'US',
            'ship_to_different'  => 'no',
            'agree_terms'        => 'yes',
        ]);

        Assert::assertSame(200, $status, 'place-order must succeed. Body: ' . wp_json_encode($body));

        $submitted = ['payment_method' => 'wp_browser_stub', 'form_data' => 'wp_browser_stub'];

        Assert::assertSame($submitted, $seen['shipping'] ?? null, 'The order shipping charge is priced for the submitted method');
        Assert::assertSame($submitted, $seen['order'] ?? null, 'And so is everything before_order_processing writes into the order');
    }

    /**
     * The page hides the payment methods when its total is $0, so the form
     * posts none. A rule discount is not in the saved items yet at that point.
     */
    public function aCartARuleMakesFreeIsPlacedWithoutAPostedMethod(FunctionalTester $I): void
    {
        $I->logout();
        $variation = (new ProductFactory())->withVariantAttributes(['item_price' => 5000])->create()->variants->first();
        $cart = $this->buildInstantCart($I, [[$variation, 1]]);
        $this->makeEveryLineFreeByRule();
        $payload = $this->checkoutPayload($cart->cart_hash);
        unset($payload['_fct_pay_method']);

        Assert::assertSame(0, (int) Cart::query()->find($cart->cart_hash)->getEstimatedTotal(), 'precondition: the page shows a $0 total');

        [$status, $body] = $I->postCapturingJsonDie('/fluent-cart/v2/checkout/place-order', $payload);

        Assert::assertSame(200, $status, 'a cart the page showed as free must be placed. Body: ' . wp_json_encode($body));
        $order = Order::query()->first();
        Assert::assertNotNull($order, 'the free checkout must create an order');
        Assert::assertSame(0, (int) $order->total_amount, 'the order is free, as the page showed');
        Assert::assertSame(5000, (int) $order->manual_discount_total, 'the rule discount is on the order');
        Assert::assertSame('offline_payment', (string) $order->payment_method, 'a free order uses the zero-payment method');
        Assert::assertSame('paid', (string) $order->payment_status, 'a free order needs no payment');
    }

    public function aPayableCartWithoutAPostedMethodIsStillRefused(FunctionalTester $I): void
    {
        $I->logout();
        $variation = (new ProductFactory())->withVariantAttributes(['item_price' => 5000])->create()->variants->first();
        $cart = $this->buildInstantCart($I, [[$variation, 1]]);
        $payload = $this->checkoutPayload($cart->cart_hash);
        unset($payload['_fct_pay_method']);

        [$status, $body] = $I->postCapturingJsonDie('/fluent-cart/v2/checkout/place-order', $payload);

        Assert::assertSame(423, $status, 'a payable cart needs a payment method. Body: ' . wp_json_encode($body));
        Assert::assertStringContainsString('No valid payment method', (string) ($body['message'] ?? ''), 'the refusal names the missing payment method');
        Assert::assertArrayNotHasKey('reload', $body, 'this refusal does not reload the page');
        Assert::assertSame(0, Order::query()->count(), 'no order is created without a payment method');
    }

    /**
     * The page total says $0, but the order built from the saved cart is
     * payable: the discount shown was never written into the cart.
     */
    public function aFreePageTotalNeverBuildsAPayableOrder(FunctionalTester $I): void
    {
        $I->logout();
        $variation = (new ProductFactory())->withVariantAttributes(['item_price' => 5000])->create()->variants->first();
        $cart = $this->buildInstantCart($I, [[$variation, 1]]);
        $this->makeEveryLineFreeByRule(false);
        $payload = $this->checkoutPayload($cart->cart_hash);
        unset($payload['_fct_pay_method']);

        [$status, $body] = $I->postCapturingJsonDie('/fluent-cart/v2/checkout/place-order', $payload);

        Assert::assertSame(423, $status, 'a payable order must not skip the payment step. Body: ' . wp_json_encode($body));
        Assert::assertTrue((bool) ($body['reload'] ?? false), 'the page must reload to show the real total');
        Assert::assertStringContainsString('prices in your cart have changed', (string) ($body['message'] ?? ''), 'the shopper is told to review the order');
        Assert::assertSame(0, Order::query()->count(), 'no order is created');
        Assert::assertSame(0, OrderTransaction::query()->count(), 'no transaction is created');
    }

    /**
     * The first submit saves the rule discount before it is refused, so on the
     * second the saved items are already free. A fee must still be refused.
     */
    public function aPayableOrderIsRefusedOnEverySubmit(FunctionalTester $I): void
    {
        $I->logout();
        $variation = (new ProductFactory())->withVariantAttributes(['item_price' => 5000])->create()->variants->first();
        $cart = $this->buildInstantCart($I, [[$variation, 1]]);
        $this->makeEveryLineFreeByRule();
        $this->chargeForOfflinePayment(1000);
        $payload = $this->checkoutPayload($cart->cart_hash);
        unset($payload['_fct_pay_method']);

        foreach ([1, 2] as $attempt) {
            [$status, $body] = $I->postCapturingJsonDie('/fluent-cart/v2/checkout/place-order', $payload);

            Assert::assertSame(423, $status, "submit $attempt: a payable order must not skip the payment step. Body: " . wp_json_encode($body));
            Assert::assertTrue((bool) ($body['reload'] ?? false), "submit $attempt: the page must reload to show the real total");
            Assert::assertSame(0, Order::query()->count(), "submit $attempt: no order is created");
            Assert::assertSame(0, OrderTransaction::query()->count(), "submit $attempt: no transaction is created");
        }
    }

    public function aPostedMethodIsKeptForACartARuleMakesFree(FunctionalTester $I): void
    {
        $I->logout();
        $variation = (new ProductFactory())->withVariantAttributes(['item_price' => 5000])->create()->variants->first();
        $cart = $this->buildInstantCart($I, [[$variation, 1]]);
        $this->makeEveryLineFreeByRule();

        [$status, $body] = $I->postCapturingJsonDie('/fluent-cart/v2/checkout/place-order', $this->checkoutPayload($cart->cart_hash));

        Assert::assertSame(200, $status, 'place-order must succeed. Body: ' . wp_json_encode($body));
        $order = Order::query()->first();
        Assert::assertNotNull($order, 'the checkout must create an order');
        Assert::assertSame('wp_browser_stub', (string) $order->payment_method, 'a posted method is not replaced');
        Assert::assertSame(0, (int) $order->total_amount, 'the rule discount still makes the order free');
    }

    private function methodsOn($cart): array
    {
        $checkoutData = $cart instanceof Cart ? (array)$cart->checkout_data : [];

        return [
            'payment_method' => Arr::get($checkoutData, 'payment_method'),
            'form_data'      => Arr::get($checkoutData, 'form_data._fct_pay_method'),
        ];
    }
}
