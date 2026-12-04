<?php

namespace Tests\Integration\Modules\PaymentMethods;

use FluentCart\App\Helpers\Helper;
use FluentCart\App\Helpers\Status;
use FluentCart\App\Models\Activity;
use FluentCart\App\Models\Order;
use FluentCart\App\Models\OrderTransaction;
use FluentCart\App\Models\Subscription;
use FluentCart\App\Modules\PaymentMethods\PayPalGateway\IPN;
use FluentCart\App\Modules\Subscriptions\Services\SubscriptionManagementMode;
use Tests\Support\DatabaseTestCase;
use Tests\Support\Factory\OrderItemFactory;
use Tests\Support\Factory\OrderTransactionFactory;
use Tests\Support\Traits\BuildsSubscriptions;
use Tests\Support\Traits\MocksPayPalHttp;

/**
 * A sale on a PayPal subscription the row no longer uses (its cancel failed)
 * is money PayPal already took: log it for a manual refund, record nothing.
 */
class PayPalReplacedSubscriptionPaymentTest extends DatabaseTestCase
{
    use BuildsSubscriptions;
    use MocksPayPalHttp;

    private const LOG_TITLE = 'PayPal charged an old subscription';

    public function setUp(): void
    {
        parent::setUp();
        $this->installPayPalHttpMock();
    }

    public function tearDown(): void
    {
        $this->removePayPalHttpMock();
        parent::tearDown();
    }

    private function buildPayPalSubscription(array $overrides = []): Subscription
    {
        [, $product, $order, $subscription] = $this->buildSubscriptionChain(array_merge([
            'status'                 => Status::SUBSCRIPTION_ACTIVE,
            'current_payment_method' => 'paypal',
            'vendor_subscription_id' => 'I-NEW',
            'vendor_plan_id'         => 'P-TESTPLAN',
            'billing_interval'       => 'yearly',
            'recurring_amount'       => Helper::toCent(77.40),
            'recurring_total'        => Helper::toCent(77.40),
        ], $overrides), [], [
            'payment_method' => 'paypal',
            'mode'           => 'test',
            'status'         => Status::ORDER_COMPLETED,
            'payment_status' => Status::PAYMENT_PAID,
            'subtotal'       => Helper::toCent(77.40),
            'total_amount'   => Helper::toCent(77.40),
            'total_paid'     => Helper::toCent(77.40),
        ]);

        $variant = $product->variants->first();
        (new OrderItemFactory())->create($order->id, [
            'post_id'      => $product->ID,
            'object_id'    => $variant->id,
            'payment_type' => Status::ORDER_TYPE_SUBSCRIPTION,
            'unit_price'   => Helper::toCent(77.40),
            'subtotal'     => Helper::toCent(77.40),
            'line_total'   => Helper::toCent(77.40),
        ]);

        (new OrderTransactionFactory())->create($order->id, [
            'subscription_id'     => $subscription->id,
            'payment_method'      => 'paypal',
            'payment_method_type' => 'PayPal',
            'transaction_type'    => Status::TRANSACTION_TYPE_CHARGE,
            'status'              => Status::TRANSACTION_SUCCEEDED,
            'total'               => Helper::toCent(77.40),
            'vendor_charge_id'    => 'SALE-FIRST',
        ]);

        return Subscription::query()->find($subscription->id);
    }

    // Transactions route first: its URL also contains the subscription-detail fragment.
    private function scriptRemote(string $vendorId, string $saleId): void
    {
        $this->scriptPayPal($vendorId . '/transactions', 200, ['transactions' => [
            $this->remoteSale('SALE-FIRST', '2025-08-11T18:26:00Z'),
            $this->remoteSale($saleId, '2026-08-11T18:26:00Z'),
        ]]);
        $this->scriptPayPal('billing/subscriptions/' . $vendorId, 200, [
            'id'           => $vendorId,
            'status'       => 'ACTIVE',
            'plan_id'      => 'P-TESTPLAN',
            'start_time'   => '2025-08-11T18:26:00Z',
            'subscriber'   => ['payer_id' => 'PAYER-TEST-1'],
            'billing_info' => ['next_billing_time' => '2027-08-11T10:00:00Z'],
        ]);
    }

