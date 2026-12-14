<?php

namespace Tests\Integration\Modules\PaymentMethods;

use FluentCart\App\App;
use FluentCart\App\Helpers\Status;
use FluentCart\App\Models\OrderTransaction;
use FluentCart\App\Modules\PaymentMethods\StripeGateway\Confirmations;
use Tests\Support\DatabaseTestCase;
use Tests\Support\Traits\BuildsPendingGatewayCharges;
use Tests\Support\Traits\ConfiguresStripeTestMode;
use Tests\Support\Traits\MocksStripeHttp;
use Tests\Support\WpDieCapture;

/**
 * The fluent_cart_confirm_stripe_payment AJAX answer (status code and JSON body),
 * recorded against the code before confirmIntent() was split out of it. The
 * expected values were checked against the merge base, then against this branch.
 */
class StripeConfirmPaymentResponseTest extends DatabaseTestCase
{
    use ConfiguresStripeTestMode;
    use MocksStripeHttp;
    use BuildsPendingGatewayCharges;

    public function setUp(): void
    {
        parent::setUp();
        $this->enableStripeTestMode();
        $this->installStripeHttpMock();
    }

    public function tearDown(): void
    {
        $this->removeStripeHttpMock();
        App::request()->set('intentId', null);
        App::request()->set('trx_hash', null);
        parent::tearDown();
    }

    public function test_a_succeeded_intent_answers_200_with_the_receipt_redirect_and_order_uuid(): void
    {
        [$order, $transaction] = $this->pendingGatewayCharge('stripe', 2500, ['vendor_charge_id' => 'pi_confirm_ok']);
        $this->scriptStripe('GET', 'payment_intents/pi_confirm_ok', 200, [
            'id'            => 'pi_confirm_ok',
            'object'        => 'payment_intent',
            'status'        => 'succeeded',
            'latest_charge' => ['id' => 'ch_confirm_ok', 'status' => 'succeeded', 'amount' => 2500, 'currency' => 'usd', 'livemode' => false],
        ], ['latest_charge']);
        App::request()->set('intentId', 'pi_confirm_ok');
        App::request()->set('trx_hash', $transaction->uuid);

        $capture = WpDieCapture::capture(function () {
            (new Confirmations())->confirmStripePayment();
        });

        $this->assertSame(200, $capture['status'], 'a succeeded intent answers 200');
        $this->assertSame([
            'redirect_url' => OrderTransaction::query()->find($transaction->id)->getSuccessUrl(),
            'order'        => ['uuid' => $order->uuid],
            'message'      => 'Payment confirmed successfully. Redirecting...!',
        ], $capture['json'], 'the success body is unchanged');
        $this->assertStringContainsString($transaction->uuid, $capture['json']['redirect_url'], 'the redirect names the transaction');
        $this->assertSame(Status::TRANSACTION_SUCCEEDED, OrderTransaction::query()->find($transaction->id)->status, 'the transaction is paid');
    }

    public function test_an_intent_with_no_local_transaction_answers_404(): void
    {
        $this->scriptStripe('GET', 'payment_intents/pi_confirm_orphan', 200, [
            'id'     => 'pi_confirm_orphan',
            'object' => 'payment_intent',
            'status' => 'succeeded',
        ]);
        App::request()->set('intentId', 'pi_confirm_orphan');
        App::request()->set('trx_hash', 'no-such-hash');

        $capture = WpDieCapture::capture(function () {
            (new Confirmations())->confirmStripePayment();
        });

        $this->assertSame(404, $capture['status'], 'an unknown intent answers 404');
        $this->assertSame(['message' => 'Order not found for the provided intent ID.'], $capture['json'], 'the 404 body is unchanged');
    }

    public function test_a_processing_intent_answers_400_and_keeps_the_transaction_pending(): void
    {
        [, $transaction] = $this->pendingGatewayCharge('stripe', 2500, ['vendor_charge_id' => 'pi_confirm_processing']);
        $this->scriptStripe('GET', 'payment_intents/pi_confirm_processing', 200, [
            'id'            => 'pi_confirm_processing',
            'object'        => 'payment_intent',
            'status'        => 'processing',
            'latest_charge' => ['id' => 'ch_confirm_processing', 'status' => 'pending', 'amount' => 2500, 'currency' => 'usd'],
        ], ['latest_charge']);
        App::request()->set('intentId', 'pi_confirm_processing');
        App::request()->set('trx_hash', $transaction->uuid);

        $capture = WpDieCapture::capture(function () {
            (new Confirmations())->confirmStripePayment();
        });

        $this->assertSame(400, $capture['status'], 'a processing intent answers 400');
        $this->assertSame([
            'message'            => 'Your payment is still being processed by Stripe. Please do not submit it again — we will confirm your order as soon as it settles.',
            'transaction_status' => Status::TRANSACTION_PENDING,
        ], $capture['json'], 'the processing body is unchanged');
    }

