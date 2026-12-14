<?php

namespace Tests\Integration\Helpers;

use FluentCart\App\Helpers\CheckoutProcessor;
use FluentCart\App\Models\Order;
use FluentCart\App\Models\Subscription;
use Tests\Support\DatabaseTestCase;
use Tests\Support\Factory\CustomerFactory;

/**
 * An order bump can put two subscription plans in one cart. Checkout must refuse
 * it, not create an order with no subscription that bills once.
 */
class CheckoutTwoSubscriptionsTest extends DatabaseTestCase
{
    public function test_two_subscription_items_are_refused(): void
    {
        $customer = (new CustomerFactory())->create();

        $processor = new CheckoutProcessor([$this->subscriptionItem(1), $this->subscriptionItem(2)], [
            'customer_id'    => $customer->id,
            'payment_method' => 'offline_payment',
        ]);
        $result = $processor->createDraftOrder();

        $this->assertInstanceOf(\WP_Error::class, $result);
        $this->assertSame('subscription_items_can_not_combined', $result->get_error_code());
        $this->assertSame(0, Order::query()->where('customer_id', $customer->id)->count());
        $this->assertSame(0, Subscription::query()->where('customer_id', $customer->id)->count());
    }

    public function test_one_subscription_item_still_creates_its_subscription(): void
    {
        $customer = (new CustomerFactory())->create();

        $processor = new CheckoutProcessor([$this->subscriptionItem(1)], [
            'customer_id'    => $customer->id,
            'payment_method' => 'offline_payment',
        ]);
        $result = $processor->createDraftOrder();

        $this->assertInstanceOf(Order::class, $result);
        $this->assertSame(1, Subscription::query()->where('parent_order_id', $result->id)->count());
    }

    private function subscriptionItem(int $variationId): array
    {
        return [
            'object_id'        => $variationId,
            'post_id'          => $variationId,
            'quantity'         => 1,
            'unit_price'       => 5000,
            'price'            => 5000,
            'subtotal'         => 5000,
            'line_total'       => 5000,
            'discount_total'   => 0,
            'coupon_discount'  => 0,
            'manual_discount'  => 0,
            'tax_amount'       => 0,
            'shipping_charge'  => 0,
            'cost'             => 0,
            'post_title'       => 'Plan ' . $variationId,
            'product_title'    => 'Plan ' . $variationId,
            'title'            => 'Monthly',
            'variation_title'  => 'Monthly',
            'fulfillment_type' => 'digital',
            'other_info'       => [
                'payment_type'    => 'subscription',
                'repeat_interval' => 'monthly',
                'times'           => 0,
                'trial_days'      => 0,
                'signup_fee'      => 0,
                'recurring_tax'   => 0,
            ],
        ];
    }
}
