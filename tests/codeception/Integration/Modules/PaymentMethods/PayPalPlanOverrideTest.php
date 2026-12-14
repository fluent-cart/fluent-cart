<?php

namespace Tests\Integration\Modules\PaymentMethods;

use FluentCart\App\Helpers\Status;
use FluentCart\App\Models\Order;
use FluentCart\App\Models\OrderTransaction;
use FluentCart\App\Models\Subscription;
use FluentCart\App\Modules\PaymentMethods\PayPalGateway\IPN;
use FluentCart\App\Modules\PaymentMethods\PayPalGateway\PayPalSubscriptions;
use FluentCart\App\Modules\PaymentMethods\PayPalGateway\Processor;
use Tests\Support\DatabaseTestCase;
use Tests\Support\Factory\OrderItemFactory;
use Tests\Support\Factory\OrderTransactionFactory;
use Tests\Support\Traits\BuildsSubscriptions;
use Tests\Support\Traits\MocksPayPalHttp;

/**
 * The browser creates the PayPal subscription, so a buyer can send an inline
 * plan that keeps the store's plan id but changes the price. PayPal marks such
 * a subscription with plan_overridden = true.
 */
class PayPalPlanOverrideTest extends DatabaseTestCase
{
    use BuildsSubscriptions;
    use MocksPayPalHttp;

    private string $vendorSubId;
    private string $saleId;

    public function setUp(): void
    {
        parent::setUp();
        $this->installPayPalHttpMock();

        // The suite database persists across tests and sale ids match globally.
        $uniq = strtoupper(substr(md5(uniqid('', true)), 0, 8));
        $this->vendorSubId = 'I-OVERRIDE' . $uniq;
        $this->saleId = 'SALE-OVERRIDE-' . $uniq;
    }

    public function tearDown(): void
    {
        $this->removePayPalHttpMock();
        parent::tearDown();
    }

    public function test_activation_refuses_a_subscription_with_an_overridden_plan(): void
    {
        [$subscription, , $transaction] = $this->buildPayPalSubscription(
            ['status' => Status::SUBSCRIPTION_PENDING],
            ['status' => Status::TRANSACTION_PENDING]
        );

        (new Processor())->activateSubscription(
            $this->payPalSubscriptionPayload(['plan_overridden' => true]),
            $transaction,
            $subscription
        );

        $this->assertSame(Status::SUBSCRIPTION_PENDING, Subscription::query()->find($subscription->id)->status);
        $this->assertSame(Status::TRANSACTION_PENDING, OrderTransaction::query()->find($transaction->id)->status);
    }

    public function test_activation_still_accepts_a_subscription_on_the_store_plan(): void
    {
        [$subscription, , $transaction] = $this->buildPayPalSubscription(
            ['status' => Status::SUBSCRIPTION_PENDING],
            ['status' => Status::TRANSACTION_PENDING]
        );

        (new Processor())->activateSubscription(
            $this->payPalSubscriptionPayload(['plan_overridden' => false]),
            $transaction,
            $subscription
        );

        $this->assertSame(Status::SUBSCRIPTION_ACTIVE, Subscription::query()->find($subscription->id)->status);
        $this->assertSame(Status::TRANSACTION_SUCCEEDED, OrderTransaction::query()->find($transaction->id)->status);
    }

    public function test_renewal_sale_on_an_overridden_plan_is_not_recorded(): void
    {
        [$subscription, $order] = $this->buildPayPalSubscription(
            ['status' => Status::SUBSCRIPTION_ACTIVE],
            ['status' => Status::TRANSACTION_SUCCEEDED, 'vendor_charge_id' => $this->saleId . '-FIRST']
        );

        $this->scriptPayPal('billing/subscriptions/' . $this->vendorSubId, 200, $this->payPalSubscriptionPayload([
            'plan_overridden' => true
        ]));

        $this->assertFalse((new IPN())->processRecurringPaymentReceived([
            'vendor_subscription_id' => $this->vendorSubId,
            'charge'                 => [
                'id'     => $this->saleId,
                'custom' => $subscription->uuid,
                'amount' => ['total' => '0.01'],
            ],
        ]));

        $this->assertSame(0, Order::query()
            ->where('parent_id', $order->id)
            ->where('type', Status::ORDER_TYPE_RENEWAL)
            ->count());
        $this->assertFalse(OrderTransaction::query()->where('vendor_charge_id', $this->saleId)->exists());
    }

