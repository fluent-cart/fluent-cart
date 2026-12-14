<?php

namespace FluentCart\App\Services\Checkout;

use FluentCart\Api\Checkout\CheckoutApi;
use FluentCart\Api\PaymentMethods;
use FluentCart\Api\Resource\CustomerResource as ApiCustomerResource;
use FluentCart\App\App;
use FluentCart\App\Events\Order\OrderCreated;
use FluentCart\App\Helpers\AddressHelper;
use FluentCart\App\Helpers\CartCheckoutHelper;
use FluentCart\App\Helpers\CartHelper;
use FluentCart\App\Helpers\CheckoutProcessor;
use FluentCart\App\Helpers\Helper;
use FluentCart\App\Helpers\Status;
use FluentCart\App\Helpers\UtmHelper;
use FluentCart\App\Models\Cart;
use FluentCart\App\Models\Customer;
use FluentCart\App\Models\CustomerAddresses;
use FluentCart\App\Models\Order;
use FluentCart\App\Models\OrderAddress;
use FluentCart\App\Modules\MultiCurrency\Services\CartCurrency;
use FluentCart\App\Modules\Tax\TaxModule;
use FluentCart\App\Services\CheckoutCustomFieldService;
use FluentCart\App\Services\CheckoutService as CartCheckoutService;
use FluentCart\App\Services\CustomerIdentity\CustomerMergeState;
use FluentCart\App\Services\CustomerIdentity\EmailVerificationService;
use FluentCart\App\Services\OrderService;
use FluentCart\App\Services\Payments\PaymentHelper;
use FluentCart\App\Services\Payments\PaymentInstance;
use FluentCart\App\Services\Renderer\CheckoutFieldsSchema;
use FluentCart\Framework\Support\Arr;

/**
 * Places an order from the current cart and returns the gateway's answer.
 * Every refusal throws CheckoutException with the payload and HTTP status the
 * theme checkout has always sent, so callers decide how to answer.
 */
class CheckoutService
{
    /** @var string The CheckoutApi class placeOrder() was called through. */
    private static $api = CheckoutApi::class;

    /**
     * The checkout page was priced at another rate or currency: re-price the
     * cart and reload, so the total and payment form match what is charged.
     * The notice explains why once the page has reloaded.
     */
    private static function refuseForCurrency(Cart $cart, \WP_Error $error, array $data)
    {
        CartCurrency::releaseCheckout($cart);
        $checkoutData = is_array($cart->checkout_data) ? $cart->checkout_data : [];
        $checkoutData['__checkout_error_notices'] = [$error->get_error_message()];
        // The note saves on a debounce the reload can beat; keep the posted one for the reloaded page.
        if (is_scalar(Arr::get($data, 'order_notes'))) {
            Arr::set($checkoutData, 'form_data.order_notes', sanitize_textarea_field((string) $data['order_notes']));
        }
        $cart->checkout_data = $checkoutData;
        $cart->save();

        throw new CheckoutException($error->get_error_code(), [
            'status'  => 'failed',
            'message' => $error->get_error_message(),
            'reload'  => true,
        ], 423);
    }

    /**
     * @param array $data The submitted checkout form.
     * @param bool $fromCheckout Kept for the CheckoutApi::placeOrder() signature.
     * @param string $api The CheckoutApi class whose helpers run, so a subclass's overrides apply.
     * @return array The gateway's answer, sent to the shopper as is.
     * @throws CheckoutException
     */
    public static function placeOrder(array $data, $fromCheckout = false, $api = CheckoutApi::class)
    {
        $previousApi = static::$api;
        static::$api = $api;

        try {
            return static::placeCartOrder($data);
        } finally {
            static::$api = $previousApi;
        }
    }

    /**
     * @throws CheckoutException
     */
    private static function placeCartOrder(array $data)
    {
        $cart = CartHelper::getCart();

        if (!$cart || !$cart->cart_data || $cart->stage === 'completed') {
            throw static::emptyCart();
        }

        // Serialize all submissions of one cart BEFORE the prevOrder read: locking later
        // (or per-order) lets two concurrent first submissions both see prevOrder = null
        // and create two orders -> two idempotency keys -> double charge.
        $lockName = static::acquireCartLock($cart->cart_hash);

        try {
            return static::placeLockedOrder($cart, $data);
        } finally {
            static::releaseCartLock($lockName);
        }
    }

