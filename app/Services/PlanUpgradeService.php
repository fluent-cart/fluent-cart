<?php

namespace FluentCart\App\Services;

use FluentCart\App\Modules\MultiCurrency\Services\PriceConverter;
use FluentCart\App\Modules\MultiCurrency\Services\CurrencySnapshot;
use FluentCart\App\Modules\MultiCurrency\Services\CartCurrency;
use FluentCart\App\Helpers\Helper;
use FluentCart\App\Helpers\Status;
use FluentCart\App\Models\Meta;
use FluentCart\App\Models\Order;
use FluentCart\App\Models\OrderItem;
use FluentCart\App\Models\ProductVariation;
use FluentCart\App\Models\Subscription;
use FluentCart\App\Services\Payments\PaymentHelper;
use FluentCart\Framework\Support\Arr;

class PlanUpgradeService
{

    static string $metaType = 'variant_upgrade';
    static string $metaKey = 'variant_upgrade_path';

    public static function getUpgradeSettings($productId, $variantId = null)
    {
        if ($variantId) {
            return Meta::query()
                ->where('object_id', $variantId)
                ->where('object_type', static::$metaType)
                ->where('meta_key', static::$metaKey)
                ->get();
        }

        return Meta::query()
            ->upgradeablePath($productId)
            ->get();


    }

    public static function getAvailableUpgradePaths($variantId, $metaValue)
    {
        $metaValue = json_decode($metaValue, true);
        return Arr::get($metaValue, 'paths' . '.' . $variantId, []);
    }


    public static function saveUpgradeSetting($settings)
    {
        $validation = self::validateSignupFeeCreditSetting($settings);
        if (is_wp_error($validation)) {
            return $validation;
        }

        $data = [
            'object_id'   => Arr::get($settings, 'from_variant'),
            'object_type' => static::$metaType,
            //phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
            'meta_key'    => static::$metaKey,
            //phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
            'meta_value'  => [
                'to_variants'        => Arr::get($settings, 'to_variants'),
                'is_prorate'         => Arr::get($settings, 'is_prorate'),
                'discount_amount'    => Arr::get($settings, 'discount_amount'),
                'include_signup_fee' => (string) Arr::get($settings, 'include_signup_fee', '1')
            ],
        ];

        return Meta::query()->create($data);
    }

    public static function updateUpgradeSetting($id, $settings)
    {
        $path = Meta::query()->where('id', $id)
            ->where('object_type', static::$metaType)
            ->where('meta_key', static::$metaKey)
            ->first();
        if (!$path) {
            return 0;
        }

        $data = (array) $path->meta_value;
        foreach (['to_variants', 'is_prorate', 'discount_amount', 'include_signup_fee'] as $key) {
            if (array_key_exists($key, $settings)) {
                $data[$key] = $settings[$key];
            }
        }
        $validation = self::validateSignupFeeCreditSetting($data);
        if (is_wp_error($validation)) {
            return $validation;
        }
        $data['include_signup_fee'] = (string) Arr::get($data, 'include_signup_fee', '1');

        $path->meta_value = $data;
        return $path->save() ? 1 : 0;
    }

    public static function supportsSignupFeeCreditChoice(): bool
    {
        return defined('FluentCartPro\\App\\Hooks\\Handlers\\UpgradeHandler::SUPPORTS_SIGNUP_FEE_CREDIT')
            && constant('FluentCartPro\\App\\Hooks\\Handlers\\UpgradeHandler::SUPPORTS_SIGNUP_FEE_CREDIT');
    }

    public static function includesSignupFeeCredit(array $settings): bool
    {
        return !in_array(Arr::get($settings, 'include_signup_fee', '1'), [0, '0'], true);
    }

    /** @return true|\WP_Error */
    private static function validateSignupFeeCreditSetting(array $settings)
    {
        if (array_key_exists('include_signup_fee', $settings)
            && !in_array($settings['include_signup_fee'], [0, 1, '0', '1'], true)) {
            return new \WP_Error('invalid_signup_fee_credit', __('Signup fee credit must be enabled or disabled.', 'fluent-cart'));
        }

        if (!self::includesSignupFeeCredit($settings) && !self::supportsSignupFeeCreditChoice()) {
            return new \WP_Error('signup_fee_credit_requires_pro_update', __('Update FluentCart Pro to change signup fee credit.', 'fluent-cart'));
        }

        return true;
    }