    public function test_renewal_sale_is_not_recorded_when_the_paypal_subscription_cannot_be_fetched(): void
    {
        [$subscription, $order] = $this->buildPayPalSubscription(
            ['status' => Status::SUBSCRIPTION_ACTIVE],
            ['status' => Status::TRANSACTION_SUCCEEDED, 'vendor_charge_id' => $this->saleId . '-FIRST']
        );

        $this->scriptPayPal('billing/subscriptions/' . $this->vendorSubId, 500, [
            'name'    => 'INTERNAL_SERVICE_ERROR',
            'message' => 'subscription unavailable',
        ]);

        $status = $this->deliverSaleWebhook($subscription, '0.01');

        $this->assertSame(500, $status, 'PayPal must deliver the webhook again');
        $this->assertSame(0, Order::query()
            ->where('parent_id', $order->id)
            ->where('type', Status::ORDER_TYPE_RENEWAL)
            ->count());
        $this->assertFalse(OrderTransaction::query()->where('vendor_charge_id', $this->saleId)->exists());
    }

    public function test_renewal_sale_is_acknowledged_unrecorded_when_paypal_says_the_subscription_does_not_exist(): void
    {
        [$subscription, $order] = $this->buildPayPalSubscription(
            ['status' => Status::SUBSCRIPTION_ACTIVE],
            ['status' => Status::TRANSACTION_SUCCEEDED, 'vendor_charge_id' => $this->saleId . '-FIRST']
        );

        $this->scriptPayPal('billing/subscriptions/' . $this->vendorSubId, 404, [
            'name'    => 'RESOURCE_NOT_FOUND',
            'message' => 'The specified resource does not exist.',
        ]);

        $this->assertSame(200, $this->deliverSaleWebhook($subscription, '0.01'), 'a redelivery cannot fix a missing subscription');
        $this->assertSame(0, Order::query()
            ->where('parent_id', $order->id)
            ->where('type', Status::ORDER_TYPE_RENEWAL)
            ->count());
        $this->assertFalse(OrderTransaction::query()->where('vendor_charge_id', $this->saleId)->exists());
    }

    public function test_first_sale_webhook_does_not_confirm_the_order_on_an_overridden_plan(): void
    {
        [$subscription, $order, $transaction] = $this->buildPayPalSubscription(
            ['status' => Status::SUBSCRIPTION_INTENDED],
            ['status' => Status::TRANSACTION_PENDING]
        );

        $this->scriptPayPal('billing/subscriptions/' . $this->vendorSubId, 200, $this->payPalSubscriptionPayload([
            'plan_overridden' => true
        ]));

        $this->assertSame(200, $this->deliverSaleWebhook($subscription, '10.00'));

        $this->assertSame(Status::TRANSACTION_PENDING, OrderTransaction::query()->find($transaction->id)->status);
        $this->assertNotSame(Status::PAYMENT_PAID, Order::query()->find($order->id)->payment_status);
        $this->assertSame(Status::SUBSCRIPTION_INTENDED, Subscription::query()->find($subscription->id)->status);
    }

    /**
     * @dataProvider plansTheStoreDidNotSave
     */
    public function test_first_sale_webhook_does_not_confirm_the_order_on_a_plan_the_store_did_not_save(string $savedPlanId): void
    {
        [$subscription, $order, $transaction] = $this->buildPayPalSubscription(
            ['status' => Status::SUBSCRIPTION_INTENDED, 'vendor_plan_id' => $savedPlanId, 'vendor_subscription_id' => ''],
            ['status' => Status::TRANSACTION_PENDING]
        );

        $this->scriptPayPal('billing/subscriptions/' . $this->vendorSubId, 200, $this->payPalSubscriptionPayload([
            'plan_id' => 'P-BUYERPLAN'
        ]));

        $this->assertSame(200, $this->deliverSaleWebhook($subscription, '10.00'));

        $this->assertSame(Status::TRANSACTION_PENDING, OrderTransaction::query()->find($transaction->id)->status);
        $this->assertNotSame(Status::PAYMENT_PAID, Order::query()->find($order->id)->payment_status);
        $this->assertSame(Status::SUBSCRIPTION_INTENDED, Subscription::query()->find($subscription->id)->status);
    }