    /**
     * @throws CheckoutException
     */
    private static function placeLockedOrder(Cart $cart, array $data)
    {
        $userTz = Arr::get($data, 'user_tz', 'UTC');

        // Price shipping from the quote the customer saw, not a fresh carrier call.
        AddressHelper::reuseCarrierQuotes();

        // Re-read under the lock (fresh(), not getCart() — that one is request-cached):
        // a submission we waited on may have completed this cart meanwhile.
        $cart = $cart->fresh();
        if (!$cart || !$cart->cart_data || $cart->stage === 'completed') {
            throw static::emptyCart();
        }

        // The currency and rate the page was priced at (dev-docs/multi-currency/
        // 05-storefront-cart-checkout.md), checked on the cart as submitted: coupon revalidation, tax,
        // shipping and fee hooks below save the cart, and a save re-prices an
        // expired lock — which would accept a rate the shopper never saw.
        // Accepted, the lock is held for the rest of this checkout.
        $shownCurrency = sanitize_text_field((string) Arr::get($data, 'fct_shown_currency', ''));
        $shownQuote = sanitize_text_field((string) Arr::get($data, 'fct_shown_quote', ''));
        $currencySnapshot = CartCurrency::checkoutSnapshot($cart, $shownCurrency, $shownQuote);
        if (is_wp_error($currencySnapshot)) {
            static::refuseForCurrency($cart, $currencySnapshot, $data);
        }
        CartCurrency::holdForCheckout($cart);

        // Coupon conditions are judged against the email the order is placed under, not a typed or stale one.
        $postedEmail = is_string(Arr::get($data, 'billing_email')) ? sanitize_email($data['billing_email']) : '';
        $cart->email = static::getCustomerEmail(['email' => is_email($postedEmail) ? $postedEmail : $cart->email]);
        $appliedCoupons = (array) $cart->coupons;
        $cart = $cart->reValidateCoupons();
        if (!is_wp_error($cart) && array_udiff($appliedCoupons, (array) $cart->coupons, 'strcasecmp')) {
            static::refuseForCurrency($cart, new \WP_Error(
                'coupon_removed',
                __('A coupon no longer applies to your order and was removed. Please review your order and place it again.', 'fluent-cart')
            ), $data);
        }

        // Never charge a price the shopper did not see: re-price and let them review.
        // Same refusal as a changed rate, so the reloaded page shows the notice.
        if ($cart->refreshStalePrices()) {
            static::refuseForCurrency($cart, new \WP_Error(
                'prices_changed',
                __('Some prices in your cart have changed. Please review your order and place it again.', 'fluent-cart')
            ), $data);
        }

        $cartData = $cart->cart_data;

        // Carts stored before the quantity ceiling existed can still hold an overflowing line.
        foreach ($cartData as $cartItem) {
            $quantityError = CartHelper::validateQuantity(Arr::get($cartItem, 'quantity', 1));
            if ($quantityError) {
                throw new CheckoutException($quantityError->get_error_code(), [
                    'status'  => 'failed',
                    'message' => $quantityError->get_error_message(),
                ], 422);
            }
        }
        $prevOrder = $cart->order;
        if ($prevOrder) {
            $prevOrder->load('order_items');
        }
        $isLockedCart = $cart->isLocked();

        // A pay link opened before another paid renewal covered this invoice's period.
        if ($prevOrder && $prevOrder->type === Status::ORDER_TYPE_RENEWAL && $prevOrder->getMeta('replaced_by_order_id')) {
            throw new CheckoutException('invoice_already_paid', [
                'status'  => 'failed',
                'message' => __('This invoice is already paid by another order.', 'fluent-cart'),
            ]);
        }

        if ($prevOrder &&
            (
                in_array($prevOrder->status, Status::getOrderSuccessStatuses()) ||
                !in_array($prevOrder->payment_status, Status::getPaymentRetryableStatuses())
            )
        ) {
            if ($isLockedCart) {
                // Locked carts are bound to a specific order (e.g. pay-for-order links),
                // so a finalized order really means there is nothing left to pay.
                throw new CheckoutException('order_already_completed', [
                    'status'  => 'failed',
                    'message' => __('You have already completed this order.', 'fluent-cart'),
                ]);
            }

            // The linked order is already finalized but the cart was never marked
            // completed (e.g. a stale cart resurrected by the logged-in user lookup).
            // Detach the dead order so the customer can check out again instead of
            // being blocked on every future purchase.
            $cart->order_id = null;
            $checkoutData = $cart->checkout_data;
            unset($checkoutData['is_locked']);
            $cart->checkout_data = $checkoutData;
            $cart->save();
            $prevOrder = null;
            $isLockedCart = false;
        }

        $data = static::addLoggedUserData($data);


        // Validate using filter hook (allows addons/modules to validate)
        $validation = apply_filters('fluent_cart/checkout/validate_before_process', true, $data);

        if (is_wp_error($validation)) {
            throw new CheckoutException($validation->get_error_code(), [
                'status'  => 'failed',
                'code'    => $validation->get_error_code(),
                'message' => $validation->get_error_message(),
            ], 403);
        }

        // order_id unlocks another order's addresses in prepareAddressData(), so it
        // may only come from this cart's own order, never from the request.
        unset($data['order_id']);

        // A saved address applies only when the shopper picked one. A retry after a
        // failed payment keeps the typed address, as the first attempt does.
        if (!empty($data['billing_address_id']) && $prevOrder) {
            $data['order_id'] = $prevOrder->id;
        }

        $data = static::prepareAddressData($data);

        $cartCheckoutService = new CartCheckoutService($cartData);
        $validatedData = static::$api::validateData($data, $cart, $cartCheckoutService, $prevOrder);

        if (is_wp_error($validatedData)) {
            throw new CheckoutException($validatedData->get_error_code(), [
                'status' => 'failed',
                'errors' => $validatedData->get_error_data(),
            ]);
        }

        // Taken out at once so the judged answers reach only saveAnswers(), not cart data or hooks.
        $customFieldValues = Arr::pull($validatedData, 'custom_field_values');

        if (!CheckoutFieldsSchema::isFullNameRequired()) {
            // First/Last name mode: the form posts those fields; the full name is derived from them.
            $validatedData['billing_full_name'] = trim(
                Arr::get($validatedData, 'billing_first_name') . ' ' . Arr::get($validatedData, 'billing_last_name')
            );
        }

        $orderData = OrderService::groupSanitizedData($validatedData);

        // The form posts the method twice: the checked radio (fc_shipping_method) and its
        // hidden mirror (fc_selected_shipping_method). validateData() checks only the mirror
        // against the address's rates, so pricing from the radio let a request pass with one
        // method and be charged by another, from a zone the address is not in. Read from
        // $validatedData, not the sanitized copy in others: that is the exact id checked.
        $shippingMethod = null;
        $shippingCharge = 0;
        if (!$cartCheckoutService->isAllDigital()) {
            $shippingMethod = static::$api::runShippingStep('resolveShippingRate', [$validatedData, $cartData, Arr::get($validatedData, 'fc_selected_shipping_method', '')]);
            if ($shippingMethod) {
                $shippingCharge = Helper::roundCent(Arr::get($shippingMethod, 'cost', 0));
            }
        }

        Arr::set($orderData, 'others.shipping_total', $shippingCharge);

        $cartCheckoutHelper = CartCheckoutHelper::make();

        try {
            OrderService::validateProducts($cartCheckoutHelper->getItems(), $prevOrder);
        } catch (\Exception $e) {
            throw new CheckoutException('product_unavailable', [
                'message' => $e->getMessage(),
            ], 422);
        }

        // A fixed fee stays on a 100% discounted cart, and the page offers methods for it. Fees can
        // follow the method, so price them for the posted one, as the order below is.
        $feeCart = clone $cart;
        static::setPaymentMethod($feeCart, Arr::get($orderData, 'others._fct_pay_method'));
        static::setFormFields($feeCart, $validatedData);
        $feeCart->email = static::getCustomerEmail(Arr::get($orderData, 'billing_address', []));
        $feeCart->clearFeeCache();

        // The page hides the payment methods at a $0 total, and its total counts
        // discounts the saved items do not hold yet (a pricing rule). Trusted only
        // where the saved items alone would refuse the missing method.
        $shownFree = !Arr::get($orderData, 'others._fct_pay_method')
            && $cartCheckoutHelper->getItemsAmountTotal(false, false) + $shippingCharge > 0
            && $cart->getEstimatedTotal() <= 0 && $cart->getEstimatedRecurringTotal() <= 0;

        $paymentMethod = PaymentHelper::resolvePayMethod($cartCheckoutHelper, $orderData, $shippingCharge + $feeCart->getFeeTotal(), $shownFree);
        if (is_wp_error($paymentMethod)) {
            throw new CheckoutException($paymentMethod->get_error_code(), [
                'status'  => 'failed',
                'message' => $paymentMethod->get_error_message(),
                'data'    => []
            ], 423);
        }

        // The page priced tax for another method: re-price for this one and reload. A method forced for a
        // zero total is not the buyer's pick and has no tax to differ.
        $shownGatewayTax = !empty(Arr::get($cart->checkout_data, 'gateway_collects_tax')) && TaxModule::isTaxEnabled();
        if ($paymentMethod === Arr::get($orderData, 'others._fct_pay_method')
            && $shownGatewayTax !== PaymentMethods::routeCollectsTax((string) $paymentMethod, $cart)) {
            static::setPaymentMethod($cart, $paymentMethod);
            static::setFormFields($cart, $validatedData);
            do_action('fluent_cart/cart/cart_data_items_updated', ['cart' => $cart, 'scope' => 'payment_method_fee_recalculate']);
            static::refuseForCurrency($cart, new \WP_Error(
                'tax_changed',
                __('The tax changed for this payment method. Please review your order and place it again.', 'fluent-cart')
            ), $data);
        }

        // The reused order's transaction keeps its vendor ids; the old gateway may refuse the switch.
        if ($prevOrder) {
            $switchValidation = apply_filters('fluent_cart/checkout/validate_payment_method_switch', true, [
                'order'          => $prevOrder,
                'payment_method' => $paymentMethod,
            ]);
            if (is_wp_error($switchValidation)) {
                throw new CheckoutException($switchValidation->get_error_code(), [
                    'status'  => 'failed',
                    'code'    => $switchValidation->get_error_code(),
                    'message' => $switchValidation->get_error_message(),
                ], 403);
            }
        }

        Arr::set($orderData, 'others.payment_method', $paymentMethod);

        $orderData['user_tz'] = $userTz;

        $customer = static::getOrCreateCustomer($cartCheckoutHelper, $orderData);

        $shouldCreateUser = static::$api::shouldCreateUser($orderData, Arr::get($orderData, 'billing_address', []));

        // Ensure cart has the current payment method, the order's email and the
        // submitted checkout fields before recalculating fees. The page saves
        // each of them separately, and that save can lag or be sent on its own,
        // so anything that prices this order reads what the order is placed under.
        static::setPaymentMethod($cart, $paymentMethod);
        static::setFormFields($cart, $validatedData);
        $cart->email = $customer->email;

        // The helper's instance prices the order shipping charge below, so it
        // carries the same method, fields and email from here on.
        $helperCart = $cartCheckoutHelper->getCart();
        if ($helperCart && $helperCart !== $cart) {
            static::setPaymentMethod($helperCart, $paymentMethod);
            static::setFormFields($helperCart, $validatedData);
            $helperCart->email = $customer->email;
        }

        $cart->clearFeeCache();
        $fees = $cart->getFees();

        // A pricing rule can make this order's postage cheaper. The cart holds the
        // cheaper figure during the tax recalculation, then gets the real price back.
        // Shipping tax itself comes from each line's share, which TaxModule discounts
        // through this same filter. Its own hook keeps fluent_cart/cart/shipping_total,
        // and the Shipping row it draws, untouched.
        $preDiscountShippingCharge = (int)$shippingCharge;
        $shippingCharge = apply_filters('fluent_cart/checkout/order_shipping_charge', $shippingCharge, [
            'cart' => $cartCheckoutHelper->getCart(),
        ]);
        $shippingDiscount = max(0, $preDiscountShippingCharge - (int)$shippingCharge);

        if ($shippingDiscount > 0) {
            static::setCartShippingCharge($cart, (int)$shippingCharge);
            $cart->shippingRulesApplied = true;
        }

        // Recompute cart tax data so fee_tax/fee_tax_lines reflect fees for the current
        // payment method. The scope prevents ShippingModule from running unnecessarily.
        do_action('fluent_cart/cart/cart_data_items_updated', ['cart' => $cart, 'scope' => 'payment_method_fee_recalculate']);

        // TaxModule::recalculateTax() refreshes checkout_data['fees'] (RC-adjusted amounts,
        // deduplication) — reload so persisted fee items match the recomputed fee tax metadata.
        // Without a tax recalculation the saved list can still hold a filter fee
        // that no longer applies, so keep only fees getFees() returned.
        $liveFeeKeys = array_map(function ($fee) {
            return $fee['source'] . ':' . $fee['key'];
        }, $fees);
        $fees = array_values(array_filter((array) Arr::get($cart->checkout_data, 'fees', $fees), function ($fee) use ($liveFeeKeys) {
            return in_array(sanitize_key(Arr::get($fee, 'source') ?: 'custom') . ':' . sanitize_key((string) Arr::get($fee, 'key')), $liveFeeKeys, true);
        }));

        $taxBehavior = apply_filters('fluent_cart/cart/tax_behavior', 0, ['cart' => $cart]);
        $taxTotal = (int)Arr::get($cart->checkout_data, 'tax_data.tax_total', 0);
        $shippingTax = (int)Arr::get($cart->checkout_data, 'tax_data.shipping_tax', 0);
        $storeTaxBehavior = (int)Arr::get($cart->checkout_data, 'tax_data.store_tax_behavior', $taxBehavior);
        $exclusiveTaxTotal = (int)Arr::get($cart->checkout_data, 'tax_data.exclusive_tax_total', 0);
        $feeTax = (int)Arr::get($cart->checkout_data, 'tax_data.fee_tax', 0);
        $feeTaxLines = (array)Arr::get($cart->checkout_data, 'tax_data.fee_tax_lines', []);

        // Tax is done, so the cart gets its real postage price back. The rule runs
        // fresh on every place-order, and a customer returning after a failed payment
        // must never be discounted from an already discounted charge. Saved here
        // because nothing after this writes the cart.
        if ($shippingDiscount > 0) {
            static::setCartShippingCharge($cart, $preDiscountShippingCharge);
            $cart->shippingRulesApplied = false;
            $cart->save();
        }

        // For dynamic RC + inclusive pricing, reduce the shipping charge to net before storing.
        // The fluent_cart/cart/shipping_total filter (registered by TaxModule) handles the logic.
        $shippingCharge = apply_filters('fluent_cart/cart/shipping_total', $shippingCharge, ['cart' => $cart]);

        // The discount has to be counted in the same money as the charge it is
        // stored beside, or a receipt adding the two back together names a price
        // the order never had. The filter above can turn both into net amounts,
        // and it stops at zero, so the full price goes through it as well.
        if ($shippingDiscount > 0) {
            $preDiscountShippingCharge = (int)apply_filters(
                'fluent_cart/cart/shipping_total',
                $preDiscountShippingCharge,
                ['cart' => $cart]
            );
            $shippingDiscount = max(0, $preDiscountShippingCharge - (int)$shippingCharge);
        }

        // Every stage above priced the cart at the lock accepted on entry;
        // refuse rather than build the order at a rate the shopper was not shown
        $lockChanged = CartCurrency::heldLockChanged($cart);
        if ($lockChanged) {
            static::refuseForCurrency($cart, $lockChanged, $data);
        }

        // Last chance to write into cart_data before the order is built from it.
        // The helper's copy was read before $cart was recalculated; build the order
        // from $cart so a discount withdrawn on a retry can't be counted twice.
        $cartCheckoutHelper->setCart($cart);

        do_action('fluent_cart/checkout/before_order_processing', [
            'cart' => $cart,
        ]);

        $checkoutProcessor = new CheckoutProcessor($cartCheckoutHelper->getItems(), [
            'currency_snapshot'         => $currencySnapshot,
            'customer_id'               => $customer->id,
            'user_tz'                   => $userTz,
            'create_account_after_paid' => $shouldCreateUser ? 'yes' : 'no',
            'shipping_charge'           => $shippingCharge,
            'shipping_method_id'        => $shippingMethod ? static::$api::runShippingStep('normalizeShippingMethodId', [Arr::get($shippingMethod, 'id')]) : 0,
            'shipping_method_title'     => $shippingMethod ? (string) Arr::get($shippingMethod, 'title', '') : '',
            'shipping_carrier'          => $shippingMethod ? (string) Arr::get($shippingMethod, 'carrier', '') : '',
            'shipping_quote'            => static::$api::runShippingStep('shippingQuoteSnapshot', [$shippingMethod]),
            'shipping_discount'         => $shippingDiscount,
            'tax_total'                 => $taxTotal,
            'tax_behavior'              => $taxBehavior,
            'store_tax_behavior'        => $storeTaxBehavior,
            'exclusive_tax_total'       => $exclusiveTaxTotal,
            'fee_tax'                   => $feeTax,
            'fee_tax_lines'             => $feeTaxLines,
            'shipping_tax'              => $shippingTax,
            'payment_method'            => $paymentMethod,
            'applied_coupons'           => $cart->getDiscountLines(),
            'billing_address'           => Arr::get($orderData, 'billing_address', []),
            'shipping_address'          => Arr::get($orderData, 'shipping_address', []),
            'cart_hash'                 => $cart->cart_hash,
            'is_locked'                 => $isLockedCart,
            'manual_discount_total'     => $cartCheckoutHelper->getManualDiscountAmount(),
            'prorate_credit'            => (int) Arr::get($cart->checkout_data, 'prorate_credit.amount', 0),
            'upgrade_discount'          => (int) Arr::get($cart->checkout_data, 'upgrade_discount.amount', 0),
            'ip_address'                => AddressHelper::getIpAddress(),
            'note'                      => Arr::get($orderData, 'others.order_notes', ''),
            'tax_id'                    => sanitize_text_field(
                Arr::get($data, 'fct_billing_tax_id', '')
                    ?: Arr::get($cart->checkout_data, 'tax_data.vat_number', '')
            ),
            'fees'                      => $fees,
        ]);

        // With no posted method the order goes through the zero-payment method, so
        // it must be free. Also on a retry, where the saved items are already free.
        if (!Arr::get($orderData, 'others._fct_pay_method') && $checkoutProcessor->getOrderTotal() > 0) {
            static::refuseForCurrency($cart, new \WP_Error(
                'prices_changed',
                __('Some prices in your cart have changed. Please review your order and place it again.', 'fluent-cart')
            ), $data);
        }

        $createdOrder = $checkoutProcessor->createDraftOrder($prevOrder);
        if (is_wp_error($createdOrder)) {
            throw new CheckoutException($createdOrder->get_error_code(), [
                'status'  => 'failed',
                'message' => $createdOrder->get_error_message(),
                'data'    => $createdOrder->get_error_data()
            ], 423);
        }

        do_action('fluent_cart/order/after_items_calculated', [
            'order'      => $createdOrder,
            'cart'       => $cart,
            'cart_items' => $cartCheckoutHelper->getItems(),
        ]);

        CheckoutCustomFieldService::saveAnswers($createdOrder, $validatedData, $cart, $customFieldValues);

        // prepare other data if any module needs to add data to the order data
        do_action('fluent_cart/checkout/prepare_other_data', [
            'cart'           => $cart,
            'order'          => $createdOrder,
            'prev_order'     => $prevOrder,
            'request_data'   => $data,
            'validated_data' => $validatedData
        ]);

        return static::finalizeOrder($createdOrder, [
            'billing_address'  => Arr::get($orderData, 'billing_address', []),
            'shipping_address' => Arr::get($orderData, 'shipping_address', []),
            'items'            => $cartCheckoutHelper->getItems(),
            'from_checkout'    => true,
            'prev_order'       => $prevOrder
        ]);
    }

