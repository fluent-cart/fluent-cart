<?php

namespace FluentCart\App\Http\Controllers;


use FluentCart\Api\Resource\CustomerResource;
use FluentCart\Api\Resource\OrderResource;
use FluentCart\Api\StoreSettings;
use FluentCart\App\Events\Order\OrderCreated;
use FluentCart\App\Events\Order\OrderDeleting;
use FluentCart\App\Events\Order\OrderDeleted;
use FluentCart\App\Events\Order\OrderPaid;
use FluentCart\App\Events\Order\RenewalOrderDeleted;
use FluentCart\App\Helpers\CartHelper;
use FluentCart\App\Helpers\OrderItemHelper;
use FluentCart\App\Helpers\Status;
use FluentCart\App\Helpers\StatusHelper;
use FluentCart\App\Http\Requests\CustomerRequest;
use FluentCart\App\Http\Requests\OrderPriceRequest;
use FluentCart\App\Http\Requests\OrderRequest;
use FluentCart\App\Models\Customer;
use FluentCart\App\Models\CustomerAddresses;
use FluentCart\App\Models\CustomerMeta;
use FluentCart\App\Models\Order;
use FluentCart\App\Models\OrderAddress;
use FluentCart\App\Models\OrderItem;
use FluentCart\App\Models\OrderMeta;
use FluentCart\App\Models\OrderOperation;
use FluentCart\App\Models\OrderTaxRate;
use FluentCart\App\Models\OrderTransaction;
use FluentCart\App\Models\ProductVariation;
use FluentCart\App\Models\Shipment;
use FluentCart\App\Models\ShippingMethod;
use FluentCart\App\Models\Activity;
use FluentCart\App\Models\AppliedCoupon;
use FluentCart\App\Models\Cart;
use FluentCart\App\Models\LabelRelationship;
use FluentCart\App\Models\OrderDownloadPermission;
use FluentCart\App\Models\Subscription;
use FluentCart\App\Models\SubscriptionMeta;
use FluentCart\App\Helpers\Helper;
use FluentCart\App\Modules\MultiCurrency\Services\MultiCurrencyAdmin;
use FluentCart\App\Modules\PaymentMethods\Core\GatewayManager;
use FluentCart\App\Services\AdminOrderPricing;
use FluentCart\App\Services\Email\EmailNotificationMailer;
use FluentCart\App\Services\OrderService;
use FluentCart\App\Services\CustomerIdentity\EmailVerificationService;
use FluentCart\App\Services\Filter\OrderFilter;
use FluentCart\App\Services\Payments\PaymentHelper;
use FluentCart\App\Services\Reminders\ReminderService;
use FluentCart\App\Services\Payments\Refund;
use FluentCart\App\Services\Payments\RefundPlanner;
use FluentCart\App\Services\URL;
use FluentCart\Framework\Http\Request\Request;
use FluentCart\Framework\Support\Arr;
use FluentCart\Framework\Support\Collection;
use FluentCart\Framework\Validator\ValidationException;
use FluentCartPro\App\Hooks\Handlers\OrderActionsHandler;

class OrderController extends Controller
{
    protected function getTestOrdersQuery()
    {
        return Order::query()
            ->where('mode', Status::ORDER_MODE_TEST);
    }

    public function index(Request $request): \WP_REST_Response
    {
        $orders = OrderFilter::fromRequest($request)->paginate();

        $orders = apply_filters('fluent_cart/orders_list', $orders);

        return $this->sendSuccess(
            [
                'orders' => $orders,
            ]
        );
    }

    /**
     * @throws \Exception
     */
    public function store(OrderRequest $request)
    {
        $data = $request->getSafe($request->sanitize());
        $type = 'payment';
        $orderItems = Arr::get($data, 'order_items', []);

        $variationPaymentTypes = static::getVariationPaymentTypes($orderItems);

        foreach ($orderItems as $item) {
            $paymentTypeError = static::getPaymentTypeConflict($item, $variationPaymentTypes);
            if ($paymentTypeError) {
                return $this->sendError([
                    'message' => $paymentTypeError
                ], 400);
            }
        }

        $hasSubscription = static::hasSubscription($orderItems);
        if ($hasSubscription) {
            $type = 'subscription';
            // right now we don't support subscription with manual order
            $isSubscriptionAllowedInManualOrder = apply_filters('fluent_cart/order/is_subscription_allowed_in_manual_order', true, [
                'order_items' => $orderItems
            ]);

            if (!$isSubscriptionAllowedInManualOrder) {
                return $this->sendError([
                    'message' => __('Subscription order with Manual Order is not supported yet!', 'fluent-cart')
                ], 400);
            }

        }


        $data['type'] = apply_filters('fluent_cart/order/type', $type, []);
        $order = OrderResource::updatedPlaceOrder($data);


        if (is_wp_error($order)) {
            return $order;
        }

        // isCreated is an orderHelper instance
        (new OrderCreated($order, null, $order->customer))->dispatch();

        return $this->response->sendSuccess([
            'message'  => __('Order created successfully!', 'fluent-cart'),
            'order_id' => $order->id,
            'uuid'     => $order->uuid
        ]);
    }

    public function price(OrderPriceRequest $request)
    {
        $data = $request->getSafe($request->sanitize());
        $customer = Customer::query()->find((int) Arr::get($data, 'customer_id', 0));

        try {
            $pricing = AdminOrderPricing::price($data, $customer ? $customer->email : '');
        } catch (\InvalidArgumentException $e) {
            return $this->sendError(['message' => $e->getMessage()], 422);
        }

        if (is_wp_error($pricing)) {
            return $pricing;
        }

        return $this->sendSuccess([
            'currency'              => $pricing['quote']['currency'],
            'quote_revision'        => $pricing['quote_revision'],
            'order_items'           => array_values($pricing['items']),
            'applied_coupons'       => $pricing['applied_coupons'],
            'shipping_total'        => $pricing['shipping_total'],
            'shipping'              => $pricing['shipping'],
            'subtotal'              => $pricing['subtotal'],
            'coupon_discount_total' => $pricing['coupon_discount_total'],
            'manual_discount_total' => $pricing['manual_discount_total'],
            'total_amount'          => $pricing['total'],
        ]);
    }

    public static function hasSubscription($orderItems): bool
    {
        foreach ($orderItems as $item) {
            if (Arr::get($item, 'payment_type') == 'subscription' || Arr::get($item, 'other_info.payment_type') == 'subscription') {
                return true;
            }
        }

        return false;
    }

    /**
     * The variation row decides the line's payment type, so every label the payload
     * carries has to agree with it. A recurring line must additionally be labelled in
     * other_info: that is the only copy AdminOrderProcessor reads, and the interval and
     * installment count travel beside it.
     *
     * @return string empty when the line is consistent, else the rejection message
     */
    protected static function getPaymentTypeConflict($item, $variationPaymentTypes): string
    {
        $variationId = (int)Arr::get($item, 'object_id', 0);

        if (!isset($variationPaymentTypes[$variationId])) {
            return '';
        }

        $isSubscriptionVariation = $variationPaymentTypes[$variationId] === 'subscription';

        foreach (['payment_type', 'other_info.payment_type'] as $labelKey) {
            $label = Arr::get($item, $labelKey);
            if (is_null($label) || $label === '') {
                continue;
            }

            if (($label === 'subscription') !== $isSubscriptionVariation) {
                return $isSubscriptionVariation
                    ? __('Subscription product cannot be placed as a one time item.', 'fluent-cart')
                    : __('One time product cannot be placed as a subscription item.', 'fluent-cart');
            }

            if (!$isSubscriptionVariation && $label !== 'onetime') {
                return __('One time product cannot be placed as a fee item.', 'fluent-cart');
            }
        }

        if ($isSubscriptionVariation && Arr::get($item, 'other_info.payment_type') !== 'subscription') {
            return __('Subscription product must be placed as a subscription item.', 'fluent-cart');
        }

        return '';
    }

