<?php

namespace FluentCart\Api;

use FluentCart\App\Models\Cart;
use FluentCart\App\Modules\PaymentMethods\Core\AbstractPaymentGateway;
use FluentCart\App\Modules\PaymentMethods\Core\GatewayManager;
use FluentCart\App\Modules\PaymentMethods\StripeGateway\Stripe;
use FluentCart\App\Modules\Tax\TaxModule;
use FluentCart\Framework\Support\Arr;
use FluentCart\Framework\Support\Collection;

class  PaymentMethods
{
    private static bool $resolvingMethod = false;

    /**
     * @return array
     *
     * All payment methods
     * @throws \Exception
     */
    public function getAll(): array
    {
        $manager = GatewayManager::getInstance();
        return $manager->getAllMeta();
        //return apply_filters('fluent_cart/payments/get_global_payment_methods', []);
    }

    public static function getLogos(): array
    {
        $manager = GatewayManager::getInstance();
        $paymentInstanceMeta = $manager->getAllMeta();
        return Collection::make($paymentInstanceMeta)->pluck('logo', 'route')->toArray();
    }

    public static function getIcons(): array
    {
        $manager = GatewayManager::getInstance();
        $paymentInstanceMeta = $manager->getAllMeta();
        return Collection::make($paymentInstanceMeta)->pluck('icon', 'route')->toArray();
    }

    /**
     * @return array
     *
     * All active payment methods
     */
    public static function getActiveMethodInstance($cart = null): array
    {
        $paymentMethods = GatewayManager::getInstance()->all();
        $activePaymentMethods = [];

        $hasSubscription = $cart ? $cart->hasSubscription() : false;

        $hasZeroRecurring = false;
        if ($hasSubscription && $cart) {
            foreach ($cart->cart_data as $item) {
                if (Arr::get($item, 'is_recurring_coupon') === 'yes' && Arr::get($item, 'line_total') === 0) {
                    $hasZeroRecurring = true;   
                    break;
                }
            }
        }

        foreach ($paymentMethods as $paymentMethod) {
            $settings = $paymentMethod->settings->get();
            if (Arr::get($settings, 'is_active') === 'yes') {
                $isCurrencySupported = $paymentMethod->isCurrencySupported();
                if (!$isCurrencySupported || ($hasZeroRecurring && !$paymentMethod->has('zero_recurring'))) {
                    continue;
                }

                $activePaymentMethods[] = $paymentMethod;
            }
        }

        // Sort by saved order if available
        $savedOrder = get_option('fluent_cart_payment_methods_order', []);
        if (!empty($savedOrder) && is_array($savedOrder)) {
            $orderMap = array_flip($savedOrder);
            usort($activePaymentMethods, function($a, $b) use ($orderMap) {
                $aOrder = $orderMap[$a->getMeta('route')] ?? PHP_INT_MAX;
                $bOrder = $orderMap[$b->getMeta('route')] ?? PHP_INT_MAX;
                return $aOrder <=> $bOrder;
            });
        }

        return $activePaymentMethods;
    }

    /** The gateways this cart can pay with: active, currency-supported, and kept by the list filter. */
    public static function getCheckoutMethods(Cart $cart): array
    {
        return apply_filters('fluent_cart/checkout_active_payment_methods', static::getActiveMethodInstance($cart), [
            'cart' => $cart
        ]);
    }

