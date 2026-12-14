<?php

namespace FluentCart\App\Hooks\Cart;

use FluentCart\Api\Checkout\CheckoutApi;
use FluentCart\Api\PaymentMethods;
use FluentCart\Api\Resource\FrontendResource\CartResource;
use FluentCart\Api\Resource\CustomerResource;
use FluentCart\Api\Resource\FrontendResource\CustomerAddressResource;
use FluentCart\App\App;
use FluentCart\App\Helpers\AddressHelper;
use FluentCart\App\Helpers\CartCheckoutHelper;
use FluentCart\App\Helpers\CartHelper;
use FluentCart\App\Helpers\Helper;
use FluentCart\App\Helpers\UtmHelper;
use FluentCart\App\Models\Cart;
use FluentCart\App\Models\Product;
use FluentCart\App\Models\ProductVariation;
use FluentCart\App\Models\ShippingMethod;
use FluentCart\App\Modules\PaymentMethods\Core\GatewayManager;
use FluentCart\App\Modules\Tax\TaxModule;
use FluentCart\App\Services\CheckoutCustomFieldService;
use FluentCart\App\Services\Checkout\CheckoutService;
use FluentCart\App\Services\Localization\LocalizationManager;
use FluentCart\App\Services\Payments\PaymentHelper;
use FluentCart\App\Services\Renderer\AddressSelectRenderer;
use FluentCart\App\Services\Renderer\CartDrawerRenderer;
use FluentCart\App\Services\Renderer\CartRenderer;
use FluentCart\App\Services\Renderer\CartSummaryRender;
use FluentCart\App\Services\Renderer\CheckoutFieldsSchema;
use FluentCart\App\Services\Renderer\CheckoutRenderer;
use FluentCart\App\Services\Renderer\ProductModalRenderer;
use FluentCart\App\Services\Renderer\ShippingMethodsRender;
use FluentCart\Framework\Support\Arr;
use FluentCart\App\Services\Renderer\ModalCheckoutRenderer;

class WebCheckoutHandler
{
    public function register()
    {
        add_action('wp_ajax_fluent_cart_place_order', [$this, 'handlePlaceOrderAjax']);
        add_action('wp_ajax_nopriv_fluent_cart_place_order', [$this, 'handlePlaceOrderAjax']);

        add_action('wp_ajax_fluent_cart_checkout_routes', [$this, 'globalCheckoutRouteHandler']);
        add_action('wp_ajax_nopriv_fluent_cart_checkout_routes', [$this, 'globalCheckoutRouteHandler']);

        add_action('fluent_cart/order_bump_succeed', function ($data) {
            $cart = Arr::get($data, 'cart', null);
            $order = Arr::get($data, 'order', null);

            if (!$cart || !$order) {
                return;
            }

            $order->addLog('Order Bump Succeeded', 'Order Bump done from variation ID: ' . Arr::get($cart->checkout_data, 'order_bump.upgraded_from', '') . ' to variation ID: ' . Arr::get($cart->checkout_data, 'order_bump.upgraded_to', ''));
            $order->updateMeta('_order_bump', [
                'upgraded_from' => Arr::get($cart->checkout_data, 'order_bump.upgraded_from', ''),
                'upgraded_to' => Arr::get($cart->checkout_data, 'order_bump.upgraded_to', '')
            ]);

        });

    }

    public function globalCheckoutRouteHandler()
    {
        nocache_headers();

        $nonce = isset($_SERVER['HTTP_X_WP_NONCE']) ? sanitize_text_field(wp_unslash($_SERVER['HTTP_X_WP_NONCE'])) : '';
        if (!wp_verify_nonce($nonce, 'fluentcart') && !wp_verify_nonce($nonce, 'wp_rest')) {
            wp_send_json(['message' => __('Invalid nonce', 'fluent-cart')], 403);
            return;
        }

        $startedAt = microtime(true);

        $action = App::request()->get('fc_checkout_action');
        $result = [];
        switch ($action) {
            case 'apply_coupon':
                $result = $this->handleApplyCouponAjax();
                break;
            case 'remove_coupon':
                $result = $this->handleRemoveCouponAjax();
                break;
            case 'get_checkout_summary_view':
            case 'reapply_coupon':
                $result = $this->handleGetCheckoutSummaryViewAjax();
                break;
            case 'get_order_info':
                $result = $this->handleGetOrderInfoAjax();
                break;
            case 'save_checkout_data':
                $result = $this->patchCheckoutData();
                break;
            case 'get_country_info':
                $result = $this->handleGetCountryInfoAjax();
                break;
            case 'update_address_select':
                $result = $this->handleUpdateAddressSelectAjax();
                break;

            case 'get_shipping_methods_list_view':
                $result = $this->handleGetShippingMethodsListViewAjax();
                break;
            case 'get_shipping_rate_source':
                $result = $this->handleGetShippingRateSourceAjax();
                break;
            case 'fluent_cart_cart_update':
                $result = $this->handleCartUpdateAjax();
                break;
            case 'fluent_cart_cart_status':
                $result = $this->handleCartStatusAjax();
                break;
            case 'apply_order_bump':
                $result = $this->handleOrderBumpRequest();
                break;
            case 'get_product_modal_view':
                $result = $this->getProductModalView();
                break;
            default:
                /**
                 * Let an add-on serve its own checkout verb under this route's
                 * nonce policy, rather than standing up a second AJAX endpoint
                 * that would have to re-implement the nonce check, the WP_Error
                 * mapping and the response envelope below.
                 *
                 * Return an array (or a WP_Error) to handle the action; null —
                 * the default — preserves today's behaviour for an unknown
                 * verb, which is an empty 200.
                 *
                 * @param array|\WP_Error|null $result
                 * @param array $context ['action' => string] The requested fc_checkout_action.
                 */
                $result = apply_filters('fluent_cart/checkout/route_response', null, [
                    'action' => $action,
                ]);

                if ($result === null) {
                    $result = [];
                }
                break;
        }

        if (is_wp_error($result)) {
            wp_send_json([
                'message' => Arr::get($result, 'message') ?? $result->get_error_message()
            ], 422);
        }

        if (is_array($result)) {
            $result['_bench'] = microtime(true) - $startedAt;
        }

        wp_send_json($result, 200);
    }

    public function handlePlaceOrderAjax()
    {
        nocache_headers();
        $data = App::request()->all();

        CheckoutApi::placeOrder($data, true);
    }