    /**
     * @return array variation id => stored payment_type, for the lines that resolve
     */
    protected static function getVariationPaymentTypes($orderItems): array
    {
        $variationIds = [];
        foreach ($orderItems as $item) {
            $variationId = (int)Arr::get($item, 'object_id', 0);
            if ($variationId > 0) {
                $variationIds[$variationId] = $variationId;
            }
        }

        if (!$variationIds) {
            return [];
        }

        $variations = ProductVariation::query()
            ->whereIn('id', $variationIds)
            ->get(['id', 'payment_type']);

        $paymentTypes = [];
        foreach ($variations as $variation) {
            $paymentTypes[(int)$variation->id] = $variation->payment_type;
        }

        return $paymentTypes;
    }

    public function updateOrder(OrderRequest $request, $order_id)
    {
        $order = Order::query()->find($order_id);

        if ($order->isSubscription()) {
            return $this->sendError([
                'message' => __('Subscription Order cannot be edited.', 'fluent-cart')
            ], 400);
        }


        $requestData = array_intersect_key(
            $request->getSafe($request->sanitize()),
            $request->all()
        );

        $totalPaid = Arr::get($request->all(), 'total_paid');
        $updatedTotal = Arr::get($requestData, 'total_amount');

        if ($totalPaid > 0 && floatval($updatedTotal > $totalPaid)
            && isset($requestData['payment_status'])
            && $requestData['payment_status'] !== Status::PAYMENT_PARTIALLY_REFUNDED
        ) {
            $requestData['payment_status'] = Status::PAYMENT_PARTIALLY_PAID;
        }

        $status = Arr::get($requestData, 'status');
        if ($status == Status::ORDER_COMPLETED) {
            return $this->sendError([
                'message' => esc_html__('Completed status can not be updated', 'fluent-cart')
            ], 400);
        }

        // if new shipping total is already adjusted in total amount, then no need to adjust again, right now not adjusted before
        // ToDo: adjust changed shipping total in total amount prior to this
        $shippingTotal = Arr::get($requestData, 'shipping_total', 0);
        $oldShippingTotal = Arr::get($order, 'shipping_total', 0);
        if (array_key_exists('shipping_total', $requestData) && $shippingTotal != $oldShippingTotal) {
            $diff = $shippingTotal - $oldShippingTotal;
            if ($diff < 0) {
                $requestData['total_amount'] = $updatedTotal - abs($diff);
            } else {
                $requestData['total_amount'] = $updatedTotal + $diff;
            }
        }

        $data = [
            'orderData'         => $requestData,
            'deletedItems'      => Arr::get($requestData, 'deletedItems', []),
            'discount'          => Arr::get($requestData, 'discount', ''),
            'shipping'          => Arr::get($requestData, 'shipping', ''),
            'couponCalculation' => Arr::get($requestData, 'couponCalculation', []),
        ];

        $isUpdated = OrderResource::update($data, $order->id);

        if (is_wp_error($isUpdated)) {
            return $isUpdated;
        }

        return $this->response->sendSuccess($isUpdated);
    }

    public function updateOrderAddressId(Request $request, $order_id)
    {
        $order = Order::query()->find($order_id);


        if (!$order) {
            return $this->sendError([
                'message' => __('Order not found', 'fluent-cart')
            ], 404);
        }
        $data = OrderResource::updateOrderAddressId($request->only([
            'address_id',
            'address_type'
        ]), $order);

        if (is_wp_error($data)) {
            return $this->sendError($data->get_error_message());
        }

        // Changing the order address recalculates tax server-side
        // (OrderResource::updateOrderAddressId → reapplyTaxAfterUpdate). Return the
        // refreshed order with the tax appends so the admin UI can update the tax
        // summary, totals and payment status without a full page reload.
        $freshOrder = Order::query()->where('id', $order_id)
            ->addAppends([
                'business_info',
                'customer_tax_number',
                'is_b2b_order',
                'display_tax_lines',
                'display_shipping_tax_lines',
                'is_reverse_charge_tax_order',
                'tax_summary',
            ])
            ->first();

        return $this->sendSuccess([
            'message' => __('Address updated successfully', 'fluent-cart'),
            'order'   => $freshOrder,
        ]);
    }

    public function resendReceipt(Request $request, Order $order)
    {
        $result = (new EmailNotificationMailer())->resendOrderReceipt($order);

        if (is_wp_error($result)) {
            return $this->sendError([
                'message' => $result->get_error_message()
            ], 422);
        }

        return $this->sendSuccess([
            'message' => __('Receipt sent to the customer.', 'fluent-cart')
        ]);
    }

    public function generateMissingLicenses(Request $request, Order $order)
    {
        if (!$order) {
            return $this->sendError([
                'message' => __('Order not found', 'fluent-cart')
            ], 404);
        }

        if (!static::issuesLicenses($order->type, $order->payment_status)) {
            return $this->sendError([
                'message' => __('Licenses are issued only on a paid first order, not on a renewal or an unpaid or refunded order.', 'fluent-cart')
            ], 422);
        }

        // Licenses come from order lines, so a bundle that lost its child lines gets them back first.
        $restoredCount = OrderService::restoreMissingBundleChildItems($order);

        // The handler checks each variation; comparing totals here would hide a gap behind a duplicate.
        $generatedLicenseCount = $order->licenses()->count();
        do_action('fluent_cart/order/generateMissingLicenses', ['order' => $order]);
        $createdCount = $order->licenses()->count() - $generatedLicenseCount;

        if ($createdCount > 0) {
            return $this->sendSuccess([
                'message' => sprintf(
                    /* translators: %d: number of licenses */
                    _n('%d license generated.', '%d licenses generated.', $createdCount, 'fluent-cart'),
                    $createdCount
                )
            ]);
        }

        $expectedLicenseCount = apply_filters('fluent_cart/order/expected_license_count', 0, [
            'order_items' => $order->order_items
        ]);

        if ($generatedLicenseCount < $expectedLicenseCount) {
            return $this->sendError([
                'message' => __('No license was generated. Check the license settings of the products in this order.', 'fluent-cart')
            ], 422);
        }

        if ($restoredCount) {
            return $this->sendSuccess([
                'message' => sprintf(
                    /* translators: %d: number of order lines */
                    _n('%d missing bundle item was restored. No license was missing.', '%d missing bundle items were restored. No license was missing.', $restoredCount, 'fluent-cart'),
                    $restoredCount
                )
            ]);
        }

        return $this->sendSuccess([
            'message' => __('All licenses are in place. No action is needed.', 'fluent-cart')
        ]);
    }

    /**
     * Only paid first payments and subscription sign-ups carry licenses; renewals extend the original ones.
     */
    private static function issuesLicenses($orderType, $paymentStatus): bool
    {
        return in_array($orderType, [Status::ORDER_TYPE_PAYMENT, Status::ORDER_TYPE_SUBSCRIPTION], true)
            && in_array($paymentStatus, Status::getOrderPaymentSuccessStatuses(), true);
    }

    /**
     * Refund against an order transaction.
     *
     * `refund_info.amount` is in CENTS, matching every money value in a read response and
     * the stored column. So {"amount": 2500} refunds $25.00. RefundPlanner::plan() rejects a fraction of
     * the currency's smallest unit with 422; it does not scale. See dev-docs/PRICING-AND-TAX.md §6.
     *
     * @throws ValidationException
     */
    public function refundOrder(Request $request, $orderId)
    {
        $order = Order::query()->findOrFail($orderId);

        if (!$order->canBeRefunded()) {
            return $this->sendError([
                'message' => __('Order can not be refunded.', 'fluent-cart')
            ], 400);
        }

        $response = Refund::withOrderRefundLock($order->id, 0, function () use ($request, $order) {
            return $this->refundOrderUnderLock($request, $order);
        });

        return is_wp_error($response) ? $this->refundInProgressError() : $response;
    }