    private function remoteSale(string $id, string $time): array
    {
        return [
            'id'                    => $id,
            'status'                => 'COMPLETED',
            'time'                  => $time,
            'amount_with_breakdown' => ['gross_amount' => ['value' => '77.40', 'currency_code' => 'USD']],
        ];
    }

    private function sale(Subscription $subscription, string $vendorId, string $saleId): array
    {
        return [
            'vendor_subscription_id' => $vendorId,
            'charge'                 => [
                'id'     => $saleId,
                'custom' => $subscription->uuid,
                'amount' => ['total' => '77.40', 'currency' => 'USD'],
            ],
        ];
    }

    private function chargeLogs(Subscription $subscription)
    {
        return Activity::query()
            ->where('module_name', 'subscription')
            ->where('module_id', $subscription->id)
            ->where('title', self::LOG_TITLE)
            ->get();
    }

    private function assertLoggedOnceAndNotRecorded(Subscription $subscription, string $oldVendorId, string $saleId): void
    {
        $orders = Order::query()->count();
        $billCount = (int) $subscription->bill_count;

        $this->assertFalse((new IPN())->processRecurringPaymentReceived($this->sale($subscription, $oldVendorId, $saleId)));
        $this->assertFalse((new IPN())->processRecurringPaymentReceived($this->sale($subscription, $oldVendorId, $saleId)));

        $this->assertFalse(OrderTransaction::query()->where('vendor_charge_id', $saleId)->exists(), 'no renewal transaction');
        $this->assertSame($orders, Order::query()->count(), 'no renewal order');
        $this->assertSame($billCount, (int) Subscription::query()->find($subscription->id)->bill_count);

        $logs = $this->chargeLogs($subscription);
        $this->assertCount(1, $logs, 'a redelivery must not log again');
        $this->assertSame('error', $logs[0]->status);
        $this->assertStringContainsString($saleId, $logs[0]->content);
        $this->assertStringContainsString('77.40', $logs[0]->content);
        $this->assertStringContainsString('https://www.sandbox.paypal.com/billing/subscriptions/' . $oldVendorId, $logs[0]->content);
    }

    public function test_sale_of_old_subscription_after_store_billing_conversion_logs_and_records_nothing(): void
    {
        $subscription = $this->buildPayPalSubscription(['vendor_subscription_id' => null, 'collection_method' => 'system']);
        SubscriptionManagementMode::rememberReplacedVendorId($subscription, 'I-OLD');
        $this->scriptRemote('I-OLD', 'SALE-OLD-2');

        $this->assertLoggedOnceAndNotRecorded($subscription, 'I-OLD', 'SALE-OLD-2');
        $this->assertNull(Subscription::query()->find($subscription->id)->vendor_subscription_id, 'the old id must not be linked back');
    }

    public function test_sale_of_old_paypal_subscription_after_switch_to_stripe_logs_and_records_nothing(): void
    {
        $subscription = $this->buildPayPalSubscription(['current_payment_method' => 'stripe', 'vendor_subscription_id' => 'sub_NEW']);
        $this->assertInstanceOf(\WP_Error::class, $subscription->cancelReplacedVendorSubscription('paypal', 'I-OLD', 'test'));
        $this->scriptRemote('I-OLD', 'SALE-OLD-2');

        $this->assertLoggedOnceAndNotRecorded($subscription, 'I-OLD', 'SALE-OLD-2');
    }

    // A manual sub paying through a new PayPal subscription stays non-PayPal until activation.
    public function test_sale_of_new_paypal_subscription_before_conversion_logs_nothing(): void
    {
        $subscription = $this->buildPayPalSubscription([
            'current_payment_method' => 'stripe',
            'collection_method'      => 'manual',
            'vendor_subscription_id' => null,
        ]);
        $this->scriptRemote('I-NEW', 'SALE-NEW-1');

        $this->assertFalse((new IPN())->processRecurringPaymentReceived($this->sale($subscription, 'I-NEW', 'SALE-NEW-1')));

        $this->assertCount(0, $this->chargeLogs($subscription));
    }

