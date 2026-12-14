<?php

namespace FluentCart\App\Modules\PaymentMethods\PayPalGateway;

use FluentCart\Api\StoreSettings;
use FluentCart\App\Helpers\Helper;
use FluentCart\App\Helpers\Status;
use FluentCart\App\Models\Product;
use FluentCart\App\Models\ProductVariation;
use FluentCart\App\Modules\PaymentMethods\PayPalGateway\API\API;
use FluentCart\App\Services\ProductItemService;
use FluentCart\Framework\Support\Arr;

class PayPalHelper
{
    /**
     * Currencies PayPal rejects a decimal amount for.
     *
     * "This currency does not support decimals. If you pass a decimal amount,
     * an error occurs." — developer.paypal.com/api/rest/reference/currency-codes
     *
     * This is PayPal's own list, not ISO 4217 and not the store-wide
     * CurrenciesHelper::zeroDecimalCurrencies() set — internal storage stays
     * x100 for every currency, only what PayPal accepts differs.
     */
    const ZERO_DECIMAL_CURRENCIES = ['HUF', 'JPY', 'TWD'];

    public static function currencyDecimals($currency): int
    {
        return in_array(strtoupper((string) $currency), self::ZERO_DECIMAL_CURRENCIES, true) ? 0 : 2;
    }

    /**
     * Cents to a decimal amount, rounded to the precision PayPal accepts for
     * the currency. Amount arithmetic (breakdown sums, discount/adjustment
     * reconciliation) must run on these rounded values so the breakdown still
     * adds up to the total once every part is formatted.
     */
    public static function toDecimalAmount($amountInCents, $currency)
    {
        if (!is_numeric($amountInCents)) {
            return 0;
        }

        return round(floatval($amountInCents) / 100, self::currencyDecimals($currency));
    }

    /**
     * Format an already-converted decimal amount for the API payload.
     */
    public static function formatDecimalAmount($amount, $currency): string
    {
        return number_format(floatval($amount), self::currencyDecimals($currency), '.', '');
    }

    public static function formatAmount($amountInCents, $currency): string
    {
        return self::formatDecimalAmount(self::toDecimalAmount($amountInCents, $currency), $currency);
    }

    /**
     * The cents PayPal will actually move for a stored amount.
     *
     * Storage stays x100 for every currency, so a zero-decimal amount can carry
     * a residue PayPal cannot charge: JPY 100050 goes on the wire as "1001" and
     * comes back through Helper::toCent() as 100100. Every equality check
     * against a PayPal-reported amount compares to this, never to the raw
     * stored total, or a correct payment reads as tampering. Identity for
     * 2-decimal currencies.
     *
     * Routed through formatAmount() and Helper::toCent() rather than
     * recomputing the arithmetic, so this is the same serialize-then-read-back
     * path the payload and the gateway's reply actually travel. Recomputing it
     * diverges from that path above ~1e15 cents, where number_format() still
     * moves a value round() has stopped changing.
     */
    public static function wireCents($amountInCents, $currency): int
    {
        return Helper::toCent(self::formatAmount($amountInCents, $currency));
    }

    /**
     * The browser creates the PayPal subscription, so a buyer can send an inline
     * plan that keeps the plan id but changes the price. Logs when it does.
     *
     * @param array  $paypalSubscription PayPal subscription resource
     * @param string $moduleName         'order' or 'subscription'
     * @param int    $moduleId
     * @return bool
     */
    public static function isPlanOverridden($paypalSubscription, $moduleName, $moduleId): bool
    {
        if (Arr::get($paypalSubscription, 'plan_overridden') !== true) {
            return false;
        }

        fluent_cart_add_log(
            __('PayPal Subscription Plan Overridden', 'fluent-cart'),
            __('The PayPal subscription does not use the plan price set by the store. The payment was not accepted.', 'fluent-cart'),
            'error',
            [
                'module_name' => $moduleName,
                'module_id'   => $moduleId,
            ]
        );

        return true;
    }

    /**
     * The client id is public, so a buyer can create a PayPal order that names a store
     * transaction. Only an order id the store saved counts.
     */
    public static function isStoreOrder($transaction, $paypalOrderId): bool
    {
        $meta = (array) ($transaction->meta ?? []);

        $storeOrderIds = array_filter(array_merge((array) Arr::get($meta, 'paypal_order_ids', []), [
            Arr::get($meta, 'paypal_order_id', ''),
            Arr::get($meta, 'paypal_vault_order_id', ''),
        ]));

        return $paypalOrderId !== '' && in_array((string) $paypalOrderId, $storeOrderIds, true);
    }

