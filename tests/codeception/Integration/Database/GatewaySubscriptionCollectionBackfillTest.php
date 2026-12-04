<?php

namespace Tests\Integration\Database;

use FluentCart\App\Helpers\Status;
use FluentCart\App\Models\Subscription;
use FluentCart\Database\DataBackfills;
use Tests\Support\DatabaseTestCase;
use Tests\Support\Factory\CustomerFactory;
use Tests\Support\Factory\OrderFactory;
use Tests\Support\Factory\ProductFactory;
use Tests\Support\Factory\SubscriptionFactory;
use Tests\Support\Traits\HealsCommittedRows;

// A system subscription that holds a live Stripe or PayPal subscription is billed twice:
// by the gateway and by FluentCart's renewal engine.
class GatewaySubscriptionCollectionBackfillTest extends DatabaseTestCase
{
    use HealsCommittedRows;

    private const SLUG = 'gateway_subscription_collection_repair';
    private const REPORT = '_fluent_cart_gateway_sub_collection_report';

    protected function setUp(): void
    {
        parent::setUp();

        Subscription::query()->delete();
        fluent_cart_update_option(self::REPORT, []);

        $option = (array) fluent_cart_get_option('_db_migrations', [], false);
        unset($option['backfills'][self::SLUG]);
        fluent_cart_update_option('_db_migrations', $option);

        $this->captureRowWatermarks();
    }

    protected function tearDown(): void
    {
        $this->healCommittedRows();
        parent::tearDown();
    }

    public function test_live_system_stripe_and_paypal_subscriptions_become_automatic(): void
    {
        $stripe = $this->subscription('stripe', 'system', 'sub_1PqWooMigrated');
        $paypal = $this->subscription('paypal', 'system', 'I-8XK2WOO0MIGR', Status::SUBSCRIPTION_TRIALING);
        $pastDue = $this->subscription('stripe', 'system', 'sub_1PqPastDue', Status::SUBSCRIPTION_PAST_DUE);
        $expired = $this->subscription('paypal', 'system', 'I-EXPIRED0MIGR', Status::SUBSCRIPTION_EXPIRED);

        DataBackfills::processPending();

        foreach ([$stripe, $paypal, $pastDue, $expired] as $sub) {
            $fresh = Subscription::find($sub->id);
            $this->assertSame('automatic', $fresh->collection_method, 'The gateway now bills it');
            $this->assertSame($sub->vendor_subscription_id, $fresh->vendor_subscription_id, 'The gateway subscription id is kept');
            $this->assertSame($sub->status, $fresh->status, 'The status is kept');
        }

        $this->assertSame([(int) $stripe->id, (int) $paypal->id, (int) $pastDue->id, (int) $expired->id], $this->reportIds(), 'The report lists all four');
        $this->assertNotContains(self::SLUG, DataBackfills::getPending(), 'The backfill completes');
    }

    public function test_other_rows_are_left_alone(): void
    {
        $untouched = [
            'a canceled subscription'             => $this->subscription('stripe', 'system', 'sub_1PqCanceled', Status::SUBSCRIPTION_CANCELED),
            'a WooCommerce numeric id'            => $this->subscription('stripe', 'system', '4521'),
            'a Stripe id without the sub_ prefix' => $this->subscription('stripe', 'system', 'sub1PqWoo'),
            'no gateway id'                       => $this->subscription('stripe', 'system', null),
            'a PayPal id on a Stripe row'         => $this->subscription('stripe', 'system', 'I-8XK2WOO0MIGR'),
            'a Stripe id on a PayPal row'         => $this->subscription('paypal', 'system', 'sub_1PqOnPayPal'),
            'another gateway with a sub_ id'      => $this->subscription('paddle', 'system', 'sub_01hpaddle'),
            'a manual subscription'               => $this->subscription('stripe', 'manual', 'sub_1PqManual'),
            'an automatic subscription'           => $this->subscription('paypal', 'automatic', 'I-ALREADYAUTO'),
        ];

        DataBackfills::processPending();

        foreach ($untouched as $label => $sub) {
            $this->assertSame($sub->collection_method, Subscription::find($sub->id)->collection_method, ucfirst($label) . ' keeps its collection method');
        }
        $this->assertSame([], $this->reportIds(), 'The report is empty');
        $this->assertNotContains(self::SLUG, DataBackfills::getPending(), 'The backfill completes');
    }

    private function subscription(string $method, string $collection, $vendorId, string $status = Status::SUBSCRIPTION_ACTIVE): Subscription
    {
        $product = (new ProductFactory())->withVariantAttributes(['payment_type' => 'subscription'])->create();
        $parent = (new OrderFactory())->create([
            'customer_id'    => (new CustomerFactory())->create()->id,
            'type'           => Status::ORDER_TYPE_SUBSCRIPTION,
            'payment_status' => Status::PAYMENT_PAID,
            'payment_method' => $method,
        ]);

        return (new SubscriptionFactory())->create([
            'customer_id'            => $parent->customer_id,
            'parent_order_id'        => $parent->id,
            'product_id'             => $product->ID,
            'variation_id'           => $product->variants->first()->id,
            'current_payment_method' => $method,
            'collection_method'      => $collection,
            'vendor_subscription_id' => $vendorId,
            'status'                 => $status,
            'next_billing_date'      => gmdate('Y-m-d H:i:s', time() + 10 * DAY_IN_SECONDS),
        ]);
    }

    private function reportIds(): array
    {
        return array_map('intval', (array) (fluent_cart_get_option(self::REPORT, [], false)['moved_ids'] ?? []));
    }
}