    /**
     * @dataProvider plansTheStoreDidNotSave
     */
    public function test_activation_refuses_a_subscription_on_a_plan_the_store_did_not_save(string $savedPlanId): void
    {
        [$subscription, , $transaction] = $this->buildPayPalSubscription(
            ['status' => Status::SUBSCRIPTION_PENDING, 'vendor_plan_id' => $savedPlanId, 'vendor_subscription_id' => ''],
            ['status' => Status::TRANSACTION_PENDING]
        );

        (new Processor())->activateSubscription(
            $this->payPalSubscriptionPayload(['plan_id' => 'P-BUYERPLAN']),
            $transaction,
            $subscription
        );

        $this->assertSame(Status::SUBSCRIPTION_PENDING, Subscription::query()->find($subscription->id)->status);
        $this->assertSame(Status::TRANSACTION_PENDING, OrderTransaction::query()->find($transaction->id)->status);
    }

    public function test_activation_still_accepts_a_tied_subscription_with_no_plan_saved(): void
    {
        [$subscription, , $transaction] = $this->buildPayPalSubscription(
            ['status' => Status::SUBSCRIPTION_PENDING, 'vendor_plan_id' => ''],
            ['status' => Status::TRANSACTION_PENDING]
        );

        (new Processor())->activateSubscription($this->payPalSubscriptionPayload([]), $transaction, $subscription);

        $this->assertSame(Status::SUBSCRIPTION_ACTIVE, Subscription::query()->find($subscription->id)->status);
    }

    public function test_activation_refuses_a_tied_subscription_on_another_plan(): void
    {
        [$subscription, , $transaction] = $this->buildPayPalSubscription(
            ['status' => Status::SUBSCRIPTION_PENDING],
            ['status' => Status::TRANSACTION_PENDING]
        );

        (new Processor())->activateSubscription(
            $this->payPalSubscriptionPayload(['plan_id' => 'P-BUYERPLAN']),
            $transaction,
            $subscription
        );

        $this->assertSame(Status::SUBSCRIPTION_PENDING, Subscription::query()->find($subscription->id)->status);
    }

    public function plansTheStoreDidNotSave(): array
    {
        return [
            'another plan saved' => ['P-STOREPLAN'],
            'no plan saved'      => [''],
        ];
    }

    public function test_first_sale_webhook_waits_when_the_paypal_subscription_cannot_be_fetched(): void
    {
        [$subscription, $order, $transaction] = $this->buildPayPalSubscription(
            ['status' => Status::SUBSCRIPTION_INTENDED],
            ['status' => Status::TRANSACTION_PENDING]
        );

        $this->scriptPayPal('billing/subscriptions/' . $this->vendorSubId, 500, [
            'name'    => 'INTERNAL_SERVICE_ERROR',
            'message' => 'subscription unavailable',
        ]);

        $this->assertSame(500, $this->deliverSaleWebhook($subscription, '10.00'), 'PayPal must deliver the webhook again');

        $this->assertSame(Status::TRANSACTION_PENDING, OrderTransaction::query()->find($transaction->id)->status);
        $this->assertNotSame(Status::PAYMENT_PAID, Order::query()->find($order->id)->payment_status);
    }

    public function test_first_sale_webhook_still_confirms_and_activates_on_the_store_plan(): void
    {
        [$subscription, $order, $transaction] = $this->buildPayPalSubscription(
            ['status' => Status::SUBSCRIPTION_INTENDED],
            ['status' => Status::TRANSACTION_PENDING]
        );

        $this->scriptPayPal('billing/subscriptions/' . $this->vendorSubId, 200, $this->payPalSubscriptionPayload([
            'plan_overridden' => false
        ]));

        $this->assertSame(200, $this->deliverSaleWebhook($subscription, '10.00'));

        $this->assertSame(Status::TRANSACTION_SUCCEEDED, OrderTransaction::query()->find($transaction->id)->status);
        $this->assertSame(Status::PAYMENT_PAID, Order::query()->find($order->id)->payment_status);
        $this->assertSame(Status::SUBSCRIPTION_ACTIVE, Subscription::query()->find($subscription->id)->status);
    }