    public function getShippingChargeData($cart): array
    {
        $shippingMethodId = App::request()->getSafe('shipping_method_id', 'sanitize_text_field');

        if (!$shippingMethodId) {
            $shippingMethodId = Arr::get($cart->checkout_data, 'shipping_data.shipping_method_id');
        }

        $charge = 0;
        if ($shippingMethodId) {
            // The address the order ships to: the shipping fields only with ship-to-different on,
            // otherwise billing, the same rule place-order validates the method against.
            $shippingAddress = $cart->getShippingAddress();

            $rate = AddressHelper::resolveSelectedRate(
                Arr::get($shippingAddress, 'country'),
                Arr::get($shippingAddress, 'state'),
                (array) $cart->cart_data,
                $shippingMethodId,
                $shippingAddress
            );

            if ($rate) {
                $isZoneMethod = Arr::get($rate, 'carrier') === 'manual' && is_numeric(Arr::get($rate, 'id'));
                $shippingMethod = $isZoneMethod ? ShippingMethod::query()->find(Arr::get($rate, 'id')) : null;
                $charge = $shippingMethod
                    ? CartHelper::calculateShippingMethodCharge($shippingMethod)
                    : Helper::roundCent(Arr::get($rate, 'cost', 0));
            }
            // Read-only: gateways call this on load to size their payment amount. A method this
            // address can't use adds no shipping, but the cart is left alone. Resetting it here
            // wiped valid selections, and place-order then taxed shipping from the emptied cart.
        }

        return [
            'charge' => $charge,
            'formatted_charge' => Helper::toDecimal($charge),
            'shippingMethodId' => $shippingMethodId
        ];
    }

    public function handleGetOrderInfoAjax()
    {
        $method = App::request()->getSafe('method', 'sanitize_text_field');
        $paymentManager = GatewayManager::getInstance()->get($method);
        return $paymentManager->getOrderInfo(App::request()->all());
    }

    public function handleApplyCouponAjax()
    {

        $couponCode = App::request()->getSafe('coupon_code', 'sanitize_text_field');
        $cart = CartHelper::getCart(null, false);

        if (!$cart) {
            return new \WP_Error('no_cart', __('No active cart found', 'fluent-cart'));
        }

        $result = $cart->applyCoupon($couponCode);

        if (is_wp_error($result)) {
            return $result;
        }

        $cartCouponCodes = is_array($cart->coupons) ? $cart->coupons : [];
        $couponWasApplied = false;
        foreach ($cartCouponCodes as $existingCode) {
            if (strcasecmp((string) $existingCode, (string) $couponCode) === 0) {
                $couponWasApplied = true;
                break;
            }
        }

        if (!$couponWasApplied) {
            $perCouponResults = is_array($result) ? Arr::get($result, 'coupon_results', []) : [];
            $errorMessage = '';
            foreach ($perCouponResults as $resultCode => $couponResult) {
                if (strcasecmp((string) $resultCode, (string) $couponCode) === 0) {
                    $errorMessage = Arr::get($couponResult, 'error', '');
                    if ($errorMessage !== '') {
                        break;
                    }
                }
            }
            if ($errorMessage === '') {
                $errorMessage = __('No matching coupon found for this code.', 'fluent-cart');
            }
            return new \WP_Error('coupon_not_applied', $errorMessage);
        }

        ob_start();
        (new CartSummaryRender($cart))->render($withWrapper = false);
        $summary = ob_get_clean();

        $cartTotal = $cart->getEstimatedTotal();

        $modalCheckoutRender = (new ModalCheckoutRenderer($cart));
        $enableModalCheckout = App::request()->get('modal_checkout');

        $fragments = [];

        $fragments[] = [
            'selector' => '[data-fluent-cart-checkout-page-cart-items-wrapper]',
            'content' => $summary,
            'type' => 'replace'
        ];

        if ($enableModalCheckout === 'yes') {
            $fragments[] = [
                'selector' => '[data-fluent-cart-checkout-payment-methods]',
                'content'  => $modalCheckoutRender->getFragment('payment_methods'),
                'type'     => 'replace'
            ];
        } else {
            $fragments[] = [
                'selector' => '[data-fluent-cart-checkout-payment-methods]',
                'content'  => (new CheckoutRenderer($cart))->getFragment('payment_methods'),
                'type'     => 'replace'
            ];
        }

        $fragments[] = [
            'selector' => '[data-fct-modal-checkout-summary-group]',
            'content'  => $modalCheckoutRender->getFragment('summary_group'),
            'type'     => 'replace'
        ];

        $fragments[] = [
            'selector' => '[data-fct-modal-checkout-summary]',
            'content'  => $modalCheckoutRender->getFragment('checkout_summary'),
            'type'     => 'replace'
        ];

        $fragments = array_merge($fragments, $this->getCustomCardFragments($cart));

        return [
            'fragments' => $fragments,
            'cart' => $cart,
            'total' => $cartTotal,
            'formatted_total' => Helper::toDecimal($cartTotal),
            'applied_coupons' => $cart->coupons,
            'has_subscriptions' => $cart->hasSubscription()
        ];
    }

    public function handleRemoveCouponAjax()
    {
        $couponCode = App::request()->getSafe('coupon_code', 'sanitize_text_field');
        $cart = CartHelper::getCart(null, false);

        if (!$cart) {
            return new \WP_Error('no_cart', __('No active cart found', 'fluent-cart'));
        }

        $cart = $cart->removeCoupon($couponCode);

        if (is_wp_error($cart)) {
            return $cart;
        }

        ob_start();
        (new CartSummaryRender($cart))->render($withWrapper = false);
        $summary = ob_get_clean();

        $cartTotal = $cart->getEstimatedTotal();

        $modalCheckoutRender = (new ModalCheckoutRenderer($cart));
        $enableModalCheckout = App::request()->get('modal_checkout');

        $fragments = [];

        $fragments[] = [
            'selector' => '[data-fluent-cart-checkout-page-cart-items-wrapper]',
            'content' => $summary,
            'type' => 'replace'
        ];

        if ($enableModalCheckout === 'yes') {
            $fragments[] = [
                'selector' => '[data-fluent-cart-checkout-payment-methods]',
                'content'  => $modalCheckoutRender->getFragment('payment_methods'),
                'type'     => 'replace'
            ];
        } else {
            $fragments[] = [
                'selector' => '[data-fluent-cart-checkout-payment-methods]',
                'content'  => (new CheckoutRenderer($cart))->getFragment('payment_methods'),
                'type'     => 'replace'
            ];
        }

        $fragments[] = [
            'selector' => '[data-fct-modal-checkout-summary-group]',
            'content'  => $modalCheckoutRender->getFragment('summary_group'),
            'type'     => 'replace'
        ];

        $fragments[] = [
            'selector' => '[data-fct-modal-checkout-summary]',
            'content'  => $modalCheckoutRender->getFragment('checkout_summary'),
            'type'     => 'replace'
        ];

        $fragments = array_merge($fragments, $this->getCustomCardFragments($cart));

        return [
            'fragments' => $fragments,
            'total' => $cartTotal,
            'formatted_total' => Helper::toDecimal($cartTotal),
            'applied_coupons' => $cart->coupons,
            'has_subscriptions' => $cart->hasSubscription()
        ];
    }

