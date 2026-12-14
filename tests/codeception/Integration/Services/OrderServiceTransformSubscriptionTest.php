<?php

namespace Tests\Integration\Services;

use FluentCart\App\Helpers\Status;
use FluentCart\App\Models\Subscription;
use FluentCart\App\Services\OrderService;
use FluentCart\Framework\Support\Arr;
use lucatume\WPBrowser\TestCase\WPTestCase;
use Tests\Support\Factory\CustomerFactory;
use Tests\Support\Factory\OrderFactory;
use Tests\Support\Factory\ProductFactory;
use Tests\Support\Factory\SubscriptionFactory;

/**
 * The portal subscription list needs the scheduled-cancel state to hide the renewal date.
 */
class OrderServiceTransformSubscriptionTest extends WPTestCase
{
    public function test_the_list_data_says_whether_a_cancel_is_scheduled()
    {
        $cancelAt = gmdate('Y-m-d H:i:s', strtotime('+1 year'));
        $scheduled = $this->makeSubscription(['canceled_at' => $cancelAt]);
        $renewing = $this->makeSubscription(['canceled_at' => null]);

        $this->assertTrue(Arr::get(OrderService::transformSubscription($scheduled), 'cancel_scheduled'));
        $this->assertFalse(Arr::get(OrderService::transformSubscription($renewing), 'cancel_scheduled'));
        $this->assertSame($cancelAt, Arr::get(OrderService::transformSubscription($scheduled), 'access_valid_until'));
        $this->assertNull(Arr::get(OrderService::transformSubscription($renewing), 'access_valid_until'));
    }

    public function test_a_canceled_subscription_without_a_stored_date_shows_the_access_end_from_its_last_payment()
    {
        $paidAt = gmdate('Y-m-d H:i:s', strtotime('-5 days'));
        $canceled = $this->makeSubscription([
            'status'            => Status::SUBSCRIPTION_CANCELED,
            'billing_interval'  => 'monthly',
            'next_billing_date' => null,
        ], ['payment_status' => Status::PAYMENT_PAID, 'completed_at' => $paidAt]);

        $accessValidUntil = Arr::get(OrderService::transformSubscription($canceled), 'access_valid_until');

        $this->assertNotNull($accessValidUntil);
        $this->assertGreaterThan(time(), strtotime($accessValidUntil));
    }

    private function makeSubscription(array $attributes, array $orderAttributes = []): Subscription
    {
        $customer = (new CustomerFactory())->create();
        $order = (new OrderFactory())->create(array_merge(['customer_id' => $customer->id], $orderAttributes));
        $product = (new ProductFactory())
            ->withVariantAttributes(['payment_type' => 'subscription'])
            ->create();

        return (new SubscriptionFactory())->create(array_merge([
            'customer_id'       => $customer->id,
            'parent_order_id'   => $order->id,
            'product_id'        => $product->ID,
            'variation_id'      => $product->variants->first()->id,
            'status'            => Status::SUBSCRIPTION_ACTIVE,
            'next_billing_date' => gmdate('Y-m-d H:i:s', strtotime('+6 months')),
        ], $attributes));
    }
}