    public function test_sale_of_old_subscription_after_paypal_switch_with_failed_cancel_logs_and_records_nothing(): void
    {
        $subscription = $this->buildPayPalSubscription();
        $this->assertInstanceOf(\WP_Error::class, $subscription->cancelReplacedVendorSubscription('paypal', 'I-OLD', 'test'));
        $this->scriptRemote('I-OLD', 'SALE-OLD-2');

        $this->assertLoggedOnceAndNotRecorded($subscription, 'I-OLD', 'SALE-OLD-2');
    }

    public function test_redelivered_sale_recorded_before_replacement_logs_nothing(): void
    {
        $subscription = $this->buildPayPalSubscription();
        $this->assertInstanceOf(\WP_Error::class, $subscription->cancelReplacedVendorSubscription('paypal', 'I-OLD', 'test'));
        $this->scriptRemote('I-OLD', 'SALE-OLD-2');

        (new IPN())->processRecurringPaymentReceived($this->sale($subscription, 'I-OLD', 'SALE-FIRST'));

        $this->assertSame(1, OrderTransaction::query()->where('vendor_charge_id', 'SALE-FIRST')->count());
        $this->assertCount(0, $this->chargeLogs($subscription));
    }

    public function test_failed_log_releases_the_sale_claim(): void
    {
        $subscription = $this->buildPayPalSubscription(['vendor_subscription_id' => null, 'collection_method' => 'system']);
        SubscriptionManagementMode::rememberReplacedVendorId($subscription, 'I-OLD');
        $this->scriptRemote('I-OLD', 'SALE-OLD-2');

        $throwing = function () {
            throw new \RuntimeException('test cause');
        };
        add_filter('fluent_cart/subscription/url_paypal', $throwing, 1);
        try {
            (new IPN())->processRecurringPaymentReceived($this->sale($subscription, 'I-OLD', 'SALE-OLD-2'));
            $this->fail('the throw must reach the webhook');
        } catch (\RuntimeException $e) {
            $this->assertSame('test cause', $e->getMessage());
        } finally {
            remove_filter('fluent_cart/subscription/url_paypal', $throwing, 1);
        }

        $this->assertFalse((new IPN())->processRecurringPaymentReceived($this->sale($subscription, 'I-OLD', 'SALE-OLD-2')));

        $this->assertCount(1, $this->chargeLogs($subscription), 'the redelivery must log');
    }

    public function test_sale_of_current_subscription_still_records_renewal(): void
    {
        $subscription = $this->buildPayPalSubscription();
        SubscriptionManagementMode::rememberReplacedVendorId($subscription, 'I-OLD');
        $this->scriptRemote('I-NEW', 'SALE-NEW-2');

        $this->assertTrue((new IPN())->processRecurringPaymentReceived($this->sale($subscription, 'I-NEW', 'SALE-NEW-2')));

        $this->assertTrue(OrderTransaction::query()->where('vendor_charge_id', 'SALE-NEW-2')->exists());
        $this->assertCount(0, $this->chargeLogs($subscription));
    }

    public function test_first_sale_of_unlinked_subscription_links_and_records_renewal(): void
    {
        $subscription = $this->buildPayPalSubscription(['vendor_subscription_id' => null]);
        SubscriptionManagementMode::rememberReplacedVendorId($subscription, 'I-OLD');
        $this->scriptRemote('I-NEW', 'SALE-NEW-2');

        $this->assertTrue((new IPN())->processRecurringPaymentReceived($this->sale($subscription, 'I-NEW', 'SALE-NEW-2')));

        $this->assertSame('I-NEW', Subscription::query()->find($subscription->id)->vendor_subscription_id);
        $this->assertTrue(OrderTransaction::query()->where('vendor_charge_id', 'SALE-NEW-2')->exists());
        $this->assertCount(0, $this->chargeLogs($subscription));
    }
}