    /**
     * Set the postage the cart advertises.
     *
     * The tax pipeline reads the charge from here rather than from any local
     * amount, so this is how a shipping discount is made visible to it. Does not
     * persist — the caller decides, because during a tax recalculation the
     * recalculation saves the cart itself.
     *
     * @param Cart $cart
     * @param int $charge In cents.
     * @return void
     */
    private static function setCartShippingCharge(Cart $cart, $charge)
    {
        $checkoutData = $cart->checkout_data ?? [];
        Arr::set($checkoutData, 'shipping_data.shipping_charge', (int)$charge);
        $cart->checkout_data = $checkoutData;
    }

    /**
     * Record the method this order is paid with as both the cart's payment
     * method and the form's choice, so nothing that prices the order reads an
     * earlier click instead — the page saves the radio separately, and that
     * save can lag, name a method no longer offered, or be sent on its own.
     *
     * @param Cart $cart
     * @param string $paymentMethod
     * @return void
     */
    private static function setPaymentMethod(Cart $cart, $paymentMethod)
    {
        $checkoutData = $cart->checkout_data ?? [];
        $checkoutData['payment_method'] = $paymentMethod;
        Arr::set($checkoutData, 'form_data._fct_pay_method', $paymentMethod);
        $cart->checkout_data = $checkoutData;
    }