    /**
     * The route of the method this cart pays with unless the buyer picks another.
     * A saved method no longer offered falls back to the first offered only when a tax-collecting gateway is
     * involved; other carts keep it, so no radio is checked.
     *
     * @param array|null $offered a list the caller already built; null builds it here
     * @return string
     */
    public static function getEffectiveMethod(Cart $cart, $offered = null)
    {
        $isNested = self::$resolvingMethod;
        self::$resolvingMethod = true;

        try {
            if ($offered === null) {
                $offered = static::getCheckoutMethods($cart);
            }

            $route = (string) Arr::get($cart->checkout_data, 'form_data._fct_pay_method', '');

            $isOffered = false;
            foreach ($offered as $method) {
                if ($method->getMeta('route') === $route) {
                    $isOffered = true;
                    break;
                }
            }

            if (!$route || (!$isOffered && static::involvesGatewayTax($cart, $offered))) {
                $firstMethod = reset($offered);
                $route = $firstMethod ? $firstMethod->getMeta('route') : '';
            }

            // A selected-method callback that reads the cart total can re-enter here.
            if ($isNested) {
                return $route;
            }

            /**
             * The payment method rendered as checked. An add-on that renders its own
             * selector outside this list (e.g. saved payment methods) returns a route
             * that is not in the list, so no gateway here is checked — the page then
             * arrives with the add-on's choice already selected instead of a gateway
             * being checked first and switched over by JS after load.
             *
             * @param string $selectedPaymentMethod
             * @param array  $context ['cart' => Cart, 'payment_methods' => array]
             */
            return (string) apply_filters('fluent_cart/checkout/selected_payment_method', $route, [
                'cart'            => $cart,
                'payment_methods' => $offered
            ]);
        } finally {
            if (!$isNested) {
                self::$resolvingMethod = false;
            }
        }
    }

    /** Whether the cart's effective method is a gateway that calculates the tax itself. */
    public static function cartCollectsOwnTax(Cart $cart): bool
    {
        return static::mayInvolveGatewayTax($cart)
            && static::routeCollectsTax((string) static::getEffectiveMethod($cart), $cart);
    }

    /**
     * Hook-free superset of involvesGatewayTax(): reads active gateways without the list filters,
     * so carts with no tax-collecting gateway fire no extra filter or query.
     */
    public static function mayInvolveGatewayTax(Cart $cart): bool
    {
        if (Arr::get($cart->checkout_data, 'gateway_collects_tax')) {
            return TaxModule::isTaxEnabled();
        }

        if (static::routeCollectsTax((string) Arr::get($cart->checkout_data, 'form_data._fct_pay_method', ''), $cart)) {
            return true;
        }

        foreach (GatewayManager::getInstance()->all() as $gateway) {
            if ($gateway instanceof AbstractPaymentGateway
                && Arr::get($gateway->settings->get(), 'is_active') === 'yes'
                && $gateway->collectsTaxForCart($cart)) {
                return TaxModule::isTaxEnabled();
            }
        }

        return false;
    }

    /**
     * Whether a tax-collecting gateway takes part in this cart: the cart was gated last time, or the
     * saved or any offered gateway collects tax. Carts where none does, or with FluentCart tax off, behave as before.
     */
    public static function involvesGatewayTax(Cart $cart, array $offered): bool
    {
        if (Arr::get($cart->checkout_data, 'gateway_collects_tax')) {
            return TaxModule::isTaxEnabled();
        }

        if (static::routeCollectsTax((string) Arr::get($cart->checkout_data, 'form_data._fct_pay_method', ''), $cart)) {
            return true;
        }

        foreach ($offered as $method) {
            if ($method instanceof AbstractPaymentGateway && $method->collectsTaxForCart($cart)) {
                return TaxModule::isTaxEnabled();
            }
        }

        return false;
    }

    public static function routeCollectsTax(string $route, Cart $cart): bool
    {
        if (!$route) {
            return false;
        }

        $gateway = GatewayManager::gateway($route);

        return $gateway instanceof AbstractPaymentGateway
            && $gateway->collectsTaxForCart($cart)
            && TaxModule::isTaxEnabled();
    }

    public static function getActiveMeta(): array
    {
        $methodInstance = static::getActiveMethodInstance();
        $activePaymentMethods = [];
        foreach ($methodInstance as $method) {
            $activePaymentMethods[] = $method->getMeta();
        }
        return $activePaymentMethods;
    }


    /**
     * @param string $method name like stripe, PayPal etc
     * Get payment method to connect info if any method uses connecting
     * @return array
     *
     */
    public function getConnectInfo($method)
    {
        return apply_filters('fluent_cart/get_payment_connect_info_' . sanitize_text_field($method), [], []);
    }

}