    /**
     * False only when PayPal names a receiving account and it is not the store's connected one.
     * With API keys the saved account id can be empty or left from an earlier connection,
     * so the saved order id is the only proof there.
     */
    public static function paysStore($paypalOrder): bool
    {
        $settings = new PayPalSettingsBase();
        $storeAccountId = (string) $settings->getMerchantId();
        if ($storeAccountId === '' || $settings->getProviderType() !== 'connect') {
            return true;
        }

        foreach ((array) Arr::get($paypalOrder, 'purchase_units', []) as $unit) {
            $payee = (string) Arr::get($unit, 'payee.merchant_id', '');
            if ($payee !== '' && $payee !== $storeAccountId) {
                return false;
            }
        }

        return true;
    }

    /**
     * A buyer can create a PayPal subscription that names a store subscription. It counts
     * only on the plan the store saved for that subscription. A row the store already tied
     * to this PayPal subscription is refused only when both plans are known and differ.
     */
    public static function isStorePlan($subscription, $paypalSubscription): bool
    {
        $storePlanId = (string) $subscription->vendor_plan_id;
        $paypalPlanId = (string) Arr::get($paypalSubscription, 'plan_id', '');

        $storeSubscriptionId = (string) $subscription->vendor_subscription_id;
        if ($storeSubscriptionId !== '' && $storeSubscriptionId === (string) Arr::get($paypalSubscription, 'id', '')) {
            return $storePlanId === '' || $paypalPlanId === '' || $storePlanId === $paypalPlanId;
        }

        return $storePlanId !== '' && $storePlanId === (string) Arr::get($paypalSubscription, 'plan_id', '');
    }

    /**
     * Get or create a Stripe pricing plan for a product variation.
     *
     * @param array $data {
     * @type string $product_id Product ID.
     * @type string $variation_id Variation ID.
     * @type string $trial_days Trial Days.
     * @type string $billing_interval Billing interval (e.g., 'month', 'year').
     * @type string $currency Currency code (e.g., 'usd').
     * @type int $interval_count Number of intervals.
     * @type int $recurring_amount Recurring total amount (in cents).
     * @type int $signup_fee Recurring total amount (in cents).
     * @type int bill_times optional 0 for continuous billing, or a specific number of billing cycles
     * }
     *
     * @return \WP_Error|array
     */
    public static function getPayPalPlan($data = [])
    {
        $item = ProductItemService::getItem($data);
        $product   = $item->product;
        $variation = $item->variation;

        if (!$variation || !$product) {
            return new \WP_Error('invalid_product', esc_html__('Invalid product or variation.', 'fluent-cart'));
        }
        $sitePrefix = Helper::getSitePrefix();

        $planId = 'fct_pp_plan_'
            . $data['currency'] . '_'
            . $data['variation_id'] . '_'
            . $data['recurring_amount'] . '_'
            . $data['billing_interval'] . '_'
            . $data['interval_count'] . '_'
            . $data['trial_days'] . '_'
            . $data['signup_fee'] . '_'
            . $data['bill_times'];

        $planId = apply_filters('fluent_cart/paypal_plan_id', $planId, [
            'plan_data' => $data,
            'variation' => $variation,
            'product'   => $product
        ]);

        $paypalPlan = null;
        if ($product && $product instanceof Product) {
            $paypalPlanId = $product->getProductMeta($planId);

            if ($paypalPlanId) {
                $paypalPlan = API::getResource('billing/plans/' . $paypalPlanId);
                if (!is_wp_error($paypalPlan)) {
                    return $paypalPlan;
                }
            }
        }

        $paypalProduct = self::getRemoteProductByData([
            'id'          => 'prod_' . $data['product_id'] . '_' . $sitePrefix,
            'name'        => sanitize_text_field($product->post_title),
            'description' => sanitize_text_field($product->post_excerpt)
        ]);

        if (is_wp_error($paypalProduct)) {
            return $paypalProduct;
        }

        $planData = wp_parse_args($data, [
            'plan_name'         => $product->post_title . ' - ' . $variation->variation_title,
            'plan_description'  => $product->post_title,
            'paypal_product_id' => $paypalProduct['id'],
        ]);

        $paypalPlanArgs = self::getPayPalPlanArgs($planData);

        $paypalPlan = API::createResource('billing/plans', $paypalPlanArgs);

        if (is_wp_error($paypalPlan)) {
            return $paypalPlan;
        }


        if ($product && $product instanceof Product) {
            $product->updateProductMeta($planId, $paypalPlan['id']);
        }

        return $paypalPlan;
    }