    private function refundOrderUnderLock(Request $request, Order $order)
    {
        $plan = RefundPlanner::plan($order, $request->get('refund_info', []), $request->get('refunded_items', []));
        if (is_wp_error($plan)) {
            // Sent raw so the client keys messages by field.
            $errorData = $plan->get_error_data();
            if ($plan->get_error_code() === 'validation_failed' && is_array($errorData)) {
                return $this->sendError($errorData, 422);
            }
            return $this->sendError(['message' => $plan->get_error_message()], 422);
        }

        $refundInfo = $plan['refund_info'];
        $transaction = OrderTransaction::query()->where('order_id', $order->id)->findOrFail($refundInfo['transaction_id']);

        $result = (new Refund())->processRefund($transaction, $plan['refund_amount'], $refundInfo, $plan['refund_intent']);

        if (is_wp_error($result)) {
            $errorData = $result->get_error_data();
            if (is_array($errorData) && !empty($errorData['can_force_local'])) {
                return $this->sendError(array_merge($errorData, [
                    'code'    => $result->get_error_code(),
                    /* translators: %1$s: payment gateway name */
                    'message' => sprintf(__('Refund failed on %1$s.', 'fluent-cart'), $errorData['gateway']),
                    'impact'  => RefundPlanner::previewForcedLocalRefund($order, $plan),
                ]), 422);
            }

            return $this->sendError([
                'message' => $result->get_error_message()
            ]);
        }

        $refundRoute = Arr::get($result, 'refund_route');
        $gatewayName = PaymentHelper::getMethodAdminTitle($transaction->payment_method);

        $responseData = [
            'fluent_cart_refund' => [
                'status'  => 'success',
                'message' => __('Refund processed on FluentCart.', 'fluent-cart')
            ],
        ];

        if (!empty($result['needs_resync'])) {
            $responseData['local_sync'] = [
                'status'  => 'warning',
                'message' => __('Refund completed, but updating item and shipping records failed. Please re-check the order.', 'fluent-cart')
            ];
        }

        if (Arr::get($result, 'manual_refund.status') === 'yes') {
            $message = __('Refund processed manually.', 'fluent-cart');
            $source  = Arr::get($result, 'manual_refund.source');
            if ($source) {
                /* translators: %1$s: refund source identifier */
                $message = sprintf(__('Refund processed manually. source: %1$s', 'fluent-cart'), $source);
            }
            $responseData['gateway_refund'] = [
                'status'  => 'success',
                'message' => $message
            ];
        } elseif ($refundRoute === Refund::ROUTE_FORCED_LOCAL) {
            $responseData['gateway_refund'] = [
                'status'  => 'warning',
                /* translators: %1$s: payment gateway name */
                'message' => sprintf(__('Recorded locally only. No money was returned through %1$s.', 'fluent-cart'), $gatewayName)
            ];
        } elseif ($refundRoute === Refund::ROUTE_LOCAL) {
            $responseData['gateway_refund'] = [
                'status'  => 'success',
                /* translators: %1$s: payment gateway name */
                'message' => sprintf(__('Refund recorded on FluentCart. Return the money through %1$s yourself.', 'fluent-cart'), $gatewayName)
            ];
        } else {
            $responseData['gateway_refund'] = [
                'status'  => 'success',
                /* translators: %1$s: payment gateway name */
                'message' => sprintf(__('Refund processed on %1$s', 'fluent-cart'), $gatewayName)
            ];
        }

        $cancelSubscription = Arr::get($refundInfo, 'cancelSubscription') == 'true';

        if ($cancelSubscription && $refundRoute !== Refund::ROUTE_FORCED_LOCAL && $transaction->subscription_id && $transaction->subscription) {
            $vendorSubscriptionCancelled = $transaction->subscription->cancelRemoteSubscription([
                'reason'         => 'refunded',
                'effective_from' => 'immediately'
            ]);
            if (is_wp_error($vendorSubscriptionCancelled)) {
                $responseData['subscription_cancel']['status']  = 'failed';
                $responseData['subscription_cancel']['message'] = $vendorSubscriptionCancelled->get_error_message();
            } else {
                $vendorResult = $vendorSubscriptionCancelled['vendor_result'];
                $responseData['subscription_cancel']['status']  = is_wp_error($vendorResult) ? 'failed' : 'success';
                $responseData['subscription_cancel']['message'] = is_wp_error($vendorResult)
                    ? $vendorResult->get_error_message()
                    : __('Subscription cancelled successfully', 'fluent-cart');
            }
        }

        return $this->sendSuccess($responseData);
    }

    private function refundInProgressError()
    {
        return $this->sendError([
            'message' => __('Another refund is currently being processed for this order. Please try again in a moment.', 'fluent-cart')
        ], 409);
    }

    /**
     * Finish a refund row saved without its item and shipping writes. Never calls the gateway.
     */
    public function resyncRefund(Request $request, $orderId, $transactionId)
    {
        /** @var Order $order */
        $order = Order::query()->findOrFail($orderId);

        $refundTxn = OrderTransaction::query()
            ->where('order_id', $orderId)
            ->where('transaction_type', Status::TRANSACTION_TYPE_REFUND)
            ->findOrFail($transactionId);

        $result = Refund::resync($order, $refundTxn);
        if (is_wp_error($result)) {
            if ($result->get_error_code() === 'refund_lock_timeout') {
                return $this->refundInProgressError();
            }

            return $this->sendError([
                'message' => $result->get_error_message()
            ], (int) Arr::get((array) $result->get_error_data(), 'status', 500));
        }

        return $this->sendSuccess([
            'message' => __('Refund re-synced successfully.', 'fluent-cart')
        ]);
    }


    public function createAndChangeCustomer(CustomerRequest $request, $order_id)
    {

        $data = $request->getSafe($request->sanitize());
        $isCreated = CustomerResource::create($data);

        if (is_wp_error($isCreated)) {
            return $this->sendError(
                [
                    'message' => __('Failed to attach customer', 'fluent-cart')
                ]
            );
        }

        $customerId = Arr::get($isCreated, 'data.id');

        $isChanged = $this->updateOrderCustomer($customerId, $order_id);
        if (is_wp_error($isChanged)) {
            return $this->sendError(
                [
                    'message' => $isChanged->get_error_message()
                ]
            );
        }
        return $this->sendSuccess($isChanged);

    }

    public function changeCustomer(Request $request, $order_id)
    {
        $customerId = $request->get('customer_id');
        $customerId = sanitize_text_field($customerId);

        if (!$customerId) {
            return $this->sendError([
                'message' => __('Customer id is required', 'fluent-cart')
            ], 423);
        }

        $isChanged = $this->updateOrderCustomer($customerId, $order_id);
        if (is_wp_error($isChanged)) {
            return $this->sendError(
                [
                    'message' => $isChanged->get_error_message()
                ]
            );
        }
        return $this->sendSuccess($isChanged);

    }

