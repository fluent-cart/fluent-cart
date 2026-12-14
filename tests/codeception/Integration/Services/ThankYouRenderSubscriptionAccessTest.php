<?php

namespace Tests\Integration\Services;

use FluentCart\App\Helpers\Status;
use FluentCart\App\Models\Order;
use FluentCart\App\Models\Subscription;
use FluentCart\App\Services\Renderer\Receipt\ThankYouRender;
use lucatume\WPBrowser\TestCase\WPTestCase;
use Tests\Support\Factory\CustomerFactory;
use Tests\Support\Factory\OrderFactory;
use Tests\Support\Factory\ProductFactory;
use Tests\Support\Factory\SubscriptionFactory;

/**
 * The thank-you receipt shows a renewal date only for a subscription that renews,
 * and the access end for one that stopped with paid time left.
 */
class ThankYouRenderSubscriptionAccessTest extends WPTestCase
{
    public function test_a_renewing_subscription_shows_its_renewal_date()
    {
        $html = $this->renderFor([]);

        $this->assertStringContainsString('Auto renews on', $html);
        $this->assertStringNotContainsString('Access valid until', $html);
    }

    public function test_a_canceled_or_paused_subscription_with_paid_time_left_shows_when_access_ends()
    {
        foreach ([Status::SUBSCRIPTION_CANCELED, Status::SUBSCRIPTION_PAUSED] as $status) {
            $html = $this->renderFor(['status' => $status]);

            $this->assertMatchesRegularExpression('/Access valid until[^<]*<bdi>[^<]*' . (gmdate('Y') + 1) . '/', $html, $status);
            $this->assertStringNotContainsString('Auto renews on', $html, $status);
        }
    }

    public function test_an_active_subscription_with_a_scheduled_cancel_shows_when_access_ends()
    {
        $html = $this->renderFor(['status' => Status::SUBSCRIPTION_ACTIVE, 'canceled_at' => $this->julyFirst(2)]);

        $this->assertMatchesRegularExpression('/Access valid until[^<]*<bdi>[^<]*' . (gmdate('Y') + 2) . '/', $html);
        $this->assertStringNotContainsString('Auto renews on', $html);
    }

    public function test_a_canceled_subscription_without_paid_time_left_shows_no_date()
    {
        $html = $this->renderFor(['status' => Status::SUBSCRIPTION_CANCELED, 'next_billing_date' => '2020-01-01 00:00:00']);

        $this->assertStringContainsString('Receipt Plan', $html, 'The plan is still listed');
        $this->assertStringNotContainsString('Auto renews on', $html);
        $this->assertStringNotContainsString('Access valid until', $html);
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
            'next_billing_date' => $this->julyFirst(1),
        ], $subscriptionAttributes));

        ob_start();
        (new ThankYouRender(['order' => Order::query()->find($order->id)]))->renderSubscriptionItems();

        return (string) ob_get_clean();
    }

    /**
     * A future date whose year no site timezone can shift.
     */
    private function julyFirst(int $yearsAhead): string
    {
        return (gmdate('Y') + $yearsAhead) . '-07-01 07:08:00';
    }
}
