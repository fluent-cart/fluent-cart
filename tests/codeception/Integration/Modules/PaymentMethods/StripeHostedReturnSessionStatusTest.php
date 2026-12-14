<?php

namespace Tests\Integration\Modules\PaymentMethods;

use FluentCart\App\Helpers\Status;
use FluentCart\App\Models\Order;
use FluentCart\App\Models\OrderTransaction;
use FluentCart\App\Models\Subscription;
use FluentCart\App\Modules\PaymentMethods\StripeGateway\Confirmations;
use Tests\Support\DatabaseTestCase;
use Tests\Support\Factory\SubscriptionFactory;
use Tests\Support\Traits\BuildsPendingGatewayCharges;
use Tests\Support\Traits\ConfiguresStripeTestMode;
use Tests\Support\Traits\InvokesPrivateMethods;
use Tests\Support\Traits\MocksStripeHttp;

/**
 * The hosted-checkout return confirms a free-trial order (nothing due today) only
 * when the buyer finished the Stripe Checkout Session.
 */
class StripeHostedReturnSessionStatusTest extends DatabaseTestCase
{
    use BuildsPendingGatewayCharges;
    use ConfiguresStripeTestMode;
    use InvokesPrivateMethods;
    use MocksStripeHttp;

    public function setUp(): void
    {
        parent::setUp();
        $this->enableStripeTestMode();
        $this->installStripeHttpMock();
        add_filter('pre_wp_mail', '__return_true');
    }

    public function tearDown(): void
    {
        remove_filter('pre_wp_mail', '__return_true');
        $this->removeStripeHttpMock();
        parent::tearDown();
    }

    /**
     * @return array{0: Order, 1: OrderTransaction, 2: Subscription}
     */
    private function freeTrialHostedCheckout(string $sessionId): array
    {
        [$order, $transaction] = $this->pendingGatewayCharge('stripe', 0, ['meta' => ['session_id' => $sessionId]]);
        $subscription = (new SubscriptionFactory())->create([
            'customer_id'            => $order->customer_id,
            'parent_order_id'        => $order->id,
            'product_id'             => 555,
            'variation_id'           => 5550,
            'status'                 => Status::SUBSCRIPTION_PENDING,
            'current_payment_method' => 'stripe',
            'trial_days'             => 14,
            'vendor_subscription_id' => '',
        ]);
        $transaction->update(['subscription_id' => $subscription->id]);

        return [$order, OrderTransaction::query()->find($transaction->id), $subscription];
    }

    public function test_an_open_session_does_not_confirm_a_free_trial_order(): void
    {
        [$order, $transaction] = $this->freeTrialHostedCheckout('cs_test_open');
        $this->scriptStripe('GET', 'checkout/sessions/cs_test_open', 200, [
            'id'             => 'cs_test_open',
            'object'         => 'checkout.session',
            'mode'           => 'subscription',
            'status'         => 'open',
            'payment_status' => 'unpaid',
            'subscription'   => null,
            'setup_intent'   => null,
            'invoice'        => null,
        ]);

        $this->invokePrivateMethod(Confirmations::class, 'confirmByCheckoutSession', ['cs_test_open', $transaction], new Confirmations());

        $this->assertSame(Status::TRANSACTION_PENDING, OrderTransaction::query()->find($transaction->id)->status,
            'a session the buyer did not finish leaves the transaction pending');
        $this->assertSame(Status::PAYMENT_PENDING, Order::query()->find($order->id)->payment_status,
            'a session the buyer did not finish leaves the order unpaid');
    }

    public function test_a_complete_session_confirms_a_free_trial_order(): void
    {
        [$order, $transaction, $subscription] = $this->freeTrialHostedCheckout('cs_test_complete');
        $trialEnd = time() + 14 * DAY_IN_SECONDS;
        $vendorSubscription = [
            'id'                 => 'sub_trial_complete',
            'object'             => 'subscription',
            'status'             => 'trialing',
            'customer'           => 'cus_trial_complete',
            'trial_end'          => $trialEnd,
            'current_period_end' => $trialEnd,
            'latest_invoice'     => ['id' => 'in_trial_complete', 'payment_intent' => null],
        ];
        $this->scriptStripe('GET', 'checkout/sessions/cs_test_complete', 200, [
            'id'             => 'cs_test_complete',
            'object'         => 'checkout.session',
            'mode'           => 'subscription',
            'status'         => 'complete',
            'payment_status' => 'no_payment_required',
            'subscription'   => $vendorSubscription,
            'setup_intent'   => null,
            'invoice'        => null,
        ]);
        $this->scriptStripe('GET', 'subscriptions/sub_trial_complete', 200, $vendorSubscription);

        $this->invokePrivateMethod(Confirmations::class, 'confirmByCheckoutSession', ['cs_test_complete', $transaction], new Confirmations());

        $this->assertSame(Status::TRANSACTION_SUCCEEDED, OrderTransaction::query()->find($transaction->id)->status);
        $this->assertSame(Status::PAYMENT_PAID, Order::query()->find($order->id)->payment_status);
        $this->assertSame('sub_trial_complete', Subscription::query()->find($subscription->id)->vendor_subscription_id);
    }
}