    private function updateOrderCustomer($customerId, $orderId)
    {

        /**
         *  1. Check if it's a different customer
         *  2. Update main order.customer_id
         *  3. update subscription.customer_id
         *  4. update license.customer_id
         *
         *
         *  // critical thinking
         *  5. If it's a renewal then change the parent order's data as well it's all child resources
         *  6. Recount Customer's stat (New as well as the old one!)
         */

        $order = Order::query()->findOrFail($orderId);

        if ($order->customer_id == $customerId) {
            return [
                'message' => __('Customer is already attached to this order', 'fluent-cart')
            ];
        }
        $newCustomer = Customer::query()->findOrFail($customerId);
        $oldCustomerId = $order->customer_id;

        CustomerAddresses::query()->where('customer_id', $oldCustomerId)->update(['customer_id' => $customerId]);
        CustomerMeta::query()->where('customer_id', $oldCustomerId)->update(['customer_id' => $customerId]);

        $connectedOrderIds = [$order->id];
        if ($order->parent_id && $order->type == 'renewal') {
            $connectedOrderIds[] = $order->parent_id;
            $parentOrderIdsOrders = Order::query()->where('parent_id', $order->parent_id)->get()->pluck('id')->toArray();
            $connectedOrderIds = array_merge($parentOrderIdsOrders, $connectedOrderIds);

        } else if ($order->type == 'subscription') {
            $childOrderIds = Order::query()->where('parent_id', $order->id)->pluck('id')->toArray();
            $connectedOrderIds = array_merge($childOrderIds, $connectedOrderIds);
        }
        Order::query()->whereIn('id', $connectedOrderIds)->update(['customer_id' => $customerId]);
        Subscription::query()->whereIn('parent_order_id', $connectedOrderIds)->update(['customer_id' => $customerId]);

        $newCustomer->recountStat();
        $oldCustomer = Customer::query()->find($oldCustomerId);
        if (!empty($oldCustomer)) {
            $oldCustomer->recountStat();
        }

        do_action('fluent_cart/order_customer_changed', [
            'order'               => $order,
            'old_customer'        => $oldCustomer,
            'new_customer'        => $newCustomer,
            'connected_order_ids' => $connectedOrderIds
        ]);

        fluent_cart_success_log(
            __('Customer changed', 'fluent-cart'),
            sprintf(
                /* translators: 1: old customer name, 2: new customer name */
                __('Customer changed from %1$s to %2$s', 'fluent-cart'), $oldCustomer->full_name, $newCustomer->full_name),
            [
                'module_name' => 'order',
                'module_id'   => $orderId,
                'log_type'    => 'activity'
            ]);

        return [
            'message' => __('Customer changed successfully', 'fluent-cart')
        ];
    }

    public function deleteOrder(Request $request, $order_id)
    {

        $order = Order::query()->find($order_id);

        if (empty($order)) {
            return $this->sendError([
                'message' => __('Order not found', 'fluent-cart'),
                'data'    => [
                    'order_id' => $order_id,
                    'status'   => 'error'
                ],
                'errors'  => []
            ], 404);
        }

        $order_id = $order->id; // Get the single order ID
        // Find the order with additional details

        $canBeDeleted = $order->canBeDeleted();
        if (is_wp_error($canBeDeleted)) {

            return $this->sendError([
                'message' => $canBeDeleted->get_error_message(),
                'data'    => [
                    'order_id'   => $order_id,
                    'invoice_no' => $order->invoice_no,
                    'status'     => 'error',
                    'reason'     => $canBeDeleted->get_error_code()
                ],
                'errors'  => [
                    $canBeDeleted->get_error_message()
                ]
            ], 400);
        }


        $DB = \FluentCart\App\App::db();
        $connectedOrderIds = [$order->id];
        $isTestMode = $order->mode === Status::ORDER_MODE_TEST;

        if ($order->type === 'subscription') {
            $childOrderIds = Order::query()->where('parent_id', $order->id)->pluck('id')->toArray();
            $connectedOrderIds = array_merge($childOrderIds, $connectedOrderIds);
        }

        try {
            $DB->beginTransaction();

            if ($order->type === 'subscription') {
                $subscriptionIds = Subscription::query()->whereIn('parent_order_id', $connectedOrderIds)->pluck('id')->toArray();
                if ($subscriptionIds) {
                    SubscriptionMeta::query()->whereIn('subscription_id', $subscriptionIds)->delete();
                }

                Subscription::query()->whereIn('parent_order_id', $connectedOrderIds)->delete();
            }

            // Dispatch inside transaction so stock restore is atomic with deletion.
            // Must run before deleteOrderRelatedData() which removes stock_movement meta and order items.
            $deletingEvent = new OrderDeleting($order, $connectedOrderIds, $isTestMode, $order->type);
            $deletingEvent->dispatch();

            // Pre-load relations before cleanup so the delete events have address data
            $order->load(['customer', 'shipping_address', 'billing_address']);

            $this->deleteOrderRelatedData($connectedOrderIds, $isTestMode);
            $DB->commit();
        } catch (\Exception $e) {
            $DB->rollBack();
            return $this->sendError([
                'message' => __('Failed to delete order', 'fluent-cart'),
            ], 400);
        }

        // OrderDeleting restocks with a batch write, which fires no stock event of its own
        if ($deletingEvent->restockedProductIds) {
            (new \FluentCart\App\Events\StockChanged($deletingEvent->restockedProductIds))->dispatch();
        }

        if ($order->type === 'renewal') {
            (new RenewalOrderDeleted($order))->dispatch();
        } else {
            (new OrderDeleted($order, $connectedOrderIds))->dispatch();
        }

        return $this->sendSuccess([
            'message' => sprintf(
                /* translators: %s is the order/invoice number */
                __('Order %s deleted successfully', 'fluent-cart'), $order_id),
            'data'    => [
                'order_id'   => $order_id,
                'invoice_no' => $order->invoice_no,
                'status'     => 'success'
            ],
            'errors'  => []
        ]);

    }

    /**
     * Delete order related data (transactions, items, meta, addresses, orders)
     */
    private function deleteOrderRelatedData(array $orderIds, bool $isTestMode = false): void
    {
        OrderTransaction::query()->whereIn('order_id', $orderIds)->delete();
        OrderAddress::query()->whereIn('order_id', $orderIds)->delete();
        OrderItem::query()->whereIn('order_id', $orderIds)->delete();
        OrderMeta::query()->whereIn('order_id', $orderIds)->delete();
        OrderTaxRate::query()->whereIn('order_id', $orderIds)->delete();
        OrderOperation::query()->whereIn('order_id', $orderIds)->delete();
        Shipment::query()->whereIn('order_id', $orderIds)->delete();
        AppliedCoupon::query()->whereIn('order_id', $orderIds)->delete();
        Cart::query()->whereIn('order_id', $orderIds)->delete();
        OrderDownloadPermission::query()->whereIn('order_id', $orderIds)->delete();
        LabelRelationship::query()->where('labelable_type', Order::class)
            ->whereIn('labelable_id', $orderIds)->delete();

        if ($isTestMode) {
            Activity::query()->where('module_type', Order::class)
                ->whereIn('module_id', $orderIds)->delete();
        }

        Order::query()->whereIn('id', $orderIds)->delete();
    }


    public function getDetails($orderId)
    {
        $data = OrderResource::view($orderId);

        if (is_wp_error($data) || empty($data['order'])) {
            return $this->entityNotFoundError(
                __('Order not found', 'fluent-cart'),
                __('Back to orders', 'fluent-cart'),
                '/orders'
            );
        }

        $data['order'] = apply_filters('fluent_cart/order/view', $data['order'], []);

        // Offers "Generate missing licenses" when any line earns a license; the action itself
        // finds what is missing. A bundle's lost child lines count, so it can restore them.
        $orderItems = Arr::get($data, 'order.order_items', []);
        $data['order']['has_licensed_items'] = false;
        if (static::issuesLicenses(Arr::get($data, 'order.type'), Arr::get($data, 'order.payment_status')) && has_filter('fluent_cart/order/expected_license_count')) {
            foreach (OrderService::missingBundleChildItems((int) $orderId, $orderItems) as $rows) {
                $orderItems = array_merge($orderItems, $rows);
            }

            $data['order']['has_licensed_items'] = apply_filters('fluent_cart/order/expected_license_count', 0, [
                'order_items' => $orderItems
            ]) > 0;
        }

        $data['order']['order_operation'] = OrderOperation::query()->where('order_id', $orderId)
            ->first();

        $url = URL::appendQueryParams(
            (new StoreSettings())->getReceiptPage(),
            [
                'order_hash' => Arr::get($data, 'order.uuid')
            ]
        );

        if (empty($data['order']['receipt_url'])) {
            $data['order']['receipt_url'] = $url;
        }
        $taxNumber = Arr::get($data, 'order.customer_tax_number', '');
        if (!empty($taxNumber)) {
            $data['tax_id'] = $taxNumber;
        }
        unset($data['order']['customer_tax_number']);

        $data['can_send_payment_reminder'] = (new ReminderService())->canSendPaymentReminder($data['order']);

        if (is_array($data['order']) && !empty($data['order']['customer'])) {
            $data['order']['customer']['unverified_email'] = EmailVerificationService::unverifiedEmail(
                Arr::get($data, 'order.customer.user_id')
            );
        }

        return $data;
    }