    public function handleGetCheckoutSummaryViewAjax()
    {
        $cart = CartHelper::getCart(null, false);
        if (!$cart) {
            return new \WP_Error('no_cart', __('No active cart found', 'fluent-cart'));
        }

        $cart = $cart->reValidateCoupons();

        $checkOutHelper = CartCheckoutHelper::make();
        $checkOutHelper->setCart($cart);

        $shippingChargeData = $this->getShippingChargeData($cart);
        $shippingCharge = Arr::get($shippingChargeData, 'charge');
        $shippingMethodId = Arr::get($shippingChargeData, 'shippingMethodId');
        $formattedShippingCharge = Arr::get($shippingChargeData, 'formatted_charge');
        $subtotal = $checkOutHelper->getItemsAmountSubtotal(false);

        $formattedSubtotal = $checkOutHelper->getItemsAmountSubtotal(true);

        $totalPrice = $checkOutHelper->getItemsAmountTotal(false) + $shippingCharge;

        // Include fee total
        $feeTotal = $cart->getFeeTotal();
        if ($feeTotal > 0) {
            $totalPrice += $feeTotal;
        }

        if (!empty($cart->checkout_data['tax_data'])) {
            $taxTotal = (int) Arr::get($cart->checkout_data, 'tax_data.tax_total', 0);
            $totalPrice += $taxTotal;
        }

        $oldShippingCharge = Arr::get($cart->checkout_data, 'shipping_data.shipping_charge', 0);

        if (!empty($shippingCharge)) {
            $cart->checkout_data = array_merge($cart->checkout_data, [
                'shipping_data' => [
                    'shipping_method_id' => $shippingMethodId,
                    'shipping_charge' => $shippingCharge
                ]
            ]);
        } else {
            $cart->checkout_data = array_merge($cart->checkout_data, [
                'shipping_data' => [
                    'shipping_method_id' => null,
                    'shipping_charge' => 0
                ]
            ]);
        }

        $cart->save();

        // shipping charge changed
        if ($shippingCharge !== $oldShippingCharge) {
            do_action('fluent_cart/checkout/shipping_data_changed', [
                'cart' => $cart
            ]);
        }


        $totalPrice = apply_filters('fluent_cart/cart/estimated_total', $totalPrice, [
            'cart' => $cart
        ]);

        // Prorate credit and upgrade discount (plan upgrade) are post-tax adjustments on
        // the payable total.
        $totalPrice = max(0, $totalPrice
            - (int) Arr::get($cart->checkout_data, 'prorate_credit.amount', 0)
            - (int) Arr::get($cart->checkout_data, 'upgrade_discount.amount', 0));

        $fragments = [];

        $cartRender = (new CheckoutRenderer($cart));
        $modalCheckoutRender = (new ModalCheckoutRenderer($cart));
        $enableModalCheckout = App::request()->getSafe('modal_checkout', 'sanitize_text_field');

        ob_start();
        (new CartSummaryRender($cart))->render(false);
        $cartSummaryInner = ob_get_clean();

        $fragments[] = [
            'selector' => '[data-fluent-cart-checkout-page-cart-items-wrapper]',
            'content' => $cartSummaryInner,
            'type' => 'replace'
        ];

        if ($enableModalCheckout === 'yes') {
            $fragments[] = [
                'selector' => '[data-fluent-cart-checkout-payment-methods]',
                'content' => $modalCheckoutRender->getFragment('payment_methods'),
                'type' => 'replace'
            ];
        } else {
            $fragments[] = [
                'selector' => '[data-fluent-cart-checkout-payment-methods]',
                'content' => $cartRender->getFragment('payment_methods'),
                'type' => 'replace'
            ];
        }

        // The checkout calls this view after an item add, remove or quantity change.
        $fragments = array_merge($fragments, $this->getCustomCardFragments($cart));

        return [
            'fragments' => $fragments,
            'total' => $totalPrice,
            'applied_coupons' => $cart->coupons,
            'shipping_charge' => $shippingCharge,
            'formatted_shipping_charge' => $formattedShippingCharge,
            'has_subscriptions' => $cart->hasSubscription(),
            'shipping_method_id' => $shippingMethodId
        ];

    }

    public function handleUpdateAddressSelectAjax()
    {
        $customer = CustomerResource::getCurrentCustomer();
        if (!$customer) {
            return [
                'message' => __('You are not authorized to view this address', 'fluent-cart')
            ];
        }

        $customerAddressId = App::request()->getSafe('customer_address_id', 'absint');
        $address = ['address' => CustomerAddressResource::getQuery()
            ->where('customer_id', $customer->id)
            ->find($customerAddressId)];

        if (!Arr::get($address, 'address')) {
            return [
                'message' => __('Address not found', 'fluent-cart')
            ];
        }

        //update address into cart
        $addressId = Arr::get($address, 'address.id');
        $country = Arr::get($address, 'address.country');
        $state = Arr::get($address, 'address.state');
        $type = Arr::get($address, 'address.type', 'billing');
        $cart = CartHelper::getCart(App::request()->get('fct_cart_hash'));

        $oldTaxTotal = Arr::get($cart->checkout_data, 'tax_data.tax_total', 0);
        $oldShippingCharge = Arr::get($cart->checkout_data, 'shipping_data.shipping_charge', 0);

        $previousFormData = Arr::get($cart->checkout_data, 'form_data', []);
        $checkoutData = Arr::wrap($cart->checkout_data);
        Arr::set($checkoutData, 'form_data.' . $type . '_address_id', $addressId);
        Arr::set($checkoutData, 'form_data.' . $type . '_country', $country);
        Arr::set($checkoutData, 'form_data.' . $type . '_state', $state);

        if ($type === 'billing' && Arr::get($checkoutData, 'form_data.ship_to_different', 'no') === 'no') {
            Arr::set($checkoutData, 'form_data.shipping_address_id', $addressId);
            Arr::set($checkoutData, 'form_data.shipping_country', $country);
            Arr::set($checkoutData, 'form_data.shipping_state', $state);
        }

        $checkoutData = (new TaxModule())->maybeInvalidateVatValidationForCountryChange($checkoutData, [
            'ship_to_different' => Arr::get($previousFormData, 'ship_to_different', 'no'),
            'billing_country'   => Arr::get($previousFormData, 'billing_country', ''),
            'shipping_country'  => Arr::get($previousFormData, 'shipping_country', ''),
        ]);

        $cart->checkout_data = $checkoutData;

        $cart->save();

        $formattedAddress = Arr::get($address, 'address.formatted_address');

        // Use output buffering to generate HTML
        ob_start();

        // Extract the address parts
        $addressParts = [
            trim(Arr::get($formattedAddress, 'address_1') ?? ''),
            trim(Arr::get($formattedAddress, 'address_2') ?? ''),
            trim(Arr::get($formattedAddress, 'city') ?? ''),
            trim(Arr::get($formattedAddress, 'state') ?? ''),
            trim(Arr::get($formattedAddress, 'country') ?? ''),
        ];

        // Filter out empty or null parts
        $addressParts = array_filter($addressParts, function ($part) {
            return $part !== '';
        });

        // Join parts with comma and space


        do_action('fluent_cart/checkout/form_data_changed', [
            'cart' => $cart
        ]);

        ob_start();
        (new CartSummaryRender($cart))->render(false);
        $cartSummaryInner = ob_get_clean();

        $newTaxTotal = Arr::get($cart->checkout_data, 'tax_data.tax_total', 0);
        $newShippingCharge = Arr::get($cart->checkout_data, 'shipping_data.shipping_charge', 0);

        $checkoutData = [
            'message' => __('Address Attached', 'fluent-cart'),
            'fragments' => [
                [
                    'selector' => '[data-fluent-cart-checkout-page-cart-items-wrapper]',
                    'content' => $cartSummaryInner,
                    'type' => 'replace'
                ]
            ],
            'tax_total_changes' => $oldTaxTotal != $newTaxTotal,
            'shipping_charge_changes' => $oldShippingCharge != $newShippingCharge
        ];

        return apply_filters('fluent_cart/checkout/checkout_data_changed', $checkoutData, ['cart' => $cart]);

    }