    /**
     * Record the submitted checkout fields as the cart's form, so nothing that
     * prices the order reads an earlier save instead. A field the form did not
     * send keeps its saved value.
     *
     * Country, state, city, postcode, the ship-elsewhere and business toggles
     * are left as saved: tax is worked out from them, and the page refreshes
     * the summary each time one of them is saved, so the saved values are the
     * ones the shopper saw the order priced for.
     *
     * @param Cart $cart
     * @param array $data
     * @return void
     */
    private static function setFormFields(Cart $cart, array $data)
    {
        $checkoutData = $cart->checkout_data ?? [];

        $fields = [
            'full_name', 'first_name', 'last_name', 'address_1', 'address_2',
            'phone', 'company_name', 'legal_registration_id'
        ];

        foreach ($fields as $field) {
            foreach (['billing_', 'shipping_'] as $prefix) {
                $value = Arr::get($data, $prefix . $field);
                if (is_scalar($value)) {
                    Arr::set($checkoutData, 'form_data.' . $prefix . $field, sanitize_text_field((string)$value));
                }
            }
        }

        $cart->checkout_data = $checkoutData;
    }

    private static function getOrCreateCustomer(CartCheckoutHelper $cartCheckoutHelper, $orderData)
    {
        $email = static::getCustomerEmail($orderData['billing_address']);
        Arr::set($orderData, 'billing_address.email', $email);
        $customer = static::getCheckoutCustomer($email);

        return static::$api::createCustomerWithAddress(
            $customer,
            $orderData,
            $orderData['billing_address'],
            $orderData['shipping_address']
        );
    }