    public function getTransactionDetails($orderId, $transactionId)
    {
        $orderId = (int)$orderId;
        $transactionId = (int)$transactionId;

        $belongsToOrder = OrderTransaction::query()
            ->where('id', $transactionId)
            ->where('order_id', $orderId)
            ->exists();

        if (!$belongsToOrder) {
            return $this->entityNotFoundError(
                __('Transaction not found', 'fluent-cart'),
                __('Back to orders', 'fluent-cart'),
                '/orders'
            );
        }

        $data = $this->getDetails($orderId);

        if (!is_array($data) || empty($data['order'])) {
            return $data;
        }

        // The path names one transaction, so the sibling rows on the same order
        // are not part of this response.
        $data['order']['transactions'] = array_values(array_filter(
            (array)Arr::get($data, 'order.transactions', []),
            function ($transaction) use ($transactionId) {
                return (int)Arr::get($transaction, 'id') === $transactionId;
            }
        ));

        return $data;
    }

    public function createCustom(Request $request, OrderItemHelper $orderItemHelper, Order $order)
    {
        try {
            $orderItem = $orderItemHelper->processCustom(
                $request->product,
                $order->id
            );

            return $this->sendSuccess([
                'message'    => __('Custom item has been added to the order!', 'fluent-cart'),
                'order_item' => $orderItem
            ]);

        } catch (\Exception $e) {
            return $this->sendError([
                'message' => $e->getMessage()
            ], 423);
        }

    }

    //    public function calculate(Request $request, OrderHelper $orderHelper)
//    {
//        return $orderHelper->calculate($request->order);
//    }

    public function updateStatuses(Request $request, Order $order)
    {

        $data = [
            'order'        => $order,
            'statuses'     => $request->get('statuses', []),
            'manage_stock' => $request->get('manage_stock'),
            'action'       => $request->get('action')
        ];
        $isUpdated = OrderResource::updateStatuses($data);

        if (is_wp_error($isUpdated)) {
            return $isUpdated;
        }
        return $this->response->sendSuccess($isUpdated);
    }

    public function updateOrderAddress(Request $request, $orderId, $addressId)
    {

        $data = $request->all();

        $isUpdated = OrderResource::updateOrderAddress($data);

        if (is_wp_error($isUpdated)) {
            return $isUpdated;
        }
        return $this->response->sendSuccess($isUpdated);
    }