    public function handleGetCountryInfoAjax()
    {
        $timezone = App::request()->getSafe('timezone', 'sanitize_text_field');

        $code = App::request()->getSafe('country_code', 'sanitize_text_field');
        $countryInfo = LocalizationManager::getCountryInfoFromRequest($timezone, $code);

        return [
            'country_info' => $countryInfo
        ];
    }

    public function getShippingMethodsListView(array $data)
    {
        $availableShippingMethods = AddressHelper::getAvailableShippingMethodLists($data);
        $shippingMethods = Arr::get($availableShippingMethods, 'available_shipping_methods');
        $countryCode = Arr::get($availableShippingMethods, 'country_code');
        $status = Arr::get($availableShippingMethods, 'status');

        if ($status === false) {
            return false;
        }

        $cart = CartHelper::getCart();

        $cartRender = (new CheckoutRenderer($cart));

        ob_start();
        $cartRender->getFragment('shipping_methods');
        $content = ob_get_clean();

        return [
            'view' => $content,
            'country_code' => $countryCode,
            'shipping_methods' => $shippingMethods
        ];
    }

    public function handleGetShippingMethodsListViewAjax()
    {
        $data = [
            'country_code' => App::request()->get('country_code'),
            'state' => App::request()->get('state'),
            'timezone' => App::request()->get('timezone')
        ];

        $cart = CartHelper::getCart();

        if (!$cart || !$cart->requireShipping()) {
            return new \WP_Error('no_cart', __('No active cart found', 'fluent-cart'));
        }

        $availableShippingMethods = AddressHelper::getShippingMethods($data['country_code'], $data['state'], $data['timezone'], (array) $cart->cart_data);
        $rateSources = AddressHelper::rateSourceState();

        ob_start();

        $selectedId = Arr::get($cart->checkout_data, 'shipping_data.shipping_method_id', '');

        $selectedId = CartHelper::resolveAutoSelectShippingMethod($cart, $availableShippingMethods ?: [], $selectedId);

        // Rates carry their cost, priced against this cart in the checkout currency.
        (new ShippingMethodsRender($availableShippingMethods, $selectedId, $rateSources))->render();

        $shippingMethodsView = ob_get_clean();

        return [
            'status' => true,
            'fragments' => [
                [
                    'selector' => '[data-fluent-cart-checkout-page-shipping-methods-wrapper]',
                    'content' => $shippingMethodsView,
                    'type' => 'replace'
                ]
            ],
            'country_code' => $data['country_code'],
            'shipping_method_id' => $selectedId ?: null,
        ];
    }

    /**
     * Quotes one carrier rate source the shown list left pending. The address and
     * cart are the session's own; only the carrier's declared sources are called.
     */
    public function handleGetShippingRateSourceAjax()
    {
        $cart = CartHelper::getCart();
        if (!$cart || !$cart->requireShipping()) {
            return new \WP_Error('no_cart', __('No active cart found', 'fluent-cart'));
        }

        $carrier = App::request()->get('carrier');
        $source = App::request()->get('source');
        if (!is_string($carrier) || !is_string($source)) {
            return new \WP_Error('invalid_rate_source', __('Invalid shipping rate source.', 'fluent-cart'));
        }

        $carrier = sanitize_key($carrier);
        $source = mb_substr(sanitize_text_field($source), 0, 64);
        if ($carrier === '' || $source === '') {
            return new \WP_Error('invalid_rate_source', __('Invalid shipping rate source.', 'fluent-cart'));
        }

        return (new CheckoutRenderer($cart))->getRateSourceFragment($carrier, $source);
    }

    public function handleCartStatusAjax()
    {
        $status = CartResource::getStatus();

        // Opt-in so add-ons can refresh the drawer after a server-side cart change.
        if (App::request()->get('with_fragments') && $status) {
            $status['fragments'] = $this->buildCartDrawerFragments(
                CartHelper::getCart(null, false),
                App::request()->all()
            );
        }

        return $status;
    }

    protected function buildCartDrawerFragments($cart, $requestData)
    {
        $itemCount = 0;

        if ($cart) {
            $itemCount = count($cart->cart_data ?? []);
        }

        $cartItems = Arr::get(CartResource::getStatus(), 'cart_data', []);

        $defaultOpen = Arr::get($requestData, 'open_cart', false);
        $isAdminBarEnabled = Arr::get($requestData, 'is_admin_bar_enabled', false);

        $fragments = [];
        if (!empty($cartItems)) {
            ob_start();
            (new CartDrawerRenderer($cartItems, [
                'item_count' => $itemCount,
                'open_cart' => $defaultOpen,
                'is_admin_bar_enabled' => $isAdminBarEnabled,
                'cart' => $cart ?: null
            ]))->render();
            $cartDrawerView = ob_get_clean();

            ob_start();
            (new CartDrawerRenderer($cartItems, ['cart' => $cart ?: null]))->renderAfterItems();
            $cartDrawerAfterItemsView = ob_get_clean();

            // One renderer: its constructor runs a bundle-child query.
            $cartRenderer = new CartRenderer($cartItems);

            ob_start();
            $cartRenderer->renderAfterItems($cart ?: null);
            $cartPageAfterItemsView = ob_get_clean();

            ob_start();
            $cartRenderer->renderItems($cartItems);
            $cartDrawerItemsView = ob_get_clean();

            ob_start();
            $cartRenderer->renderTotal();
            $cartDrawerItemsTotalView = ob_get_clean();

            ob_start();
            (new CartDrawerRenderer($cartItems, [
                'item_count' => $itemCount,
                'open_cart' => $defaultOpen,
                'is_admin_bar_enabled' => $isAdminBarEnabled
            ]))->renderItemCount();
            $cartItemCount = ob_get_clean();

            $fragments = [
                [
                    'selector' => '[data-fluent-cart-cart-drawer-container]',
                    'content' => $cartDrawerView,
                    'type' => 'replace'
                ],
                [
                    'selector' => '[data-fluent-cart-drawer-after-items]',
                    'content' => $cartDrawerAfterItemsView,
                    'type' => 'replace'
                ],
                [
                    'selector' => '[data-fluent-cart-page-after-items]',
                    'content' => $cartPageAfterItemsView,
                    'type' => 'replace'
                ],
                [
                    'selector' => '[data-fluent-cart-cart-content-wrapper]',
                    'content' => $cartDrawerItemsView,
                    'type' => 'replace'
                ],
                [
                    'selector' => '[data-fluent-cart-cart-total-wrapper]',
                    'content' => $cartDrawerItemsTotalView,
                    'type' => 'replace'
                ],
                [
                    'selector' => '.fluent-cart-cart-badge-count',
                    'content' => $itemCount > 0 ? $cartItemCount : '',
                    'type' => 'replace'
                ]
            ];
        }

        if (empty($cartItems)) {
            ob_start();
            (new CartRenderer($cartItems))->renderEmpty();
            $cartDrawerItemsView = ob_get_clean();
            $fragments[] = [
                'selector' => '[data-fluent-cart-cart-content-wrapper]',
                'content' => $cartDrawerItemsView,
                'type' => 'replace'
            ];
        }

        return $fragments;
    }