    private static function prepareAddressData($data)
    {
        $shippingAddressId = Arr::get($data, 'shipping_address_id');
        $billingAddressId = Arr::get($data, 'billing_address_id');
        $orderId = Arr::get($data, 'order_id', null);

        $currentCustomer = is_user_logged_in() ? ApiCustomerResource::getCurrentCustomer() : null;

        // An email match assigns the order's customer but does not prove address ownership.
        if (!$currentCustomer) {
            unset($data['billing_address'], $data['shipping_address']);
        }

        $shipToDifferent = Arr::get($data, 'ship_to_different', 'no');

        $datKeys = ['country', 'address_1', 'address_2', 'city', 'state', 'postcode', 'phone', 'label', 'company_name', 'vat_number', 'legal_registration_id'];

        if ($billingAddressId) {
            $prevOrder = Order::query()->find($orderId);
            $prevBillingId = null;
            if ($prevOrder) {
                $prevBillingAddress = $prevOrder->billing_address;
                $prevBillingId = Arr::get($prevBillingAddress, 'id');
            }

            $billingAddress = null;
            if ($orderId && $prevBillingId == $billingAddressId) {
                $billingAddress = OrderAddress::query()
                    ->where('id', $billingAddressId)
                    ->where('type', 'billing')
                    ->first();
            }
            if (empty($billingAddress) && $currentCustomer) {
                $billingAddress = CustomerAddresses::query()
                    ->where('id', $billingAddressId)
                    ->where('type', 'billing')
                    ->where('customer_id', $currentCustomer->id)
                    ->first();
            }

            if ($billingAddress) {
                foreach ($datKeys as $key) {
                    $data['billing_' . $key] = $billingAddress->{$key} ?: Arr::get($data, 'billing_' . $key, '');
                }
            }
        }

        if (Arr::get($data, 'is_business', 'no') !== 'yes' && !CheckoutFieldsSchema::isB2BOnlyMode()) {
            $data['billing_company_name'] = '';
            $data['billing_legal_registration_id'] = '';
        }

        if ($shippingAddressId && $shipToDifferent === 'yes') {
            $prevShippingOrder = Order::query()->find($orderId);
            $prevShippingAddress = $prevShippingOrder ? $prevShippingOrder->shipping_address : null;
            $prevShippingId = Arr::get($prevShippingAddress, 'id', null);
            $shippingAddress = null;
            if ($orderId && $prevShippingId == $shippingAddressId) {
                $shippingAddress = OrderAddress::query()
                    ->where('id', $shippingAddressId)
                    ->where('type', 'shipping')
                    ->first();
            }
            if (empty($shippingAddress) && $currentCustomer) {
                $shippingAddress = CustomerAddresses::query()
                    ->where('id', $shippingAddressId)
                    ->where('type', 'shipping')
                    ->where('customer_id', $currentCustomer->id)
                    ->first();
            }

            if ($shippingAddress) {
                $formFullName = Arr::get($data, 'shipping_full_name', '');
                $data['shipping_full_name'] = $shippingAddress->name ?: $formFullName;
                foreach ($datKeys as $key) {
                    $data['shipping_' . $key] = $shippingAddress->{$key} ?: Arr::get($data, 'shipping_' . $key, '');
                }
            }
        } else if ($shipToDifferent !== 'yes') {
            // if not different shipping, copy billing to shipping
            foreach ($datKeys as $key) {
                $data['shipping_' . $key] = Arr::get($data, 'billing_' . $key, '');
            }
            $data['shipping_full_name'] = Arr::get($data, 'billing_full_name', '');
        }

        return $data;
    }