    public function test_a_succeeded_setup_intent_answers_200(): void
    {
        [, $transaction] = $this->pendingGatewayCharge('stripe', 0, ['vendor_charge_id' => 'seti_confirm_ok']);
        $this->scriptStripe('GET', 'setup_intents/seti_confirm_ok', 200, [
            'id'     => 'seti_confirm_ok',
            'object' => 'setup_intent',
            'status' => 'succeeded',
        ]);
        App::request()->set('intentId', 'seti_confirm_ok');
        App::request()->set('trx_hash', $transaction->uuid);

        $capture = WpDieCapture::capture(function () {
            (new Confirmations())->confirmStripePayment();
        });

        $this->assertSame(200, $capture['status'], 'a succeeded setup intent answers 200');
        $this->assertSame(['message' => 'Setup intent confirmed successfully. Please check your subscriptions.'], $capture['json'], 'the setup intent body is unchanged');
        $this->assertSame(Status::TRANSACTION_SUCCEEDED, OrderTransaction::query()->find($transaction->id)->status, 'a free setup transaction is settled');
    }

    public function test_an_unfinished_setup_intent_answers_400_with_the_transaction_status(): void
    {
        [, $transaction] = $this->pendingGatewayCharge('stripe', 0, ['vendor_charge_id' => 'seti_confirm_declined']);
        $this->scriptStripe('GET', 'setup_intents/seti_confirm_declined', 200, [
            'id'               => 'seti_confirm_declined',
            'object'           => 'setup_intent',
            'status'           => 'requires_payment_method',
            'last_setup_error' => ['code' => 'card_declined', 'message' => 'Your card was declined.'],
        ]);
        App::request()->set('intentId', 'seti_confirm_declined');
        App::request()->set('trx_hash', $transaction->uuid);

        $capture = WpDieCapture::capture(function () {
            (new Confirmations())->confirmStripePayment();
        });

        $this->assertSame(400, $capture['status'], 'an unfinished setup intent answers 400');
        $this->assertSame([
            'message'            => 'Payment method setup is not complete. Please complete the payment method setup.',
            'transaction_status' => Status::TRANSACTION_FAILED,
        ], $capture['json'], 'the setup intent refusal body is unchanged');
    }

    public function test_a_second_confirm_of_a_paid_intent_leaves_one_succeeded_transaction(): void
    {
        [$order, $transaction] = $this->pendingGatewayCharge('stripe', 2500, ['vendor_charge_id' => 'pi_confirm_twice']);
        $this->scriptStripe('GET', 'payment_intents/pi_confirm_twice', 200, [
            'id'            => 'pi_confirm_twice',
            'object'        => 'payment_intent',
            'status'        => 'succeeded',
            'latest_charge' => ['id' => 'ch_confirm_twice', 'status' => 'succeeded', 'amount' => 2500, 'currency' => 'usd', 'livemode' => false],
        ], ['latest_charge']);
        App::request()->set('intentId', 'pi_confirm_twice');
        App::request()->set('trx_hash', $transaction->uuid);

        $first = WpDieCapture::capture(function () {
            (new Confirmations())->confirmStripePayment();
        });
        $second = WpDieCapture::capture(function () {
            (new Confirmations())->confirmStripePayment();
        });

        $this->assertSame(200, $first['status'], 'the first confirm answers 200');
        $this->assertSame(200, $second['status'], 'a replayed confirm answers 200 too');
        $this->assertSame($first['json'], $second['json'], 'a replayed confirm answers the same body');
        $this->assertSame(1, OrderTransaction::query()
            ->where('order_id', $order->id)
            ->where('status', Status::TRANSACTION_SUCCEEDED)
            ->count(), 'the order has exactly one succeeded transaction');
    }
}