    public function handleCartUpdateAjax()
    {
        $requestData = App::request()->all();

        $data = [
            'item_id'  => (int)Arr::get($requestData, 'item_id'),
            'quantity' => (int)Arr::get($requestData, 'quantity', 0),
            'by_input' => Arr::get($requestData, 'by_input', false),
            'is_custom' => Arr::get($requestData, 'is_custom', false)
        ];

        $cart = CartResource::update($data, '', $requestData);

        if (is_wp_error($cart)) {
            return $cart;
        }

        do_action('fluent_cart/checkout/cart_amount_updated', [
            'cart' => $cart
        ]);

        $fragments = $this->buildCartDrawerFragments($cart, $requestData);

        return [
            'message' => __('Cart updated successfully', 'fluent-cart'),
            'data' => apply_filters('fluent_cart/checkout/cart_updated', [
                'cart' => $cart,
            ]),
            'fragments' => $fragments
        ];
    }

    public function patchCheckoutData()
    {
        $cart = CartHelper::getCart();
        if (!$cart) {
            return new \WP_Error('no_cart', __('No active cart found', 'fluent-cart'));
        }

        $allData = App::request()->all();
        $dataKey = sanitize_text_field((string) Arr::get($allData, 'data_key'));
        $rawValue = (string) Arr::get($allData, 'data_value');
        $dataValue = $dataKey === 'order_notes' ? sanitize_textarea_field($rawValue) : sanitize_text_field($rawValue);

        $result = $this->applyCheckoutChanges($cart, $allData, $dataKey, $dataValue);
        if (!$result) {
            return [
                'message' => __('No changes detected', 'fluent-cart')
            ];
        }

        $cart = $result['cart'];
        $allData = $result['all_data'];
        $normalizeData = $result['changes'];
        $hookChanges = $result['hook_changes'];
        $taxAmountChanged = $result['tax_changed'];

        $fragments = [];

        $cartRender = (new CheckoutRenderer($cart));
        $modalCheckoutRender = (new ModalCheckoutRenderer($cart));
        $enableModalCheckout = App::request()->get('modal_checkout');

        if (!empty($hookChanges['shipping'])) {
            $fragments[] = [
                'selector' => '[data-fluent-cart-checkout-page-shipping-methods-wrapper]',
                'content' => $cartRender->getFragment('shipping_methods'),
                'type' => 'replace'
            ];
        }

        if (array_filter($hookChanges)) {
            $fragments[] = [
                'selector' => '[data-fluent-cart-checkout-page-cart-items-wrapper]',
                'content' => $cartRender->getFragment('cart_summary_fragment'),
                'type' => 'replace'
            ];

            if ($taxAmountChanged || !empty($hookChanges['shipping'])) {
                // also update the payment methods
                if ($enableModalCheckout === 'yes') {
                    $fragments[] = [
                        'selector' => '[data-fluent-cart-checkout-payment-methods]',
                        'content' => $modalCheckoutRender->getFragment('payment_methods'),
                        'type' => 'replace'
                    ];
                } else {
                    $fragments[] = [
                        'selector' => '[data-fluent-cart-checkout-payment-methods]',
                        'content' => $cartRender->getFragment('payment_methods'),
                        'type' => 'replace'
                    ];
                }

                $fragments[] = [
                    'selector' => '[data-fct-modal-checkout-summary-group]',
                    'content'  => $modalCheckoutRender->getFragment('summary_group'),
                    'type'     => 'replace'
                ];

                $fragments[] = [
                    'selector' => '[data-fct-modal-checkout-summary]',
                    'content'  => $modalCheckoutRender->getFragment('checkout_summary'),
                    'type'     => 'replace'
                ];
            }
        }

        // Re-render cart summary on payment method change (fees may depend on payment method)
        if (isset($normalizeData['_fct_pay_method'])) {
            $hasSummaryFragment = false;
            foreach ($fragments as $fragment) {
                if (Arr::get($fragment, 'selector') === '[data-fluent-cart-checkout-page-cart-items-wrapper]') {
                    $hasSummaryFragment = true;
                    break;
                }
            }

            if (!$hasSummaryFragment) {
                $fragments[] = [
                    'selector' => '[data-fluent-cart-checkout-page-cart-items-wrapper]',
                    'content'  => $cartRender->getFragment('cart_summary_fragment'),
                    'type'     => 'replace'
                ];

                $fragments[] = [
                    'selector' => '[data-fct-modal-checkout-summary-group]',
                    'content'  => $modalCheckoutRender->getFragment('summary_group'),
                    'type'     => 'replace'
                ];

                $fragments[] = [
                    'selector' => '[data-fct-modal-checkout-summary]',
                    'content'  => $modalCheckoutRender->getFragment('checkout_summary'),
                    'type'     => 'replace'
                ];
            }

            $hasMethodsFragment = in_array('[data-fluent-cart-checkout-payment-methods]', array_column($fragments, 'selector'), true);
            $offeredMethods = !$hasMethodsFragment && PaymentMethods::mayInvolveGatewayTax($cart)
                ? PaymentMethods::getCheckoutMethods($cart)
                : [];
            if (
                $offeredMethods
                && PaymentMethods::involvesGatewayTax($cart, $offeredMethods)
                && (string) $normalizeData['_fct_pay_method'] !== (string) PaymentMethods::getEffectiveMethod($cart, $offeredMethods)
            ) {
                $fragments[] = [
                    'selector' => '[data-fluent-cart-checkout-payment-methods]',
                    'content'  => $enableModalCheckout === 'yes'
                        ? $modalCheckoutRender->getFragment('payment_methods')
                        : $cartRender->getFragment('payment_methods'),
                    'type'     => 'replace'
                ];
            }
        }

        if (($dataKey === 'billing_address_id' || $dataKey === 'shipping_address_id') && $dataValue !== '') {
            // get current customer

            $customer = CustomerResource::getCurrentCustomer();

            $type = $dataKey === 'billing_address_id' ? 'billing' : 'shipping';
            $requiredShipping = $cart->requireShipping();
            $config = [
                'type' => $type,
                'product_type' => $requiredShipping ? 'physical' : 'digital',
                'with_shipping' => $requiredShipping
            ];
            if ($type === 'billing') {
                $config['with_shipping'] = Arr::get($allData, 'ship_to_different', 'no') !== 'yes';
                $config['billing_address_id'] = $dataValue;
            } else {
                $config['shipping_address_id'] = $dataValue;
            }
            $addresses = AddressHelper::getCustomerValidatedAddresses($config, $customer);
            $address = AddressHelper::getPrimaryAddress($addresses, $config, $customer, $type);
            $requirementsFields = CheckoutFieldsSchema::getCheckoutFieldsRequirements(
                $type,
                Arr::get($config, 'product_type'),
                Arr::get($config, 'with_shipping')
            );
            ob_start();
            (new AddressSelectRenderer($addresses, $address, $requirementsFields, $type))->renderAddressInfo();
            $addressRender = ob_get_clean();

            $fragments[] = [
                'selector' => '#' . $type . '_address_wrapper [data-fluent-cart-checkout-page-form-address-info-wrapper]',
                'content' => $addressRender,
                'type' => 'replace'
            ];
        }

        // A custom-field-only save changes no cart data, so typed inputs are not swapped.
        if ($normalizeData) {
            $fragments = array_merge($fragments, $this->getCustomCardFragments($cart));
        }

        $fragments = apply_filters('fluent_cart/checkout/after_patch_checkout_data_fragments', $fragments, [
            'cart' => $cart,
            'changes' => $normalizeData
        ]);

        return [
            'message' => __('Data saved successfully', 'fluent-cart'),
            'changes' => $normalizeData,
            'fragments' => $fragments,
            'cart' => $cart
        ];
    }