    public function markAsPaid(Request $request, Order $order)
    {
        $markPaidAs = sanitize_text_field($request->get('mark_paid_as', ''));
        $paymentMethod = sanitize_text_field($request->payment_method);
        $vendorChargeId = sanitize_text_field($request->vendor_charge_id);
        $paymentNote = sanitize_textarea_field($request->get('mark_paid_note', ''));

        // An open gateway charge (a PayPay intent waiting on Stripe) is either confirmed
        // in place or paid separately on purpose, so the late gateway success never doubles it.
        $openCharges = OrderTransaction::query()
            ->where('order_id', $order->id)
            ->where('transaction_type', Status::TRANSACTION_TYPE_CHARGE)
            ->whereIn('status', [Status::TRANSACTION_PENDING, Status::TRANSACTION_FAILED])
            ->whereNotNull('vendor_charge_id')
            ->where('vendor_charge_id', '!=', '')
            ->orderBy('id', 'asc')
            ->get();

        if ($openCharges->count() && !in_array($markPaidAs, ['confirm', 'separate'], true)) {
            return $this->sendError([
                'message' => __('Choose whether to confirm the open payment or record a separate one.', 'fluent-cart')
            ], 422);
        }

        $confirmCharge = null;
        $verification = 'not_checked';
        $gatewayMessage = '';
        if ($markPaidAs === 'confirm') {
            $transactionId = (int) $request->get('transaction_id', 0);
            if (!$transactionId && $openCharges->count() > 1) {
                return $this->sendError([
                    'message' => __('Select the open payment to confirm.', 'fluent-cart')
                ], 422);
            }

            $confirmCharge = $openCharges->first(function ($charge) use ($transactionId) {
                return !$transactionId || (int) $charge->id === $transactionId;
            });

            if (!$confirmCharge) {
                return $this->sendError([
                    'message' => __('This payment is no longer open. Reload the order.', 'fluent-cart')
                ], 422);
            }

            // The gateway's late success skips renewal and activation work on an already-succeeded row.
            if ($confirmCharge->subscription_id) {
                return $this->sendError([
                    'message' => __('A subscription payment cannot be confirmed here. Record a separate payment instead.', 'fluent-cart')
                ], 422);
            }

            // A gateway success on the sync below would move a canceled order to processing.
            if ($order->status === Status::ORDER_CANCELED) {
                return $this->sendError([
                    'message' => __('Unable to mark paid for canceled order', 'fluent-cart')
                ], 423);
            }

            if ($confirmCharge->status === Status::TRANSACTION_PENDING) {
                $synced = $confirmCharge->syncPendingTransaction();
                $confirmCharge = OrderTransaction::query()->find($confirmCharge->id);

                if (in_array($confirmCharge->status, Status::getTransactionSuccessStatuses(), true)) {
                    return $this->gatewayReceivedResponse($confirmCharge);
                }

                $verification = 'not_completed';
                if (is_wp_error($synced)) {
                    if (in_array($synced->get_error_code(), ['amount_mismatch', 'currency_mismatch'], true)) {
                        return $this->sendError([
                            'message' => __('The gateway reports a different amount or currency. Record a separate payment instead.', 'fluent-cart')
                        ], 422);
                    }

                    $gatewayMessage = $synced->get_error_message();
                    $verification = Arr::get([
                        'still_processing'       => 'processing',
                        'still_pending'          => 'processing',
                        'charge_not_completed'   => 'not_completed',
                        'not_implemented'        => 'unsupported',
                        'invalid_payment_method' => 'unsupported',
                    ], $synced->get_error_code(), 'unreachable');
                }
            }
        }

        $db = Order::query()->getConnection();
        $db->beginTransaction();

        try {
            $locked = Order::query()
                ->where('id', $order->id)
                ->lockForUpdate()
                ->first();

            if (!$locked) {
                $db->rollBack();
                return $this->sendError([
                    'message' => __('Order not found', 'fluent-cart')
                ], 404);
            }

            $rowsPaid = (int) OrderTransaction::query()
                ->where('order_id', $locked->id)
                ->whereIn('status', Status::getTransactionSuccessStatuses())
                ->sum('total');

            $dueAmount = intval($locked->total_amount - max($rowsPaid, $locked->total_paid));

            if ($locked->status === Status::ORDER_CANCELED) {
                $db->rollBack();
                return $this->sendError([
                    'message' => __('Unable to mark paid for canceled order', 'fluent-cart')
                ], 423);
            }

            if ($dueAmount <= 0) {
                // Settled charges already cover the order but its totals were never synced.
                if ($rowsPaid >= $locked->total_amount && $locked->total_paid < $locked->total_amount) {
                    $db->commit();
                    $latest = OrderTransaction::query()
                        ->where('order_id', $locked->id)
                        ->whereIn('status', Status::getTransactionSuccessStatuses())
                        ->orderBy('id', 'desc')
                        ->first();
                    (new StatusHelper($locked))->setPaymentSource(OrderPaid::SOURCE_ADMIN)->syncOrderStatuses($latest);

                    return $this->response->sendSuccess([
                        'message' => __('Order has been marked as paid', 'fluent-cart')
                    ]);
                }

                $db->rollBack();
                return $this->sendError([
                    'message' => __('Order has already been paid', 'fluent-cart')
                ], 423);
            }

            // Reuse an existing pending transaction without vendor_charge_id instead of
            // creating a new one. Queried fresh (not via the route-bound relation) so it
            // reflects the state under the lock.
            $transaction = OrderTransaction::query()
                ->where('order_id', $locked->id)
                ->where('status', Status::TRANSACTION_PENDING)
                ->where(function ($query) {
                    $query->whereNull('vendor_charge_id')
                        ->orWhere('vendor_charge_id', '');
                })
                ->orderBy('id', 'asc')
                ->lockForUpdate()
                ->first();

            $newTransactionData = [
                'total'               => $dueAmount,
                'status'              => Status::TRANSACTION_SUCCEEDED,
                'payment_method'      => $paymentMethod,
                'vendor_charge_id'    => $vendorChargeId,
                'payment_mode'        => sanitize_text_field($locked->mode),
                'payment_method_type' => $paymentMethod,
                'order_type'          => sanitize_text_field($locked->type),
                'currency'            => sanitize_text_field($locked->currency),
            ];

            if ($confirmCharge) {
                $transaction = OrderTransaction::query()
                    ->where('id', $confirmCharge->id)
                    ->lockForUpdate()
                    ->first();

                $error = '';
                if (!$transaction || !in_array($transaction->status, [Status::TRANSACTION_PENDING, Status::TRANSACTION_FAILED], true)) {
                    $error = __('This payment is no longer open. Reload the order.', 'fluent-cart');
                } else if ((int) $transaction->total !== $dueAmount || strtoupper((string) $transaction->currency) !== strtoupper((string) $locked->currency)) {
                    $error = __('This payment does not match the amount due. Record a separate payment instead.', 'fluent-cart');
                } else if (($paymentMethod && $paymentMethod !== $transaction->payment_method) || ($vendorChargeId && $vendorChargeId !== $transaction->vendor_charge_id)) {
                    $error = __('The payment method and reference must match the payment you confirm.', 'fluent-cart');
                }

                if ($error) {
                    $db->rollBack();
                    return $this->sendError(['message' => $error], 422);
                }

                // Gateway, method type and charge ID stay, so refunds and the late webhook
                // still resolve to this row.
                $transaction->meta = array_merge((array) $transaction->meta, [
                    'mark_paid' => [
                        'by'              => get_current_user_id(),
                        'at'              => current_time('mysql', true),
                        'previous_status' => $transaction->status,
                        'verification'    => $verification,
                        'gateway_message' => $gatewayMessage,
                        'note'            => $paymentNote,
                    ]
                ]);
                $transaction->status = Status::TRANSACTION_SUCCEEDED;
                $transaction->save();
            } else if ($transaction) {
                // Don't include transaction_type in the update — the existing value is always 'charge'
                // and overwriting it with the request value would break syncSubscriptionStates bill_count.
                $transaction->update($newTransactionData);
            } else {
                $transaction = OrderTransaction::query()->create(
                    array_merge($newTransactionData, [
                        'order_id'         => $locked->id,
                        'transaction_type' => Status::TRANSACTION_TYPE_CHARGE,
                    ])
                );
            }

            // Persist the settled balance while the row lock is held so the next request
            // to acquire it computes due = 0. payment_status is deliberately left alone:
            // syncOrderStatuses() owns the atomic pending → paid claim that dispatches
            // OrderPaid exactly once, and it runs after commit so third-party hook
            // callbacks (emails, integrations, subscription activation) never execute
            // while the order row is locked.
            $locked->total_paid = (int) OrderTransaction::query()
                ->where('order_id', $locked->id)
                ->whereIn('status', Status::getTransactionSuccessStatuses())
                ->sum('total');

            $locked->save();

            $db->commit();
        } catch (\Throwable $e) {
            $db->rollBack();
            throw $e;
        }

        (new StatusHelper($locked))->setPaymentSource(OrderPaid::SOURCE_ADMIN)->syncOrderStatuses($transaction);

        if ($paymentNote) {
            $locked->addLog(
                __('Payment note', 'fluent-cart'),
                nl2br(esc_html($paymentNote)),
                'info',
                wp_get_current_user()->display_name
            );
        }

        if ($confirmCharge) {
            // A racing gateway webhook can rewrite the row's meta, so the order log keeps the record.
            $locked->addLog(
                __('Payment confirmed by admin', 'fluent-cart'),
                /* translators: 1: payment reference */
                sprintf(__('Open payment %1$s marked as paid.', 'fluent-cart'), esc_html($transaction->vendor_charge_id)),
                'info',
                wp_get_current_user()->display_name
            );

            return $this->response->sendSuccess([
                'outcome' => 'confirmed',
                /* translators: 1: payment gateway name */
                'message' => sprintf(__('Payment confirmed. %1$s has not settled it yet.', 'fluent-cart'), $this->gatewayTitle($transaction->payment_method))
            ]);
        }

        if ($markPaidAs === 'separate') {
            return $this->response->sendSuccess([
                'outcome' => 'separate',
                'message' => __('Separate payment recorded.', 'fluent-cart')
            ]);
        }

        return $this->response->sendSuccess([
            'message' => __('Order has been marked as paid', 'fluent-cart')
        ]);
    }

    private function gatewayReceivedResponse(OrderTransaction $charge)
    {
        $order = Order::query()->find($charge->order_id);
        $title = $this->gatewayTitle($charge->payment_method);
        $dueAmount = intval($order->total_amount - $order->total_paid);

        if ($dueAmount <= 0) {
            return $this->response->sendSuccess([
                'outcome' => 'gateway_paid',
                /* translators: 1: payment gateway name */
                'message' => sprintf(__('%1$s already received this payment.', 'fluent-cart'), $title)
            ]);
        }

        Order::query()
            ->where('id', $order->id)
            ->where('total_paid', '>', 0)
            ->whereIn('payment_status', [Status::PAYMENT_PENDING, Status::PAYMENT_FAILED])
            ->update(['payment_status' => Status::PAYMENT_PARTIALLY_PAID]);

        return $this->response->sendSuccess([
            'outcome' => 'gateway_partial',
            'message' => sprintf(
                /* translators: 1: payment gateway name, 2: amount received, 3: amount still due */
                __('%1$s received %2$s. %3$s is still due.', 'fluent-cart'),
                $title,
                Helper::toDecimal($charge->total, true, $order->currency),
                Helper::toDecimal($dueAmount, true, $order->currency)
            )
        ]);
    }

    private function gatewayTitle($method)
    {
        $gateway = GatewayManager::getInstance((string) $method);
        $meta = $gateway ? $gateway->meta() : [];

        return Arr::get($meta, 'admin_title') ?: Arr::get($meta, 'title') ?: $method;
    }