    public static function validateUpgradePaths($paths)
    {
        foreach ($paths as $variationId => $path) {
            if (empty($path)) {
                continue;
            }

            $targetVariationIds = array_column($path, 'target_variation_id');
            $uniqueIds = array_unique($targetVariationIds);

            if (count($targetVariationIds) !== count($uniqueIds)) {
                $duplicates = array_diff_assoc($targetVariationIds, $uniqueIds);
                wp_send_json([
                    'message' => sprintf(
                        /* translators: 1: Variation ID */
                        __('Duplicate upgrade path found for variation #%1$s. Each target variation must be unique.', 'fluent-cart'),
                        $variationId
                    ),
                    'duplicates' => $duplicates
                ], 423);
            }
        }

    }

    public static function getUpgardePathsFromVariation($variationId, $orderHash)
    {
        if (!$variationId || !$orderHash) {
            return [];
        }

        $upgrades = Meta::query()->where('meta_key', 'variant_upgrade_path')
            ->where('object_type', 'variant_upgrade')
            ->where('object_id', $variationId)
            ->get();

        $order = Order::query()->where('uuid', $orderHash)->first();
        if (!$order) {
            return [];
        }

        $order = self::upgradeSourceOrder($order);

        $originalItem = $order->order_items->where('object_id', $variationId)->first();
        if (!$originalItem) {
            return [];
        }

        //TODO: Allow upgrades for bundle items
        if ($originalItem->payment_type == 'bundle') {
            return [];
        }

        // An upgrade is a new order: priced in the shopper's chosen currency
        // (else the subscription's) at today's rate and rules; the prorate
        // credit is converted from what was paid
        // (dev-docs/multi-currency/06-orders-subscriptions.md, "Plan upgrades").
        // An order whose currency cannot be quoted offers no upgrade at all
        $quote = CartCurrency::upgradeQuote($order);
        $paidAt = CurrencySnapshot::fromOrder($order);
        $currency = $quote ? (string) $quote['currency'] : (string) $order->currency;

        $upgradePaths = [];
        foreach ($upgrades as $upgrade) {
            $toVariants = Arr::get($upgrade->meta_value, 'to_variants', []);

            if (!$quote) {
                foreach ($toVariants as $toVariant) {
                    $variant = ProductVariation::query()->find($toVariant);
                    if ($variant) {
                        $upgradePaths[] = self::unavailablePath($variant, $toVariant, $order->currency);
                    }
                }
                continue;
            }

            $isProrate = Arr::get($upgrade->meta_value, 'is_prorate', false);
            $includeSignupFee = self::includesSignupFeeCredit((array) $upgrade->meta_value);
            $discountAmount = PriceConverter::toQuote(Helper::toCent(Arr::get($upgrade->meta_value, 'discount_amount')), $quote);

            foreach ($toVariants as $toVariant) {
                // calculate prorate credit, discount amount
                $variant = ProductVariation::query()->find($toVariant);
                if (!$variant) {
                    continue;
                }

                if ($isProrate && !$includeSignupFee && !self::supportsSignupFeeCreditChoice()) {
                    $upgradePaths[] = self::unavailablePath($variant, $toVariant, $currency,
                        __('This upgrade is temporarily unavailable. Please contact the store.', 'fluent-cart'));
                    continue;
                }

                $prorateCredit = 0;
                if ($isProrate) {
                    $prorateCredit = PriceConverter::between(self::calculateUpgradeToDiscount($order, $originalItem, $includeSignupFee), $paidAt, $quote);
                    if ($prorateCredit === null) {
                        // upgradeQuote() keeps an untrusted credit in its own currency; never price it 1:1
                        $upgradePaths[] = self::unavailablePath($variant, $toVariant, $order->currency);
                        continue;
                    }
                }

                $signupFee = Arr::get($variant->other_info, 'signup_fee', 0);
                if (empty($signupFee)) {
                    $signupFee = 0;
                }
                $signupFee = PriceConverter::toPrice($signupFee, $quote);
                $itemPrice = PriceConverter::toPrice($variant->item_price, $quote);

                $cost = floatval($itemPrice + $signupFee - $prorateCredit - $discountAmount);

                if ($cost < 0) {
                    $cost = 0;
                }

                $paymentType = Arr::get($variant, 'payment_type');
                $formattedCost = Helper::toDecimal($cost, true, $currency);
                $paymentSummary = sprintf(
                    /* translators: %1$s: upgrade cost, e.g. "$10.00" */
                    __('%1$s one-time', 'fluent-cart'),
                    $formattedCost
                );
                if ($paymentType === 'subscription') {
                    $boldCost = '<strong>' . $formattedCost . '</strong>';
                    $paymentSummary = sprintf(
                        /* translators: e.g. "$10.00 first month, then $20.00/month thereafter." 1: amount due now (bold), 2: billing interval unit, 3: recurring price */
                        __('%1$s first %2$s, then %3$s/%2$s thereafter.', 'fluent-cart'),
                        $boldCost,
                        Helper::humanIntervalMaps(Arr::get($variant->other_info, 'repeat_interval')),
                        Helper::toDecimal($itemPrice, true, $currency)
                    );
                }

                $upgradePaths[] = [
                    'title'           => $variant->variation_title,
                    'to_variant'      => $toVariant,
                    'discount_amount' => (float)$discountAmount,
                    'prorate_credit'  => (float)$prorateCredit,
                    'signup_fee'      => (float)$signupFee,
                    'signup_fee_name' => Arr::get($variant->other_info, 'signup_fee_name', ''),
                    'payment_summary' => $paymentSummary,
                    'price'           => (float)$itemPrice,
                    'original_price'  => floatval($itemPrice + $signupFee),
                    'cost'            => $cost,
                    'currency'        => $currency,
                    'is_available'    => true,
                    'unavailable_reason' => '',
                    'upgrade_url'     => add_query_arg([
                        'fluent-cart' => 'upgrade_plan',
                        'order_hash'  => $orderHash,
                        'path_id'     => $upgrade->id,
                        'target_id'   => $toVariant,
                    ], home_url())
                ];
            }
        }


        return $upgradePaths;
    }

