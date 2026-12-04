<?php

namespace Tests\Integration\Modules\PaymentMethods;

use FluentCart\App\Models\Order;
use FluentCart\App\Models\OrderTransaction;
use FluentCart\App\Modules\PaymentMethods\StripeGateway\Stripe;
use FluentCart\App\Modules\Subscriptions\Services\SubscriptionManagementMode;
use FluentCart\App\Modules\Subscriptions\Services\SystemChargeService;
use FluentCart\App\Services\Payments\PaymentInstance;
use Tests\Support\DatabaseTestCase;
use Tests\Support\Traits\BuildsSystemSubscriptionInvoices;
use Tests\Support\Traits\ConfiguresStoreOrderMode;
use Tests\Support\Traits\ConfiguresStripeTestMode;

/**
 * A failed Stripe pay-link attempt leaves the convert-to-automatic mark on the renewal
 * invoice's transaction. A saved-card system charge on that transaction starts no Stripe
 * subscription, so its confirmation must not convert the subscription; a failed system
 * charge must leave the mark for a pay-link payment still in flight.
 */
class StripeSystemChargeConversionMarkTest extends DatabaseTestCase
{
    use BuildsSystemSubscriptionInvoices;
    use ConfiguresStoreOrderMode;
    use ConfiguresStripeTestMode;

    private string $intentStatus = 'succeeded';

    private $stripeHttpMock;

    public function setUp(): void
    {
        parent::setUp();

        $this->stripeHttpMock = function ($preempt, $args, $url) {
            if (strpos($url, 'api.stripe.com') === false) {
                return $preempt;
            }

            $body = [];
            if (preg_match('#/v1/payment_intents(/[^/?]+)?(\?|$)#', $url)) {
                $body = [
                    'id'            => 'pi_system_charge',
                    'status'        => $this->intentStatus,
                    'latest_charge' => ['id' => 'ch_system_charge', 'status' => 'succeeded', 'created' => time()],
                ];
            }

            return [
                'headers'  => [],
                'body'     => wp_json_encode($body),
                'response' => ['code' => 200, 'message' => 'OK'],
                'cookies'  => [],
                'filename' => null,
            ];
        };
        add_filter('pre_http_request', $this->stripeHttpMock, 10, 3);
        add_filter('pre_wp_mail', '__return_true');
    }

    public function tearDown(): void
    {
        remove_filter('pre_http_request', $this->stripeHttpMock, 10);
        remove_filter('pre_wp_mail', '__return_true');
        parent::tearDown();
    }

    /**
     * @return array{0: PaymentInstance, 1: OrderTransaction, 2: \FluentCart\App\Models\Subscription}
     */
    private function buildMarkedStripeSystemInvoice(): array
    {
        $this->setStoreOrderMode('live');
        ['order' => $parent, 'sub' => $sub, 'invoice' => $invoice] = $this->buildSystemSubscriptionWithInvoice([
            'current_payment_method' => 'stripe',
            'vendor_customer_id'     => 'cus_system_charge',
        ]);
        as_unschedule_action(SystemChargeService::HOOK, [$invoice->id, 1], 'fluent-cart');
        $sub->updateMeta('active_payment_method', ['vendor_method_id' => 'pm_system_charge']);

        Order::query()->whereIn('id', [$parent->id, $invoice->id])->update(['mode' => 'test', 'payment_method' => 'stripe']);
        $this->enableStripeTestMode();

        $paymentInstance = new PaymentInstance(Order::query()->find($invoice->id));
        $this->assertNotNull($paymentInstance->transaction, 'precondition: the renewal invoice has a charge transaction');
        $this->assertSame((int) $sub->id, (int) $paymentInstance->subscription->id, 'precondition: the invoice resolves its subscription');

        // A failed pay-link attempt marked the transaction the system charge reuses.
        SubscriptionManagementMode::flagAutomaticConversion($paymentInstance->transaction, 'system');

        return [$paymentInstance, $paymentInstance->transaction, $sub];
    }

    public function test_succeeded_system_charge_does_not_convert_on_stale_mark(): void
    {
        [$paymentInstance, $txn, $sub] = $this->buildMarkedStripeSystemInvoice();

        $this->intentStatus = 'succeeded';
        $result = (new Stripe())->chargeRenewal($paymentInstance, ['attempt' => 1]);

        $this->assertTrue($result);
        $this->assertSame('system', $this->reloadSubscription($sub)->collection_method,
            'a saved-card charge must not convert the subscription to a Stripe subscription that never started');
        $this->assertFalse(SubscriptionManagementMode::transactionConvertsToAutomatic(OrderTransaction::query()->find($txn->id)));
    }

    public function test_processing_system_charge_clears_stale_mark_before_webhook_confirms(): void
    {
        [$paymentInstance, $txn] = $this->buildMarkedStripeSystemInvoice();

        $this->intentStatus = 'processing';
        $result = (new Stripe())->chargeRenewal($paymentInstance, ['attempt' => 1]);

        $this->assertSame('processing', $result);
        $this->assertFalse(SubscriptionManagementMode::transactionConvertsToAutomatic(OrderTransaction::query()->find($txn->id)),
            'the charge.succeeded webhook confirms this transaction later and must find no mark');
    }

    public function test_reconciled_system_charge_does_not_convert_on_stale_mark(): void
    {
        [$paymentInstance, $txn, $sub] = $this->buildMarkedStripeSystemInvoice();
        $txn->update(['vendor_charge_id' => 'pi_system_charge']);

        $this->intentStatus = 'succeeded';
        $result = (new Stripe())->reconcileRenewalCharge($paymentInstance);

        $this->assertTrue($result);
        $this->assertSame('system', $this->reloadSubscription($sub)->collection_method);
    }

    public function test_declined_system_charge_keeps_mark_of_pay_link_payment_in_flight(): void
    {
        [$paymentInstance, $txn] = $this->buildMarkedStripeSystemInvoice();

        $this->intentStatus = 'requires_action';
        $result = (new Stripe())->chargeRenewal($paymentInstance, ['attempt' => 1]);

        $this->assertWPError($result);
        $this->assertTrue(SubscriptionManagementMode::transactionConvertsToAutomatic(OrderTransaction::query()->find($txn->id)),
            'the pay-link payment still in 3DS converts the subscription when it confirms');
    }
}