    public function handleBulkActions(Request $request)
    {

        $action = sanitize_text_field($request->get('action', ''));
        $orderIds = $request->get('order_ids', []);

        if ($action == 'delete_test_orders') {
            return $this->handleDeleteTestOrdersBulkAction($request);
        }

        $orderIds = array_map(function ($id) {
            return (int)$id;
        }, $orderIds);

        $orderIds = array_filter($orderIds);

        if (!$orderIds) {
            return $this->sendError([
                'message' => __('Orders selection is required', 'fluent-cart')
            ]);
        }

        if ($action == 'delete_orders') {

            $isDeleted = OrderResource::bulkDeleteByOrderIds($orderIds);

            if (is_wp_error($isDeleted)) {
                return $isDeleted;
            }
            return $this->response->sendSuccess($isDeleted);

            // $DB = App::db();
            // $DB->beginTransaction();

            // try {

            //     OrderResource::bulkDeleteByOrderIds($orderIds);
            //     OrderTransaction::bulkDeleteByOrderIds($orderIds);
            //     OrderMetaResource::bulkDeleteByOrderIds($orderIds);
            //     OrderItemResource::bulkDeleteByOrderIds($orderIds);

            //     $DB->commit();

            //     return [
            //         'message' => __('Selected orders and their associated resources have been deleted permanently', 'fluent-cart')
            //     ];
            // } catch (\Exception $e) {
            //     $DB->rollBack();
            //     return static::makeErrorResponse([
            //         ['code' => 400, 'message' => __('Failed to delete orders and their associated resources', 'fluent-cart')]
            //     ]);
            // }


        }

        // The capture_payments branch was removed: it called
        // $order->capturePayments(), a method that has never existed anywhere
        // in the codebase, so the action fataled on the first order (audit
        // item #43). No UI sends it — the orders bulk bar submits
        // delete_test_orders only. Bulk payment capture, if wanted, is a
        // gateway feature to design (authorize/capture per gateway), not a
        // branch to resurrect as-is.

        return $this->sendError([
            'message' => __('Selected action is invalid', 'fluent-cart')
        ]);

    }

    protected function handleDeleteTestOrdersBulkAction(Request $request)
    {
        $batchSize = max(1, (int)apply_filters('fluent_cart/order/delete_test_orders_batch_size', 50));
        $lastOrderId = max(0, (int)$request->get('last_order_id', 0));
        $totalCount = (int)$this->getTestOrdersQuery()->count();

        $testOrders = $this->getTestOrdersQuery()
            ->select('id')
            ->orderBy('id')
            ->when($lastOrderId > 0, function ($query) use ($lastOrderId) {
                return $query->where('id', '>', $lastOrderId);
            })
            ->limit($batchSize)
            ->get();

        $batchOrderIds = $testOrders->pluck('id')->map(function ($id) {
            return (int)$id;
        })->toArray();

        if (!$batchOrderIds) {
            return $this->sendSuccess([
                'message' => $lastOrderId
                    ? __('Test order deletion completed.', 'fluent-cart')
                    : __('No test orders found to delete', 'fluent-cart'),
                'total_count' => $totalCount,
                'batch_size' => $batchSize,
                'batch_count' => 0,
                'deleted_count' => 0,
                'failed_count' => 0,
                'deleted_order_ids' => [],
                'failed_order_ids' => [],
                'last_attempted_order_id' => $lastOrderId,
                'has_more' => false
            ]);
        }

        $isDeleted = OrderResource::bulkDeleteByOrderIds($batchOrderIds);

        if (is_wp_error($isDeleted)) {
            $deletedOrderIds = [];
            $failedOrderIds = $batchOrderIds;
        } else {
            $deletedOrderIds = array_values(array_unique(array_map('intval', Arr::get($isDeleted, 'data.deleted_order_ids', []))));
            $failedOrderIds = array_values(array_unique(array_map('intval', Arr::get($isDeleted, 'data.failed_order_ids', []))));
        }

        $deletedCount = count($deletedOrderIds);
        $failedCount = count($failedOrderIds);
        $lastAttemptedOrderId = (int)end($batchOrderIds);
        $hasMore = $this->getTestOrdersQuery()
            ->where('id', '>', $lastAttemptedOrderId)
            ->exists();

        return $this->sendSuccess([
            'message'       => $hasMore
                ? __('Deleting test orders...', 'fluent-cart')
                : __('Test order deletion completed.', 'fluent-cart'),
            'total_count' => $totalCount,
            'batch_size' => $batchSize,
            'batch_count' => count($batchOrderIds),
            'deleted_count' => $deletedCount,
            'failed_count'  => $failedCount,
            'deleted_order_ids' => $deletedOrderIds,
            'failed_order_ids'  => $failedOrderIds,
            'last_attempted_order_id' => $lastAttemptedOrderId,
            'has_more' => $hasMore
        ]);
    }

    public function updateTransactionStatus(Request $request, $order, OrderTransaction $transaction)
    {

        $order = Order::query()->find($order);
        $newStatus = sanitize_text_field($request->get('status', ''));

        $validStatuses = Status::getEditableTransactionStatuses();
        if (!isset($validStatuses[$newStatus])) {
            return $this->sendError([
                'message' => __('Provided transaction status is not valid', 'fluent-cart')
            ]);
        }

        if ($transaction->status == $newStatus) {
            return $this->sendError([
                'reload'  => true,
                'message' => __('Transaction already has the same status', 'fluent-cart')
            ]);
        }

        if ($transaction->order_id != $order->id) {
            return $this->sendError([
                'message' => __('The selected transaction does not match with the provided order', 'fluent-cart')
            ]);
        }

        // Money already counted into the order cannot be changed from a dropdown; returning
        // it is a refund, which records a refund transaction through the refund action.
        if ($transaction->status === Status::TRANSACTION_SUCCEEDED) {
            return $this->sendError([
                'message' => __('A succeeded transaction cannot be changed here. Use the refund action to return the payment.', 'fluent-cart')
            ], 422);
        }

        $transaction->updateStatus($newStatus);

        if ($newStatus === Status::TRANSACTION_SUCCEEDED) {
            // 'succeeded' is a transaction word, not an order payment status: derive the
            // order's paid state and total_paid from its transactions, as mark-as-paid does.
            (new StatusHelper($order))->setPaymentSource(OrderPaid::SOURCE_ADMIN)->syncOrderStatuses($transaction);
        } else {
            $order->updatePaymentStatus($newStatus);
        }

        return [
            'transaction' => $transaction,
            'message'     => __('Payment status has been successfully updated', 'fluent-cart')
        ];
    }

    public function syncPendingTransaction(Request $request, $order, OrderTransaction $transaction)
    {
        $order = Order::query()->find($order);

        if (!$order || $transaction->order_id != $order->id) {
            return $this->sendError([
                'message' => __('The selected transaction does not match with the provided order', 'fluent-cart')
            ]);
        }

        $result = $transaction->syncPendingTransaction();

        if (is_wp_error($result)) {
            return $this->sendError([
                'message' => $result->get_error_message()
            ]);
        }

        return $this->sendSuccess([
            'message'     => __('Transaction has been synced from the payment gateway successfully!', 'fluent-cart'),
            'transaction' => $result
        ]);
    }

    public function getStats($orderUuid): \WP_REST_Response
    {
        $order = OrderResource::find($orderUuid);
        return $this->sendSuccess([
            'widgets' => apply_filters('fluent_cart/widgets/single_order', [], $order)
        ]);
    }

    public function getShippingMethods(Request $request): \WP_REST_Response
    {
        $countryCode = $request->get('country_code');
        $state = $request->get('state') ?? '';
        $orderItems = $this->prepareOrderItemsWithVariations($request->get('order_items'));

        $enabledMethods = $this->getEnabledShippingMethodsWithCharges($orderItems);

        if (empty($countryCode)) {
            return $this->sendSuccess([
                'shipping_methods'       => [],
                'other_shipping_methods' => $enabledMethods,
            ]);
        }

        $applicableMethods = ShippingMethod::getApplicableForCountry($countryCode, $state);

        $applicableIds = $applicableMethods->pluck('id')->toArray();

        return $this->sendSuccess([
            'shipping_methods'       => $enabledMethods->whereIn('id', $applicableIds)->values(),
            'other_shipping_methods' => $enabledMethods->whereNotIn('id', $applicableIds)->values(),
        ]);
    }