    public static function processRemoteRefund($transaction, $amount, $args)
    {
        $chargeId = $transaction->vendor_charge_id;

        if (!$chargeId) {
            return new \WP_Error('invalid_charge_id', __('Please provide a valid charge Id!', 'fluent-cart'));
        }

        $refundData = [
            'custom_id' => $transaction->uuid,
            'amount'    => array(
                'value'         => self::formatAmount($amount, $transaction->currency),
                'currency_code' => $transaction->currency
            ),

        ];


        $reason = Arr::get($args, 'reason', '');
        if ($reason) {
            $refundData['note_to_payer'] = mb_substr($reason, 0, 255, 'UTF-8');
        }

        $vendorRefund = (new API())->makeRequest('payments/captures/' . $chargeId . '/refund', 'v2', 'POST', $refundData);

        if (is_wp_error($vendorRefund)) {
            return $vendorRefund;
        }

        if (in_array(Arr::get($vendorRefund, 'status'), ['FAILED', 'CANCELLED'], true)) {
            return new \WP_Error('refund_not_completed', __('Refund not completed in paypal. Please refund from PayPal Manually.', 'fluent-cart'));
        }

        return Arr::get($vendorRefund, 'id');
    }

    // PayPal field limits count characters; a byte cut can split one and make json_encode() fail.
    public static function limitText($text, $max)
    {
        $text = (string) $text;
        if (mb_strlen($text, 'UTF-8') <= $max) {
            return $text;
        }

        return mb_substr($text, 0, $max - 3, 'UTF-8') . '...';
    }

    private static function getRemoteProductByData($productData = [])
    {

        if (isset($productData['id']) && strlen($productData['id']) > 50) {
            $productData['id'] = substr($productData['id'], 0, 48); // PayPal product ID should be less than 50 characters
        }

        if (isset($productData['id'])) {
            $existingProduct = API::getResource('catalogs/products/' . $productData['id']);
            if (!is_wp_error($existingProduct)) {
                return $existingProduct;
            }
        }


        $formattedData = [
            'id'          => Arr::get($productData, 'id'),
            'name'        => Arr::get($productData, 'name'),
            'description' => Arr::get($productData, 'description'),
            'type'        => Arr::get($productData, 'type'),
        ];

        $validTypes = ['PHYSICAL', 'DIGITAL', 'SERVICE'];
        if (!in_array($formattedData['type'], $validTypes)) {
            $formattedData['type'] = 'DIGITAL'; // Default to PHYSICAL if type is not valid
        }

        $formattedData['name'] = self::limitText($formattedData['name'], 127);
        $formattedData['description'] = self::limitText($formattedData['description'], 256);

        $formattedData = array_filter($formattedData);

        $createdProduct = API::createResource('catalogs/products', $formattedData);


        return $createdProduct;
    }