    private static function addLoggedUserData(array $data): array
    {
        if (is_user_logged_in()) {
            $checkoutHelper = CartCheckoutHelper::make();
            $data['billing_email'] = wp_get_current_user()->user_email;

            if (CheckoutFieldsSchema::isFullNameRequired()) {
                $userFullName = $checkoutHelper->getFullName();
                if (!empty($userFullName) && empty($data['billing_full_name'])) {
                    $data['billing_full_name'] = $userFullName;
                }
            } else {
                $firstName = $checkoutHelper->getFirstName();
                if (!empty($firstName) && empty($data['billing_first_name'])) {
                    $data['billing_first_name'] = $firstName;
                }

                $lastName = $checkoutHelper->getLastName();
                if (!empty($lastName) && empty($data['billing_last_name'])) {
                    $data['billing_last_name'] = $lastName;
                }

            }


        }
        return $data;
    }

    private static function finalizeOrder(Order $order, $args = [])
    {
        // Duplicate/concurrent submissions are already serialized by the cart-hash lock
        // at the top of placeOrder() — no per-order lock needed here.
        AddressHelper::insertOrderAddresses(
            $order->id,
            Arr::get($args, 'billing_address', []),
            Arr::get($args, 'shipping_address', [])
        );

        static::syncCustomerNames($order, $args);
        $cart = CartHelper::getCart();

        $utmData = UtmHelper::resolveUtmData(
            UtmHelper::getUtmDataOfRequest(),
            !empty($cart) ? $cart->utm_data : []
        );
        UtmHelper::addUtmToOrder($order->id, $utmData);

        $prevOrder = Arr::get($args, 'prev_order', null);

        (new OrderCreated($order, $prevOrder, $order->customer, $order->getLatestTransaction()))->dispatch();

        static::$api::updateStock($order);

        // we don't have to validate the payment method again, as it's already validated in placeOrder method
        $gateway = App::gateway($order->payment_method);

        if (!$gateway) {
            throw new CheckoutException('gateway_not_found', [
                'status'  => 'failed',
                'message' => __('Payment method not found!', 'fluent-cart'),
                'data'    => []
            ], 404);
        }

        $paymentInstance = new PaymentInstance($order);

        // Transition subscription from pending → intended before submitting to the gateway
        if ($paymentInstance->subscription && $paymentInstance->subscription->status === Status::SUBSCRIPTION_PENDING) {
            $paymentInstance->subscription->status = Status::SUBSCRIPTION_INTENDED;
            $paymentInstance->subscription->save();
        }

        \FluentCart\App\Modules\Subscriptions\Services\SubscriptionManagementMode::flagStoreConversion($paymentInstance);

        $data = $gateway->makePaymentFromPaymentInstance($paymentInstance);

        if (is_wp_error($data)) {
            // Server-observed create failure: mark the transaction FAILED so the next
            // resubmit is a RETRY (payment_attempt bump -> fresh idempotency seed) —
            // gateways cache error responses under the key, so keeping it pending would
            // replay the same error on every resubmit. Client-side declines stay pending
            // on purpose: there the same key resolving to the same gateway object IS the
            // retry path.
            if ($paymentInstance->transaction && $paymentInstance->transaction->status === Status::PAYMENT_PENDING) {
                $paymentInstance->transaction->update(['status' => Status::PAYMENT_FAILED]);
            }

            throw new CheckoutException($data->get_error_code(), [
                'status'  => 'failed',
                'message' => $data->get_error_message(),
                'data'    => $data->get_error_data()
            ], 422);
        }

        return $data;
    }