    /**
     * Saves checkout form changes on the cart and recalculates shipping and tax through
     * fluent_cart/checkout/before_patch_checkout_data. The theme checkout AJAX patch and
     * other callers that bring their own cart use it.
     *
     * @param Cart  $cart
     * @param array $allData the submitted form fields
     * @return array|null null when nothing changed, else cart, all_data, changes, hook_changes, tax_changed
     */
    public function applyCheckoutChanges($cart, array $allData, string $dataKey = '', string $dataValue = '', &$errors = [])
    {
        // Read before data_value overwrites a key: a checkbox group posts an array.
        $customValues = CheckoutCustomFieldService::getFormValues($allData, $cart);

        if ($dataKey) {
            $allData[$dataKey] = $dataValue;
        }

        $allData = AddressHelper::maybePushAddressDataForCheckout($allData, 'billing');

        if (Arr::get($allData, 'ship_to_different') === 'yes') {
            $allData = AddressHelper::maybePushAddressDataForCheckout($allData, 'shipping');
        } else {
            $allData = AddressHelper::mergeBillingWithShipping($allData);
        }

        $validKeys = AddressHelper::quoteFormFields() + [
            'shipping_method_id' => 'shipping_data.shipping_method_id',
            '_fct_pay_method'    => 'form_data._fct_pay_method',
        ];

        $prevFlatData = [];
        $prevCheckoutData = $cart->checkout_data;
        foreach ($validKeys as $dataName => $dataPath) {
            $prevFlatData[$dataName] = Arr::get($prevCheckoutData, $dataPath, null);
        }
        // $prevFlatData = array_filter($prevFlatData);
        $prevFlatData = array_filter($prevFlatData, function ($value) {
            return $value !== null;
        });
        $validData = Arr::only($allData, array_keys($validKeys));


        $normalizeData = [];

        foreach ($validData as $key => $value) {
            $prevValue = Arr::get($prevFlatData, $key, null);
            if ($prevValue != $value) {
                $normalizeData[$key] = $value;
            }
        }

        // Force-check the explicit data_key field — bulk POST may have already stored it as a side-effect.
        if ($dataKey && isset($validKeys[$dataKey]) && !isset($normalizeData[$dataKey])) {
            $storedValue = (string) Arr::get($prevCheckoutData, $validKeys[$dataKey], '');
            if ($storedValue !== $dataValue) {
                $normalizeData[$dataKey] = $dataValue;
            }
        }

        $prevFormData = (array) Arr::get($prevCheckoutData, 'form_data', []);
        // Strict compare: removed answers, new answers and "01" vs "1" all count as a change.
        $prevCustom = (array) Arr::get($prevFormData, 'custom_fields', []);
        ksort($prevCustom);
        $newCustom = $customValues;
        ksort($newCustom);
        $customChanged = $prevCustom !== $newCustom;

        $saveStamp = $this->saveStamp($allData);
        if ($this->isOlderSave($cart, $saveStamp)) {
            return null;
        }

        if (!$normalizeData && !$customChanged) {
            // Recorded anyway, so an older save still running cannot land after this one.
            if ($saveStamp) {
                $stampedData = $cart->checkout_data;
                $stampedData['save_stamp'] = $saveStamp;
                $cart->checkout_data = $stampedData;
                $cart->save();
            }
            return null;
        }

        // $errors names the refused values: a refused payment method is skipped, other refused fields are cleared
        $normalizeData = $this->normalizeCheckoutChangeData($normalizeData, $allData, $cart, $errors);

        if (!$normalizeData && !$customChanged) {
            return null;
        }

        // Validate these data and filter out invalid data points and also push the
        // address data into this array.


        $checkoutData = $cart->checkout_data;
        foreach ($normalizeData as $normalizeKey => $normalizeValue) {
            Arr::set($checkoutData, $validKeys[$normalizeKey], $normalizeValue);
        }

        // Replaced whole, so answers of fields removed or disabled since the last save drop.
        $checkoutData['form_data']['custom_fields'] = $customValues;

        $oldTaxTotal = (int) Arr::get($cart->checkout_data, 'tax_data.tax_total', 0);
        $wasGatewayTax = !empty(Arr::get($cart->checkout_data, 'gateway_collects_tax'));
        $fillData = [
            'checkout_data' => $checkoutData,
            'cart_data' => $cart->cart_data,
            'hook_changes' => [
                'shipping' => false,
                'tax' => false
            ]
        ];


        $fillData = apply_filters('fluent_cart/checkout/before_patch_checkout_data', $fillData, [
            'cart' => $cart,
            'prev_data' => $prevFlatData,
            'changes' => $normalizeData,
            'all_data' => $allData
        ]);

        $hookChanges = Arr::get($fillData, 'hook_changes', []);
        unset($fillData['hook_changes']);

        // Checked again: a newer save may have landed while this one re-quoted.
        if ($this->isOlderSave($cart, $saveStamp)) {
            return null;
        }
        if ($saveStamp) {
            $fillData['checkout_data']['save_stamp'] = $saveStamp;
        }

        if (isset($normalizeData['billing_email'])) {
            $cart->email = CheckoutService::getCustomerEmail(['email' => $normalizeData['billing_email']]);
        }

        if (isset($normalizeData['billing_full_name'])) {
            $fullName = $normalizeData['billing_full_name'];
            $nameParts = explode(' ', $fullName);
            $cart->first_name = array_shift($nameParts);
            $cart->last_name = implode(' ', $nameParts);
        }

        if (isset($normalizeData['billing_first_name'])) {
            $cart->first_name = $normalizeData['billing_first_name'];
        }

        if (isset($normalizeData['billing_last_name'])) {
            $cart->last_name = $normalizeData['billing_last_name'];
        }

        $cart->fill($fillData);
        $newTaxTotal = (int) Arr::get($cart->checkout_data, 'tax_data.tax_total', 0);
        // A zero-tax cart can flip the gateway gate with the total unchanged; the modal still needs its notice.
        $taxAmountChanged = $oldTaxTotal !== $newTaxTotal
            || $wasGatewayTax !== !empty(Arr::get($cart->checkout_data, 'gateway_collects_tax'));
        $cart->clearFeeCache();

        // Save the cart this call was given; for the theme checkout it is the request's cart
        $sanitizedUtmData = UtmHelper::getUtmDataOfRequest();
        $cart->utm_data = $sanitizedUtmData;

        $cart->save();

        return [
            'cart'         => $cart,
            'all_data'     => $allData,
            'changes'      => $normalizeData,
            'hook_changes' => $hookChanges,
            'tax_changed'  => $taxAmountChanged,
        ];
    }

