<?php

namespace Tests\Integration\Modules\PaymentMethods;

use FluentCart\App\App;
use FluentCart\App\Helpers\Status;
use FluentCart\App\Models\OrderTransaction;
use FluentCart\App\Models\Subscription;
use FluentCart\App\Modules\PaymentMethods\PayPalGateway\PayPal;
use Tests\Support\DatabaseTestCase;
use Tests\Support\Traits\BuildsPendingGatewayCharges;
use Tests\Support\Traits\BuildsSubscriptions;
use Tests\Support\Traits\MocksPayPalHttp;
use Tests\Support\WpDieCapture;

/**
 * The PayPal confirm AJAX answers (status code and JSON body), recorded against
 * the code before confirmSinglePayment() and confirmSubscription() were split out
 * of them. The expected values were checked against the merge base, then against
 * this branch.
 */
class PayPalConfirmPaymentResponseTest extends DatabaseTestCase
{
    use MocksPayPalHttp;
    use BuildsPendingGatewayCharges;
    use BuildsSubscriptions;

    public function setUp(): void
    {
        parent::setUp();
        $this->installPayPalHttpMock();
    }

    public function tearDown(): void
    {
        $this->removePayPalHttpMock();
        foreach (['payId', 'ref_id', 'subscription_id'] as $key) {
            App::request()->set($key, null);
        }
        parent::tearDown();
    }

    public function test_a_completed_capture_answers_200_with_the_redirect_and_order_uuid(): void
    {
        [$order, $transaction] = $this->pendingGatewayCharge('paypal', 2500);
        $transaction->update(['meta' => ['paypal_order_id' => 'PP-CONFIRM-OK']]);
        $this->scriptPayPal('v2/checkout/orders/PP-CONFIRM-OK', 200, [
            'id'             => 'PP-CONFIRM-OK',
            'status'         => 'COMPLETED',
            'purchase_units' => [[
                'reference_id' => $transaction->uuid,
                'custom_id'    => $transaction->uuid,
                'amount'       => ['value' => '25.00', 'currency_code' => 'USD'],
                'payments'     => ['captures' => [['id' => 'CAP-CONFIRM-OK', 'status' => 'COMPLETED']]],
            ]],
        ]);
        App::request()->set('payId', 'PP-CONFIRM-OK');
        App::request()->set('ref_id', $transaction->uuid);

        $capture = WpDieCapture::capture(function () {
            (new PayPal())->confirmPayPalSinglePayment();
        });

        $this->assertSame(200, $capture['status'], 'a completed capture answers 200');
        $this->assertSame([
            'status'       => 'success',
            'redirect_url' => OrderTransaction::query()->find($transaction->id)->getSuccessUrl(),
            'order'        => ['uuid' => $order->uuid],
            'message'      => 'Payment has been paid successfully! Redirecting...',
        ], $capture['json'], 'the success body is unchanged');
        $this->assertSame(Status::TRANSACTION_SUCCEEDED, OrderTransaction::query()->find($transaction->id)->status, 'the transaction is paid');
    }

    public function test_a_pending_capture_answers_202_and_keeps_the_transaction_pending(): void
    {
        [$order, $transaction] = $this->pendingGatewayCharge('paypal', 2500);
        $transaction->update(['meta' => ['paypal_order_id' => 'PP-CONFIRM-PENDING']]);
        $this->scriptPayPal('v2/checkout/orders/PP-CONFIRM-PENDING', 200, [
            'id'             => 'PP-CONFIRM-PENDING',
            'status'         => 'COMPLETED',
            'purchase_units' => [[
                'reference_id' => $transaction->uuid,
                'custom_id'    => $transaction->uuid,
                'amount'       => ['value' => '25.00', 'currency_code' => 'USD'],
                'payments'     => ['captures' => [['id' => 'CAP-CONFIRM-PENDING', 'status' => 'PENDING', 'status_details' => ['reason' => 'PENDING_REVIEW']]]],
            ]],
        ]);
        App::request()->set('payId', 'PP-CONFIRM-PENDING');
        App::request()->set('ref_id', $transaction->uuid);

        $capture = WpDieCapture::capture(function () {
            (new PayPal())->confirmPayPalSinglePayment();
        });

        $this->assertSame(202, $capture['status'], 'a pending capture answers 202');
        $this->assertSame([
            'status'       => 'pending',
            'redirect_url' => OrderTransaction::query()->find($transaction->id)->getSuccessUrl(),
            'order'        => ['uuid' => $order->uuid],
            'message'      => 'Your payment is being reviewed by PayPal. Your order will be confirmed once the payment is completed.',
        ], $capture['json'], 'the pending body is unchanged');
        $this->assertSame(Status::TRANSACTION_PENDING, OrderTransaction::query()->find($transaction->id)->status, 'the transaction stays pending');
    }

    public function test_an_active_subscription_answers_200_and_activates_it(): void
    {
        [, , $order, $subscription] = $this->buildSubscriptionChain([
            'status'                 => Status::SUBSCRIPTION_PENDING,
            'current_payment_method' => 'paypal',
            'vendor_plan_id'         => 'P-CONFIRM-PLAN',
            'vendor_subscription_id' => '',
        ], [], ['payment_method' => 'paypal', 'type' => Status::ORDER_TYPE_SUBSCRIPTION, 'currency' => 'USD']);
        $transaction = OrderTransaction::query()->create([
            'order_id'         => $order->id,
            'order_type'       => Status::ORDER_TYPE_SUBSCRIPTION,
            'transaction_type' => Status::TRANSACTION_TYPE_CHARGE,
            'payment_method'   => 'paypal',
            'payment_mode'     => Status::ORDER_MODE_TEST,
            'subscription_id'  => $subscription->id,
            'currency'         => 'USD',
            'status'           => Status::TRANSACTION_PENDING,
            'total'            => 0,
        ]);
        $this->scriptPayPal('billing/subscriptions/I-CONFIRM-OK', 200, [
            'id'         => 'I-CONFIRM-OK',
            'status'     => 'ACTIVE',
            'plan_id'    => 'P-CONFIRM-PLAN',
            'custom_id'  => $subscription->uuid,
            'subscriber' => ['payer_id' => 'PAYER-CONFIRM'],
        ]);
        App::request()->set('subscription_id', 'I-CONFIRM-OK');
        App::request()->set('ref_id', $transaction->uuid);

        $capture = WpDieCapture::capture(function () {
            (new PayPal())->confirmPayPalSubscription();
        });

        $this->assertSame(200, $capture['status'], 'an active subscription answers 200');
        $this->assertSame([
            'status'       => 'success',
            'message'      => 'Subscription has been activated successfully!',
            'redirect_url' => OrderTransaction::query()->find($transaction->id)->getSuccessUrl(),
            'order'        => ['uuid' => $order->uuid],
        ], $capture['json'], 'the subscription success body is unchanged');
        $fresh = Subscription::query()->find($subscription->id);
        $this->assertSame(Status::SUBSCRIPTION_ACTIVE, $fresh->status, 'the subscription is active');
        $this->assertSame('I-CONFIRM-OK', $fresh->vendor_subscription_id, 'the PayPal subscription is bound');
    }
}