    /**
     * Serialize checkout submissions per cart with a MySQL named lock.
     *
     * Keyed on cart_hash (not order id) so concurrent FIRST submissions — no draft
     * order yet — contend on the same lock. placeOrder() releases it in `finally`.
     * The shutdown release stays as a safety net: a gateway that calls
     * wp_send_json() itself dies before `finally` runs, and persistent DB
     * connections don't drop the lock on request end.
     *
     * @return string The lock name.
     * @throws CheckoutException
     */
    private static function acquireCartLock($cartHash)
    {
        global $wpdb;

        // md5 keeps the name inside MySQL's 64-char lock-name limit regardless of
        // table-prefix length; the prefix scopes the lock per site on multisite.
        $lockName = 'fct_checkout_' . md5($wpdb->prefix . $cartHash);

        $lockAcquired = (string) $wpdb->get_var(
            $wpdb->prepare('SELECT GET_LOCK(%s, %d)', $lockName, 10)
        ) === '1';

        if (!$lockAcquired) {
            throw new CheckoutException('cart_locked', [
                'status'  => 'failed',
                'message' => __('This order is already being processed. Please wait a moment — do not refresh or resubmit.', 'fluent-cart'),
                'data'    => []
            ], 429);
        }

        register_shutdown_function(function () use ($lockName) {
            static::releaseCartLock($lockName);
        });

        return $lockName;
    }