    // Conditional custom cards re-rendered, since their conditions may read the cart (items, coupons, address).
    // The page id and number every checkout save posts; null when the request carries none.
    private function saveStamp($data)
    {
        $page = substr(preg_replace('/[^a-z0-9]/', '', strtolower((string) Arr::get($data, 'fct_save_page', ''))), 0, 40);
        $seq = (int) Arr::get($data, 'fct_save_seq', 0);

        return ($page && $seq > 0) ? ['page' => $page, 'seq' => $seq] : null;
    }

    // A timed-out save the browser gave up on can still reach PHP after a newer one from the same page.
    private function isOlderSave($cart, $stamp)
    {
        if (!$stamp) {
            return false;
        }
        $stored = Cart::query()->where('cart_hash', $cart->cart_hash)->first();
        $last = $stored ? Arr::get($stored->checkout_data, 'save_stamp') : null;

        return is_array($last) && Arr::get($last, 'page') === $stamp['page'] && (int) Arr::get($last, 'seq') >= $stamp['seq'];
    }

    private function getCustomCardFragments($cart): array
    {
        $fragments = [];
        foreach (CheckoutCustomFieldService::getConditionalSections() as $section) {
            $fragments[] = [
                'selector' => '[data-fct-custom-card="' . $section . '"]',
                'content'  => (new CheckoutRenderer($cart))->getCustomCardFragment($section),
                'type'     => 'replace',
                // The checkout keeps the card when this matches its data-fct-visible, so typing survives.
                'visible'  => CheckoutCustomFieldService::getVisibleKey($cart, $section),
            ];
        }
        // A field in a built-in card or no card swaps alone: those cards hold core inputs and are never re-rendered.
        foreach (CheckoutCustomFieldService::getSlots($cart) as $name => $key) {
            $fragments[] = [
                'selector' => '[data-fct-cf-slot="' . $name . '"]',
                'content'  => (new CheckoutRenderer($cart))->getCustomFieldSlot($name),
                'type'     => 'outer',
                'visible'  => $key,
            ];
        }

        return $fragments;
    }

    public function handleOrderBumpRequest()
    {
        $requestData = App::request()->all();

        $cart = CartHelper::getCart();
        if (!$cart) {
            return new \WP_Error('no_cart', __('No active cart found', 'fluent-cart'));
        }

        $checkoutData = $cart->checkout_data;
        if (!$cart->acceptsAdditionalItems()) {
            return new \WP_Error('invalid_request', __('This cart is locked or already has an upgrade applied.', 'fluent-cart'));
        }

        $upgradeFromVariationId = (int) Arr::get($requestData, 'upgrade_form', 0);
        $targetVariationId = (int) Arr::get($requestData, 'upgrade_to', 0);
        $bumpId = (int) Arr::get($requestData, 'bump_id', 0);

        if ($bumpId) {
            $response = new \WP_Error('invalid_bump', __('Could not apply item at this time.', 'fluent-cart'));
            return apply_filters('fluent_cart/apply_order_bump', $response, [
                'bump_id' => $bumpId,
                'cart' => $cart,
                'request_data' => $requestData
            ]);
        }

        // A locked cart may still take bumps through the accepts_additional_items
        // filter, but must never let an item it pinned be swapped out.
        if (Arr::get($checkoutData, 'is_locked') === 'yes') {
            return new \WP_Error('invalid_request', __('This cart is locked and cannot be modified.', 'fluent-cart'));
        }

        if (!$upgradeFromVariationId || !$targetVariationId) {
            return new \WP_Error('invalid_request', __('Invalid upgrade request.', 'fluent-cart'));
        }

        $productVariation = ProductVariation::query()->find($targetVariationId);

        if (!$productVariation || !$productVariation->canPurchase()) {
            return new \WP_Error('invalid_variation', __('The selected product variation is not available for purchase.', 'fluent-cart'));
        }

        if ($productVariation->payment_type === 'subscription') {
            foreach ((array) $cart->cart_data as $cartItem) {
                if ((int) Arr::get($cartItem, 'object_id') !== $upgradeFromVariationId && Arr::get($cartItem, 'other_info.payment_type') === 'subscription') {
                    return new \WP_Error('subscription_items_can_not_combined', __('Only one subscription can be purchased per order.', 'fluent-cart'));
                }
            }
        }

        $cart->removeItem($upgradeFromVariationId);
        $cart = $cart->addByVariation($productVariation, [
            'quantity' => 1,
            'append' => false
        ]);

        if (is_wp_error($cart)) {
            return $cart;
        }

        $isUpgraded = Arr::get($requestData, 'is_upgraded') === 'yes';
        if ($isUpgraded) {
            $checkoutData['order_bump'] = [
                'upgraded_from' => $upgradeFromVariationId,
                'upgraded_to' => $targetVariationId
            ];
            $existingActions = Arr::get($checkoutData, '__on_success_actions__', []);
            if (!is_array($existingActions)) {
                $existingActions = [];
            }
            $existingActions[] = 'fluent_cart/order_bump_succeed';
            $checkoutData['__on_success_actions__'] = $existingActions;
        } else {
            unset($checkoutData['order_bump']);
            $existingActions = Arr::get($checkoutData, '__on_success_actions__', []);
            if (!is_array($existingActions)) {
                $existingActions = [];
            }

            if (!empty($existingActions) && in_array('fluent_cart/order_bump_succeed', $existingActions)) {
                $existingActions = array_diff($existingActions, ['fluent_cart/order_bump_succeed']);
                $existingActions = array_values($existingActions);
            }

            if (is_array($existingActions)) {
                $existingActions = array_filter($existingActions, function ($action) {
                    return $action !== 'fluent_cart/order_bump_succeed';
                });
            }

            $checkoutData['__on_success_actions__'] = $existingActions;
        }

        $cart->checkout_data = $checkoutData;
        $cart->save();

        do_action('fluent_cart/checkout/cart_amount_updated', [
            'cart' => $cart
        ]);

        return [
            'message' => $isUpgraded ? __('Item has been applied successfully', 'fluent-cart') : __('Item has been reverted successfully', 'fluent-cart')
        ];
    }