    private static function getPayPalPlanArgs($data = [])
    {
        // Default values
        $defaults = [
            'paypal_product_id' => '',
            'trial_days'        => 0,
            'billing_interval'  => 'monthly',
            'currency'          => 'USD',
            'interval_count'    => 1,
            'recurring_amount'  => 0,
            'signup_fee'        => 0,
            'bill_times'        => 0,
            'plan_name'         => __('Subscription', 'fluent-cart'),
            'plan_description'  => __('Subscription Plan', 'fluent-cart')
        ];

        // Merge input data with defaults
        $data = wp_parse_args($data, $defaults);

        $data['product_id'] = $data['paypal_product_id'];
        $data['recurring_total'] = $data['recurring_amount'];

        // Convert amounts from cents to the currency's decimal precision
        $recurringCents = (int) $data['recurring_total'];
        $signupFeeCents = (int) $data['signup_fee'];

        $recurringAmount = self::toDecimalAmount($recurringCents, $data['currency']);
        $initialAmount = $signupFeeCents > 0 ? self::toDecimalAmount($signupFeeCents, $data['currency']) : 0;
        $hasSignupFee = $signupFeeCents > 0;

        // Map billing interval to PayPal API interval unit
        $interval_map = [
            Status::BILLING_MONTHLY     => 'MONTH',
            Status::BILLING_QUARTERLY   => 'MONTH',
            Status::BILLING_HALF_YEARLY => 'MONTH',
            Status::BILLING_YEARLY      => 'YEAR',
            Status::BILLING_WEEKLY      => 'WEEK',
            Status::BILLING_DAILY       => 'DAY'
        ];

        $interval_unit = isset($interval_map[$data['billing_interval']]) ? $interval_map[$data['billing_interval']] : 'MONTH';
        
        // Determine interval_count based on billing_interval
        $intervalCount = 1;
        if ($data['billing_interval'] === Status::BILLING_QUARTERLY) {
            $intervalCount = 3;
        } elseif ($data['billing_interval'] === Status::BILLING_HALF_YEARLY) {
            $intervalCount = 6;
        }

        $intervalCount = 1;
        if ($data['billing_interval'] === Status::BILLING_QUARTERLY) {
            $intervalCount = 3;
        } elseif ($data['billing_interval'] === Status::BILLING_HALF_YEARLY) {
            $intervalCount = 6;
        }

        $billingPeriod = [
            'interval_unit' => $interval_unit,
            'interval_frequency' => $intervalCount,
        ];

        $billingPeriod = apply_filters('fluent_cart/subscription_billing_period', $billingPeriod, [
            'subscription_interval' => $data['billing_interval'],
            'payment_method' => 'paypal',
        ]);

        // Base plan structure
        $plan_name = self::limitText($data['plan_name'], 127);
        $plan_description = self::limitText($data['plan_description'], 127);

        $paypal_plan = [
            'product_id'          => $data['product_id'],
            'name'                => $plan_name,
            'description'         => $plan_description,
            'status'              => 'ACTIVE',
            'payment_preferences' => [
                'auto_bill_outstanding'     => true,
                'payment_failure_threshold' => 3
            ]
        ];

        $normalCycle = [
            'frequency'      => [
                'interval_unit'  => Arr::get($billingPeriod, 'interval_unit'),
                'interval_count' => Arr::get($billingPeriod, 'interval_frequency'),
            ],
            'tenure_type'    => 'REGULAR',
            'sequence'       => 1,
            'total_cycles'   => $data['bill_times'],
            'pricing_scheme' => [
                'fixed_price' => [
                    'value'         => self::formatDecimalAmount($recurringAmount, $data['currency']),
                    'currency_code' => $data['currency']
                ]
            ]
        ];

        $trialCycle = [];

        if ($data['trial_days'] > 0) {
            $trialCycle = [
                'tenure_type'    => 'TRIAL',
                'frequency'      => [
                    'interval_unit'  => 'DAY',
                    'interval_count' => $data['trial_days']
                ],
                'sequence'       => 1,
                'pricing_scheme' => [
                    'fixed_price' => [
                        'value'         => self::formatDecimalAmount(0, $data['currency']),
                        'currency_code' => $data['currency']
                    ]
                ],
                'total_cycles'   => 1
            ];
            $normalCycle['sequence'] = 2; // If there's a trial, the regular cycle sequence should be 2
        }

        if ($hasSignupFee) {
            if ($trialCycle) {
                $trialCycle['pricing_scheme']['fixed_price']['value'] = self::formatDecimalAmount($initialAmount, $data['currency']);
            } else {
                $trialCycle = [
                    'tenure_type'    => 'TRIAL',
                    'frequency'      => [
                        'interval_unit'  => $interval_unit,
                        'interval_count' => 1
                    ],
                    'sequence'       => 1,
                    'pricing_scheme' => [
                        'fixed_price' => [
                            // Sum the cents, then round once. Rounding the fee and the
                            // recurring price separately overcharges by up to one minor
                            // unit on a zero-decimal currency, and drops a fee that is
                            // smaller than one.
                            'value'         => self::formatDecimalAmount(
                                self::toDecimalAmount($recurringCents + $signupFeeCents, $data['currency']),
                                $data['currency']
                            ),
                            'currency_code' => $data['currency']
                        ]
                    ],
                    'total_cycles'   => 1
                ];

                $normalCycle['total_cycles'] = $data['bill_times'] > 1 ? $data['bill_times'] - 1 : $data['bill_times']; // this trial cycle is without trial days, it's an adjusted paid trial cycle to take signupFee with one transaction
                $normalCycle['sequence'] = 2; // If there's a trial, the regular cycle sequence should be 2
            }
        }

        $cycles = [];

        if ($trialCycle) {
            $cycles[] = $trialCycle;
        }

        $cycles[] = $normalCycle;

        $paypal_plan['billing_cycles'] = $cycles;

        return $paypal_plan;
    }
}