    private static function releaseCartLock($lockName)
    {
        global $wpdb;
        $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lockName));
    }

    private static function emptyCart()
    {
        return new CheckoutException('cart_empty', [
            'status'  => 'failed',
            'message' => __('Cart is empty or already completed', 'fluent-cart'),
        ]);
    }

    private static function syncCustomerNames($order, $args)
    {
        $customer = $order->customer;

        if (empty($customer) || !is_user_logged_in() || (int) $customer->user_id !== get_current_user_id()
            || EmailVerificationService::isRequired(get_current_user_id())) {
            return;
        }

        $firstName = Arr::get($args, 'billing_address.first_name');
        $lastName = Arr::get($args, 'billing_address.last_name');

        $customer->update([
            'first_name' => $firstName,
            'last_name'  => $lastName,
        ]);

        // Keep profile updates tied to the buyer's stored account link too.
        if (is_user_logged_in() && (int) $customer->user_id === get_current_user_id()) {
            update_user_meta(get_current_user_id(), 'first_name', $firstName);
            update_user_meta(get_current_user_id(), 'last_name', $lastName);
        }
    }

    // The customer the order is placed under: the signed-in account's, else the email's record, reused without granting ownership.
    public static function getCheckoutCustomer($email)
    {
        $customer = is_user_logged_in() ? ApiCustomerResource::getCurrentCustomer() : null;
        if (!$customer && $email) {
            $customer = CustomerMergeState::unmapped(Customer::query())->where('email', $email)->orderBy('id')->first();
        }

        return $customer;
    }

    public static function getCustomerEmail($billingAddress)
    {
        return is_user_logged_in() ? wp_get_current_user()->user_email : $billingAddress['email'];
    }
}