    /**
     * @param array $errors set to field => message for each value it refused
     */
    public function normalizeCheckoutChangeData($changedData, $allData, $cart = null, &$errors = []): array
    {

        $sanitizedData = [];
        $errors = [];
        foreach ($changedData as $dataKey => $dataValue) {
            if (in_array($dataKey, ['billing_full_name', 'shipping_full_name'])) {
                $sanitizedData[$dataKey] = sanitize_text_field($dataValue);
            } else if (in_array($dataKey, ['billing_email', 'shipping_email'])) {
                if (empty($dataValue)) {
                    $sanitizedData[$dataKey] = '';
                } else {
                    $sanitizedData[$dataKey] = sanitize_email($dataValue ?? '');
                }
            } else if (in_array($dataKey, ['billing_company_name', 'shipping_company_name', 'billing_legal_registration_id'])) {
                $sanitizedData[$dataKey] = sanitize_text_field($dataValue);
            } else if ($dataKey === 'is_business') {
                $sanitizedData[$dataKey] = $dataValue === 'yes' ? 'yes' : 'no';
            } else if ($dataKey === 'billing_state' && !empty($dataValue)) {
                $billingCountry = Arr::get($allData, 'billing_country');

                $states = LocalizationManager::getInstance()->statesOptions($billingCountry);
                $countryStates = array_values(array_column($states, 'value'));
                if (!empty($states) && !in_array($dataValue, $countryStates)) {
                    $errors[$dataKey] = __('Invalid state code.', 'fluent-cart');
                    $sanitizedData[$dataKey] = null;
                } else {
                    $sanitizedData[$dataKey] = sanitize_text_field($dataValue);
                }
            } else if ($dataKey === 'shipping_state' && !empty($dataValue)) {
                $shipToDifferent = ((Arr::get($allData, 'ship_to_different', 'no') === 'yes') == 'yes');
                $shippingCountry = $shipToDifferent ? Arr::get($allData, 'shipping_country') : Arr::get($allData, 'billing_country');
                $states = LocalizationManager::getInstance()->statesOptions($shippingCountry);
                if (!empty($states) && !in_array($dataValue, array_column($states, 'value'))) {
                    $errors[$dataKey] = __('Invalid state code.', 'fluent-cart');
                    $sanitizedData[$dataKey] = null;
                } else {
                    $sanitizedData[$dataKey] = sanitize_text_field($dataValue);
                }
            } else if ($dataKey === '_fct_pay_method') {
                // Placement's checks plus the list's currency check; a method that fails them leaves the saved one as is.
                $value = sanitize_text_field($dataValue);
                $gateway = GatewayManager::has($value) ? GatewayManager::getInstance($value) : null;
                if (
                    $gateway
                    && $gateway->isCurrencySupported()
                    && Arr::get($gateway->validatePaymentMethod(['isValid' => false]), 'isValid')
                    && (!$cart || PaymentHelper::isOfferedForCart($gateway, $cart))
                ) {
                    $sanitizedData[$dataKey] = $value;
                } else {
                    $errors[$dataKey] = __('Invalid payment method.', 'fluent-cart');
                }
            } else if ($dataKey === 'shipping_method_id' && $cart && !$cart->requireShipping()) {
                // Nothing to ship: never quote carriers for it.
                $sanitizedData[$dataKey] = null;
            } else if ($dataKey === 'shipping_method_id') {
                $shipToDifferent = ((Arr::get($allData, 'ship_to_different', 'no') === 'yes') == 'yes');
                $prefix = $shipToDifferent ? 'shipping_' : 'billing_';
                $countryKey = $prefix . 'country';
                $stateKey = $prefix . 'state';
                $shippingCountry = Arr::has($changedData, $countryKey) ? Arr::get($changedData, $countryKey) : Arr::get($allData, $countryKey);
                $shippingState = Arr::has($changedData, $stateKey) ? Arr::get($changedData, $stateKey) : Arr::get($allData, $stateKey);
                $availableShippingMethods = AddressHelper::getShippingMethods($shippingCountry, $shippingState, null, $cart ? (array) $cart->cart_data : null, [
                    'postcode'  => Arr::has($changedData, $prefix . 'postcode') ? Arr::get($changedData, $prefix . 'postcode') : Arr::get($allData, $prefix . 'postcode'),
                    'city'      => Arr::has($changedData, $prefix . 'city') ? Arr::get($changedData, $prefix . 'city') : Arr::get($allData, $prefix . 'city'),
                    'form_data' => array_merge($allData, $changedData),
                ] + AddressHelper::quoteContact(array_merge($allData, $changedData)));

                // WP_Error's $errors/$error_data are public, so foreach happily walks
                // them and warns on every element. The "no methods" branches return
                // WP_Error, and disabling the manual carrier makes that reachable on
                // an ordinary physical checkout rather than only a misconfigured store.
                if (is_wp_error($availableShippingMethods)) {
                    $availableShippingMethods = [];
                }

                $found = false;
                foreach ($availableShippingMethods as $method) {
                    if (is_scalar($dataValue) && (string) Arr::get($method, 'id') === (string) $dataValue) {
                        $found = true;
                        break;
                    }
                }

                if (!$found) {
                    $errors[$dataKey] = __('Invalid shipping method.', 'fluent-cart');
                    $sanitizedData[$dataKey] = null;
                } else {
                    $sanitizedData[$dataKey] = sanitize_text_field($dataValue);
                }
            } else if ($dataKey === 'order_notes') {
                $sanitizedData[$dataKey] = sanitize_textarea_field($dataValue);
            } else {
                $sanitizedData[$dataKey] = sanitize_text_field($dataValue);
            }
        }

        // A card number typed into a name field must not reach the cart row.
        // Place order then shows the field error from CheckoutApi::validateData().
        foreach (['billing_full_name', 'shipping_full_name', 'billing_first_name', 'billing_last_name'] as $nameKey) {
            if (isset($sanitizedData[$nameKey]) && CheckoutApi::containsCardNumber($sanitizedData[$nameKey])) {
                $sanitizedData[$nameKey] = '';
            }
        }

        return $sanitizedData;
    }

    private function pushAddressData($data, $type = 'billing')
    {
        return AddressHelper::maybePushAddressDataForCheckout($data, $type);
    }

    public function getProductModalView()
    {
        $productId = App::request()->getSafe('product_id', 'intval');
        $product = Product::query()->find($productId);

        // Same visibility as a WordPress single post: drafts never, private only for readers of private posts.
        $isVisible = $product && (
            $product->post_status === 'publish'
            || ($product->post_status === 'private' && current_user_can('read_private_posts'))
        );

        if (!$isVisible) {
            return new \WP_Error('product_not_found', __('Product not found', 'fluent-cart'));
        }
        ob_start();
        (new ProductModalRenderer($product))->render();
        $view = ob_get_clean();
        return [
            'view' => $view
        ];
    }

}
