<?php

namespace Tests\Integration\Database;

use FluentCart\App\Helpers\Status;
use FluentCart\App\Models\Subscription;
use FluentCart\App\Services\Reminders\SubscriptionReminderService;
use FluentCart\App\Services\Report\SubscriptionReportService;
use FluentCart\Database\DataBackfills;
use Tests\Support\DatabaseTestCase;
use Tests\Support\Factory\CustomerFactory;
use Tests\Support\Factory\OrderFactory;
use Tests\Support\Factory\ProductFactory;
use Tests\Support\Factory\SubscriptionFactory;
use Tests\Support\Traits\ConfiguresStoreOrderMode;

// Paddle saves a real period-end cancel as canceled, so a live Paddle row with a future
// canceled_at is a cancel undone before an upgrade that never cleared the date.
class PaddleStaleCancelDateBackfillTest extends DatabaseTestCase
{
    use ConfiguresStoreOrderMode;

    private const SLUG = 'paddle_stale_cancel_date';

    protected function setUp(): void
    {
        parent::setUp();

        // The report aggregates the whole table, so rows from other suites would shift its counts
        Subscription::query()->delete();
        $this->setStoreOrderMode('live');

        $option = (array) fluent_cart_get_option('_db_migrations', [], false);
        unset($option['backfills'][self::SLUG]);
        fluent_cart_update_option('_db_migrations', $option);
    }

    public function test_a_stale_paddle_cancel_date_is_cleared_and_renewals_come_back(): void
    {
        $stale = $this->liveSubscription('paddle', Status::SUBSCRIPTION_ACTIVE);

        $before = SubscriptionReportService::make()->getFutureRenewals([]);
        $this->assertTrue($stale->isCancelScheduled(), 'Setup: the stale date reads as a scheduled cancel');
        $this->assertFalse($this->remindable($stale), 'Setup: the stale date blocks reminders');
        $this->assertSame(0, $before['totalRenewals'], 'Setup: the stale date stops the projection');
        $this->assertSame(1, $before['wont_renew']['count'], 'Setup: the stale date counts in Won\'t Renew');

        DataBackfills::processPending();

        $fresh = Subscription::find($stale->id);
        $after = SubscriptionReportService::make()->getFutureRenewals([]);
        $this->assertNull($fresh->canceled_at, 'The stale cancel date is cleared');
        $this->assertSame(Status::SUBSCRIPTION_ACTIVE, $fresh->status, 'The status is left alone');
        $this->assertFalse($fresh->isCancelScheduled(), 'The cancellation label is gone');
        $this->assertTrue($this->remindable($fresh), 'Renewal reminders apply again');
        $this->assertGreaterThan(0, $after['totalRenewals'], 'Renewals are projected again');
        $this->assertSame(0, $after['wont_renew']['count'], 'It leaves Won\'t Renew');
        $this->assertNotContains(self::SLUG, DataBackfills::getPending(), 'The backfill completes');
    }

    public function test_a_genuine_scheduled_cancel_keeps_its_date(): void
    {
        $paddle = $this->liveSubscription('paddle', Status::SUBSCRIPTION_CANCELED);
        $managed = $this->liveSubscription('stripe_managed_payments', Status::SUBSCRIPTION_ACTIVE);

        DataBackfills::processPending();

        $paddleFresh = Subscription::find($paddle->id);
        $managedFresh = Subscription::find($managed->id);
        $report = SubscriptionReportService::make()->getFutureRenewals([]);
        $this->assertSame($paddle->canceled_at, $paddleFresh->canceled_at, 'A canceled Paddle row keeps its period-end date');
        $this->assertSame($managed->canceled_at, $managedFresh->canceled_at, 'Another gateway\'s live scheduled cancel keeps its date');
        $this->assertTrue($managedFresh->isCancelScheduled(), 'It still shows as canceling');
        $this->assertFalse($this->remindable($managedFresh), 'It still gets no renewal reminder');
        $this->assertSame(0, $report['totalRenewals'], 'Neither projects a renewal');
        $this->assertSame(2, $report['wont_renew']['count'], 'Both count in Won\'t Renew');
    }

    private function liveSubscription(string $method, string $status): Subscription
    {
        $customer = (new CustomerFactory())->create();
        $product = (new ProductFactory())->withVariantAttributes(['payment_type' => 'subscription'])->create();
        $order = (new OrderFactory())->create([
            'customer_id' => $customer->id,
            'type'        => Status::ORDER_TYPE_SUBSCRIPTION,
        ]);
        $periodEnd = gmdate('Y-m-d H:i:s', time() + 10 * DAY_IN_SECONDS);

        return (new SubscriptionFactory())->create([
            'customer_id'            => $customer->id,
            'parent_order_id'        => $order->id,
            'product_id'             => $product->ID,
            'variation_id'           => $product->variants->first()->id,
            'current_payment_method' => $method,
            'status'                 => $status,
            'next_billing_date'      => $periodEnd,
            'canceled_at'            => $periodEnd,
        ]);
    }

    private function remindable(Subscription $subscription): bool
    {
        $method = new \ReflectionMethod(SubscriptionReminderService::class, 'isEligible');
        $method->setAccessible(true);

        return $method->invoke(new SubscriptionReminderService(), $subscription);
    }
}