    protected function getEnabledShippingMethodsWithCharges(array $orderItems)
    {
        return ShippingMethod::query()
            ->where('is_enabled', '1')
            ->get()
            ->each(function ($method) use ($orderItems) {
                $method->shipping_charge = CartHelper::calculateShippingMethodCharge($method, $orderItems);
            });
    }

    public function updateShipping(Request $request)
    {
        $orderItems = $request->get('order_items');
        $shippingMethodId = $request->getInt('shipping_id');

        $orderItems = $this->prepareOrderItemsWithVariations($orderItems);


        $method = ShippingMethod::query()->where('is_enabled', 1)->find($shippingMethodId);
        if (!$method) {
            return $this->sendError([
                'message' => __('The selected shipping method is unavailable.', 'fluent-cart'),
            ], 422);
        }

        $totalShippingCharge = CartHelper::calculateShippingMethodCharge($method, $orderItems);

        return $this->sendSuccess([
            'message'         => __('Shipping updated', 'fluent-cart'),
            'shipping_charge' => $totalShippingCharge,
            'order_items'     => $orderItems
        ]);

    }

    /**
     * Calculate tax for an admin order given an address and item list.
     * No DB writes — pure calculation helper.
     *
     * Accepts: { country, state, city, postcode, items: [{post_id, object_id, subtotal, discount_total}] }
     * Returns: { tax_total, shipping_tax, tax_lines, tax_behavior, tax_country }
     */
    public function calculateTax(Request $request)
    {
        $address = [
            'country'  => sanitize_text_field($request->get('country', '')),
            'state'    => sanitize_text_field($request->get('state', '')),
            'city'     => sanitize_text_field($request->get('city', '')),
            'postcode' => sanitize_text_field($request->get('postcode', '')),
        ];

        $rawItems = $request->get('items', []);
        if (!is_array($rawItems)) {
            $rawItems = [];
        } elseif (count($rawItems) > 100) {
            $rawItems = array_slice($rawItems, 0, 100);
        }

        $items = [];
        foreach ($rawItems as $item) {
            $items[] = [
                'post_id'         => (int) Arr::get($item, 'post_id', 0),
                'object_id'       => (int) Arr::get($item, 'object_id', 0),
                'subtotal'        => (int) Arr::get($item, 'subtotal', 0),
                'discount_total'  => (int) Arr::get($item, 'discount_total', 0),
                'shipping_charge' => (int) Arr::get($item, 'shipping_charge', 0),
                'quantity'        => max(1, (int) Arr::get($item, 'quantity', 1)),
            ];
        }

        $result = \FluentCart\App\Services\Tax\AdminOrderTaxService::calculate($items, $address);

        if ($result === null) {
            return $this->sendSuccess([
                'tax_total'    => 0,
                'shipping_tax' => 0,
                'tax_lines'    => [],
                'tax_behavior' => 0,
                'tax_country'  => '',
            ]);
        }

        $taxLines = Arr::get($result, 'tax_lines', []);
        $strippedTaxLines = array_values(array_map(function ($line) {
            return [
                'label'        => Arr::get($line, 'label', ''),
                'rate_percent' => Arr::get($line, 'rate_percent', 0),
                'tax_amount'   => (int) Arr::get($line, 'tax_amount', 0),
                'inclusive'    => (bool) Arr::get($line, 'inclusive', false),
            ];
        }, $taxLines));

        return $this->sendSuccess([
            'tax_total'    => (int) Arr::get($result, 'tax_total', 0),
            'shipping_tax' => (int) Arr::get($result, 'shipping_tax', 0),
            'tax_behavior' => (int) Arr::get($result, 'tax_behavior', 0),
            'tax_country'  => Arr::get($result, 'tax_country', ''),
            'tax_lines'    => $strippedTaxLines,
        ]);
    }

    protected function prepareOrderItemsWithVariations($orderItems)
    {
        $itemCollection = (new Collection($orderItems))->keyBy('id');
        $ids = $itemCollection->keys()->toArray();
        $variations = ProductVariation::query()->with('shippingClass')->whereIn('id', $ids)->get();
        $orderItems = $itemCollection->toArray();

        foreach ($variations as &$variation) {
            $shippingCharge = CartHelper::calculateShippingCharge($variation, $itemCollection->get($variation->id)['quantity']);
            $variation->quantity = Arr::get($orderItems, $variation->id . '.' . 'quantity', 1);
            $variation->discount_total = Arr::get($orderItems, $variation->id . '.' . 'discount_total', 0);
            $variation->shipping_charge = $shippingCharge;
            $variation->unit_price = $variation->item_price;

        }

        $orderItems = $variations->mapWithKeys(function ($item) {
            return [
                $item->id => [
                    'id'               => $item->id,
                    'quantity'         => $item->quantity,
                    'shipping_charge'  => $item->shipping_charge,
                    'unit_price'       => $item->unit_price,
                    'other_info'       => $item->other_info,
                    'discount_total'   => $item->discount_total,
                    'fulfillment_type' => $item->fulfillment_type,
                ]
            ];
        });
        $orderItems = $orderItems->toArray();

        return $orderItems;
    }

    public function acceptDispute(Request $request, $order, $transaction)
    {
        $order = Order::query()->find($order);
        $transaction = OrderTransaction::query()->find($transaction);
        $response = $transaction->acceptDispute([
            'dispute_note' => $request->getSafe('dispute_note', 'sanitize_text_field'),
        ]);

        if (is_wp_error($response)) {
            return $this->sendError([
                'message' => $response->get_error_message()
            ]);
        }

        return $this->sendSuccess([
            'message' => __('Dispute accepted!', 'fluent-cart')
        ]);
    }

    public function syncOrderStatuses(Request $request, Order $order)
    {
        $latestTransaction = OrderTransaction::query()
            ->where('order_id', $order->id)
            ->orderBy('id', 'desc')
            ->first();

        if (!$latestTransaction) {
            return $this->sendError([
                'message' => __('No transaction found for this order', 'fluent-cart')
            ], 404);
        }

        (new StatusHelper($order))->setPaymentSource(OrderPaid::SOURCE_ADMIN)->syncOrderStatuses($latestTransaction);

        // Reload order to get updated data
        $order = Order::query()->find($order->id);

        return $this->sendSuccess([
            'message'  => __('Order statuses synced successfully', 'fluent-cart'),
            'order'    => $order,
            'payment_status' => $order->payment_status,
            'status'   => $order->status,
        ]);
    }

    public function currencies()
    {
        return $this->sendSuccess([
            'currencies' => MultiCurrencyAdmin::orderCurrencies(),
        ]);
    }

    /**
     * GET /orders/{order_id}/custom-field-file?field=<name>&index=<n>
     * Downloads a file the shopper uploaded to a checkout custom field.
     */
    public function customFieldFile(Request $request, $order_id)
    {
        $order = Order::query()->find((int) $order_id);
        if (!$order) {
            return $this->sendError(['message' => __('Order not found.', 'fluent-cart')], 404);
        }

        $file = \FluentCart\App\Services\CheckoutCustomFieldService::getOrderFile($order, sanitize_key((string) $request->get('field', '')), absint($request->get('index', 0)));
        if (is_wp_error($file)) {
            return $this->sendError(['message' => $file->get_error_message()], 404);
        }

        // Always a download: a shopper's file never renders in the admin's browser.
        return $this->fileStreamResponse($file['path'], $file['name'], 'application/octet-stream');
    }
}
