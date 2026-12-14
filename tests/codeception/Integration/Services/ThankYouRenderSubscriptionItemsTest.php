<?php

namespace Tests\Integration\Services;

use FluentCart\App\Models\Order;
use FluentCart\App\Models\Subscription;
use FluentCart\App\Services\Renderer\Receipt\ThankYouRender;
use lucatume\WPBrowser\TestCase\WPTestCase;
use Tests\Support\Factory\CustomerFactory;
use Tests\Support\Factory\OrderFactory;
use Tests\Support\Factory\ProductFactory;
use Tests\Support\Factory\SubscriptionFactory;

/**
 * The renewal line under each subscription on the thank-you receipt matches
 * how the subscription renews.
 */
class ThankYouRenderSubscriptionItemsTest extends WPTestCase
{
    public function test_an_automatic_subscription_says_it_auto_renews()
    {
        $html = $this->renderFor([]);

        $this->assertStringContainsString('Auto renews on', $html);
    }

    public function test_a_manual_subscription_says_when_the_next_payment_is_due()
    {
        $html = $this->renderFor(['collection_method' => 'manual']);

        $this->assertStringContainsString('Next payment due on', $html);
        $this->assertStringNotContainsString('Auto renews on', $html);
    }

    private function renderFor(array $subscriptionAttributes): string
    {
        // Rows left by earlier tests can share a reused parent_order_id.
        Subscription::query()->delete();

        $customer = (new CustomerFactory())->create();
        $order = (new OrderFactory())->create(['customer_id' => $customer->id]);
        $product = (new ProductFactory())
            ->withVariantAttributes(['payment_type' => 'subscription'])
            ->create();

        (new SubscriptionFactory())->create(array_merge([
            'customer_id'       => $customer->id,
            'parent_order_id'   => $order->id,
            'product_id'        => $product->ID,
            'variation_id'      => $product->variants->first()->id,
            'item_name'         => 'Receipt Plan',
            'next_billing_date' => '2028-10-14 07:08:00',
        ], $subscriptionAttributes));

        ob_start();
        (new ThankYouRender(['order' => Order::query()->find($order->id)]))->renderSubscriptionItems();

        return (string) ob_get_clean();
    }
}