    /**
     * The order an upgrade from $order is credited from — and whose
     * currency and rate the credit is in: a subscription's latest paid or
     * partially refunded renewal, else $order itself. An unpaid or failed
     * renewal was never paid, so it never counts. The customer portal and
     * Pro's upgrade link both use this, so they credit the same order.
     */
    public static function upgradeSourceOrder(Order $order): Order
    {
        if ($order->type !== Status::ORDER_TYPE_SUBSCRIPTION) {
            return $order;
        }

        $lastRenewal = Order::query()
            ->where('parent_id', $order->id)
            ->where('type', Status::ORDER_TYPE_RENEWAL)
            ->whereIn('payment_status', [Status::PAYMENT_PAID, Status::PAYMENT_PARTIALLY_REFUNDED])
            ->orderBy('id', 'DESC')
            ->first();

        return $lastRenewal ?: $order;
    }

    /**
     * A quote in the order's own currency, or null when that currency cannot
     * be quoted. Null means no upgrade from this order at all —
     * CartCurrency::upgradeQuote() is null then too.
     *
     * The prorate credit is in the order's currency. A base-currency order
     * always qualifies; a foreign one only with a current rate or its own
     * trusted snapshot — quoteFor() otherwise falls back to the base
     * currency, which must never be mixed with it.
     */
    public static function orderCurrencyQuote(Order $order): ?array
    {
        $currency = (string) $order->currency;
        $quote = CartCurrency::quoteFor($currency, CurrencySnapshot::fromOrder($order));

        if (strcasecmp((string) Arr::get($quote, 'currency'), $currency) !== 0) {
            return null;
        }

        return $quote;
    }

    /**
     * An upgrade path that is listed but cannot be priced. Every key of a
     * priced path is kept; amounts are null and there is no upgrade link.
     */
    private static function unavailablePath(ProductVariation $variant, $toVariant, $currency, $reason = ''): array
    {
        $reason = $reason ?: sprintf(
            /* translators: %s: currency code, e.g. GBP */
            __('This upgrade is not available because no exchange rate is set for %s. Please contact the store.', 'fluent-cart'),
            strtoupper((string) $currency)
        );

        return [
            'title'              => $variant->variation_title,
            'to_variant'         => $toVariant,
            'discount_amount'    => null,
            'prorate_credit'     => null,
            'signup_fee'         => null,
            'signup_fee_name'    => Arr::get($variant->other_info, 'signup_fee_name', ''),
            'payment_summary'    => esc_html($reason),
            'price'              => null,
            'original_price'     => null,
            'cost'               => null,
            'currency'           => $currency,
            'is_available'       => false,
            'unavailable_reason' => $reason,
            'upgrade_url'        => '',
        ];
    }