    public function test_resync_does_not_record_sales_on_an_overridden_plan(): void
    {
        [$subscription, $order] = $this->buildPayPalSubscription(
            ['status' => Status::SUBSCRIPTION_ACTIVE],
            ['status' => Status::TRANSACTION_SUCCEEDED, 'vendor_charge_id' => $this->saleId . '-FIRST']
        );

        $sale = function (string $id, string $time, string $amount) {
            return [
                'id'                    => $id,
                'status'                => 'COMPLETED',
                'time'                  => $time,
                'amount_with_breakdown' => ['gross_amount' => ['value' => $amount, 'currency_code' => 'USD']],
            ];
        };

        $this->scriptPayPal($this->vendorSubId . '/transactions', 200, ['transactions' => [
            $sale($this->saleId . '-FIRST', '2026-01-05T10:00:00Z', '10.00'),
            $sale($this->saleId, '2027-01-05T10:00:00Z', '0.01'),
        ]]);

        $result = (new PayPalSubscriptions())->reSyncSubscriptionFromRemote(
            Subscription::query()->find($subscription->id),
            $this->payPalSubscriptionPayload(['plan_overridden' => true])
        );

        $this->assertWPError($result);
        $this->assertSame(0, Order::query()
            ->where('parent_id', $order->id)
            ->where('type', Status::ORDER_TYPE_RENEWAL)
            ->count());
        $this->assertFalse(OrderTransaction::query()->where('vendor_charge_id', $this->saleId)->exists());
    }

    private function deliverSaleWebhook(Subscription $subscription, string $amount): int
    {
        add_filter('fluent_cart/payments/paypal/verify_webhook', '__return_false');
        (new IPN())->init();

        try {
            return (new IPN())->handleWebhookRequest(json_encode([
                'event_type' => 'PAYMENT.SALE.COMPLETED',
                'resource'   => [
                    'id'                   => $this->saleId,
                    'billing_agreement_id' => $this->vendorSubId,
                    'custom'               => $subscription->uuid,
                    'amount'               => ['total' => $amount, 'currency' => 'USD'],
                ],
            ]));
        } finally {
            remove_filter('fluent_cart/payments/paypal/verify_webhook', '__return_false');
        }
    }

    /**
     * @return array{0: Subscription, 1: Order, 2: OrderTransaction}
     */
    private function buildPayPalSubscription(array $subscriptionOverrides, array $transactionOverrides): array
    {
        [, $product, $order, $subscription] = $this->buildSubscriptionChain(array_merge([
            'current_payment_method' => 'paypal',
            'vendor_subscription_id' => $this->vendorSubId,
            'vendor_plan_id'         => 'P-STOREPLAN',
            'billing_interval'       => 'yearly',
            'recurring_amount'       => 1000,
            'recurring_total'        => 1000,
            'bill_count'             => 0,
        ], $subscriptionOverrides), [], [
            'payment_method' => 'paypal',
            'currency'       => 'USD',
            'subtotal'       => 1000,
            'total_amount'   => 1000,
        ]);

        (new OrderItemFactory())->create($order->id, [
            'post_id'      => $product->ID,
            'object_id'    => $product->variants->first()->id,
            'payment_type' => Status::ORDER_TYPE_SUBSCRIPTION,
            'unit_price'   => 1000,
            'subtotal'     => 1000,
            'line_total'   => 1000,
        ]);

        $transaction = (new OrderTransactionFactory())->create($order->id, array_merge([
            'currency'            => 'USD',
            'total'               => 1000,
            'subscription_id'     => $subscription->id,
            'payment_method'      => 'paypal',
            'payment_method_type' => 'PayPal',
            'transaction_type'    => Status::TRANSACTION_TYPE_CHARGE,
            'vendor_charge_id'    => '',
        ], $transactionOverrides));

        return [$subscription, $order, $transaction];
    }

    private function payPalSubscriptionPayload(array $overrides): array
    {
        return array_merge([
            'id'           => $this->vendorSubId,
            'status'       => 'ACTIVE',
            'plan_id'      => 'P-STOREPLAN',
            'subscriber'   => ['payer_id' => 'PAYER-OVERRIDE'],
            'billing_info' => [
                'next_billing_time' => '2027-02-05T10:00:00Z',
                'last_payment'      => ['amount' => ['currency_code' => 'USD', 'value' => '10.00']],
            ],
        ], $overrides);
    }
}