    public static function calculateUpgradeToDiscount(Order $order, OrderItem $originalItem, bool $includeSignupFee = true)
    {
        // The prorate credit reflects what the customer actually PAID for the plan they
        // are leaving — tax included — so it isn't undercredited by the tax they paid.
        // For tax-exclusive lines the tax was added on top (add tax_amount); for inclusive
        // lines it is already baked into line_total. Then prorated by days remaining below.
        $totalPaid = self::itemUnrefundedPaidWithTax($order, $originalItem);

        $signupFeePaid = 0;
        $excludeSignupFee = !$includeSignupFee && $originalItem->payment_type === 'subscription';
        $additionalItemIds = Arr::get($originalItem->line_meta, 'additional_item_ids', []);
        if (!empty($additionalItemIds)) {
            $additionalItems = OrderItem::query()
                ->whereIn('id', $additionalItemIds)
                ->get();

            foreach ($additionalItems as $item) {
                if (Arr::get($item->line_meta, 'parent_item_id', '') != $originalItem->id) {
                    continue;
                }
                if ($excludeSignupFee && $item->payment_type === 'signup_fee') {
                    $signupFeePaid += self::itemUnrefundedPaidWithTax($order, $item);
                } else {
                    $totalPaid += self::itemUnrefundedPaidWithTax($order, $item);
                }
            }
        }

        // Chained upgrade: post-tax adjustments don't reduce line totals, so on an order
        // that itself came from an upgrade, line_total overstates what was paid by the
        // gifted upgrade discount — remove it from the credit base. The previous prorate
        // credit stays: it is money the customer actually paid on earlier plans.
        $upgradeDiscount = (int) Arr::get($order->config, 'upgrade_discount', 0);
        if ($excludeSignupFee) {
            // The prior upgrade discount offsets the unrefunded signup fee first.
            $upgradeDiscount = max(0, $upgradeDiscount - $signupFeePaid);
        }
        $totalPaid -= $upgradeDiscount;

        if ($originalItem->payment_type === 'onetime') {
            return $totalPaid < 0 ? 0 : $totalPaid;
        }


        $parentOrderId = $order->id;

        if ($order->type === 'renewal') {
            $parentOrderId = $order->parent_id;
        }

        $subscription = Subscription::query()
            ->where('parent_order_id', $parentOrderId)
            ->first();

        if (!$subscription || !$subscription->hasAccessValidity() || ($subscription->status == Status::SUBSCRIPTION_TRIALING && Arr::get($subscription->config, 'is_trial_days_simulated', 'no') != 'yes')) {
            return 0;
        }

        $daysRemaining = ceil((strtotime($subscription->next_billing_date) - time()) / 86400); // convert seconds to days

        $divider = PaymentHelper::getIntervalDays($subscription->billing_interval);

        // 0 = interval neither core nor filter-resolved; no credit rather than the
        // full paid amount the days-remaining cap would otherwise allow.
        if ($divider < 1) {
            return 0;
        }

        if ($daysRemaining > $divider) { // making sure we are not giving discount more than the actual amount
            $daysRemaining = $divider;
        }

        // Multiply before dividing and round (not truncate) so float imprecision can't
        // shave a cent — e.g. 11900/365*365 = 11899.9999998 would truncate to 11899.
        $discountAmount = (int) round($totalPaid * $daysRemaining / $divider);

        return $discountAmount < 0 ? 0 : $discountAmount;
    }

    /**
     * Unrefunded amount the customer actually paid for an order item, tax included (cents).
     * refund_total is recorded against the line's charge (see OrderItem::chargedTotal).
     */
    private static function itemUnrefundedPaidWithTax(Order $order, OrderItem $item)
    {
        return max(0, $item->chargedTotal($order) - (int) $item->refund_total);
    }


}
