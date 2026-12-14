<?php

namespace Tests\Integration\Modules\PaymentMethods;

use FluentCart\App\App;
use FluentCart\App\Helpers\Status;
use FluentCart\App\Models\Order;
use FluentCart\App\Models\OrderTransaction;
use FluentCart\App\Modules\PaymentMethods\Core\BaseGatewaySettings;
use FluentCart\App\Modules\PaymentMethods\PayPalGateway\IPN;
use FluentCart\App\Modules\PaymentMethods\PayPalGateway\PayPalSettingsBase;
use FluentCart\App\Modules\PaymentMethods\PayPalGateway\Processor;
use FluentCart\App\Services\Payments\PaymentInstance;
use FluentCart\Framework\Support\Arr;
use Tests\Support\DatabaseTestCase;
use Tests\Support\Doubles\TestablePayPalGatewayCallback;
use Tests\Support\Factory\CustomerFactory;
use Tests\Support\Factory\OrderFactory;
use Tests\Support\Factory\OrderItemFactory;
use Tests\Support\Factory\OrderTransactionFactory;
use Tests\Support\Traits\MocksPayPalHttp;
use Tests\Support\WpDieCapture;

/**
 * The store's PayPal client id is public, so a buyer can create their own PayPal
 * order that names their transaction and pays a different receiver. A one-time
 * payment counts only for the PayPal order that the store created.
 */
class PayPalOrderBindingTest extends DatabaseTestCase
{
    use MocksPayPalHttp;

    private string $uniq;

    private string $payee = '';

    private array $loadedSettings = [];

    public function setUp(): void
    {
        parent::setUp();
        $this->installPayPalHttpMock();
        new PayPalSettingsBase();
        $this->loadedSettings = BaseGatewaySettings::$allSettings;

        // The suite database persists across tests and capture ids match globally.
        $this->uniq = strtoupper(substr(md5(uniqid('', true)), 0, 8));
    }

    public function tearDown(): void
    {
        $this->removePayPalHttpMock();
        BaseGatewaySettings::$allSettings = $this->loadedSettings;
        parent::tearDown();
    }

    public function test_confirm_refuses_a_store_order_that_pays_another_account(): void
    {
        $orderId = 'ORDER-STORE-' . $this->uniq;
        $transaction = $this->pendingTransaction(['paypal_order_id' => $orderId]);
        $this->storeAccount('MERCHANT-STORE');
        $this->payee = 'MERCHANT-OTHER';

        $capture = $this->confirm($transaction, $orderId);

        $this->assertSame('failed', $capture['json']['status'] ?? null);
        $this->assertSame(Status::TRANSACTION_PENDING, $transaction->fresh()->status);
    }

    public function test_capture_webhook_refuses_a_store_order_that_pays_another_account(): void
    {
        $orderId = 'ORDER-STORE-' . $this->uniq;
        $transaction = $this->pendingTransaction(['paypal_order_id' => $orderId]);
        $this->storeAccount('MERCHANT-STORE');
        $this->payee = 'MERCHANT-OTHER';

        $this->scriptPayPal('checkout/orders/' . $orderId, 200, $this->paypalOrder($transaction));

        (new IPN())->processChargeCaptured(['charge' => $this->captureResource($orderId)]);

        $this->assertSame(Status::TRANSACTION_PENDING, $transaction->fresh()->status);
        $this->assertNotSame(Status::PAYMENT_PAID, Order::query()->find($transaction->order_id)->payment_status);
    }

    /**
     * @dataProvider receiversTheStoreCannotCompare
     */
    public function test_an_order_with_no_receiver_to_compare_is_accepted(string $storeAccount, string $payee, string $provider = 'connect'): void
    {
        $orderId = 'ORDER-STORE-' . $this->uniq;
        $this->storeAccount($storeAccount, $provider);
        $this->payee = $payee;

        $confirmed = $this->pendingTransaction(['paypal_order_id' => $orderId]);
        $this->confirm($confirmed, $orderId);
        $this->assertSame(Status::TRANSACTION_SUCCEEDED, $confirmed->fresh()->status);

        $webhookOrderId = 'ORDER-HOOK-' . $this->uniq;
        $this->uniq .= 'B';
        $hooked = $this->pendingTransaction(['paypal_order_id' => $webhookOrderId]);
        $this->scriptPayPal('checkout/orders/' . $webhookOrderId, 200, $this->paypalOrder($hooked));
        (new IPN())->processChargeCaptured(['charge' => $this->captureResource($webhookOrderId)]);
        $this->assertSame(Status::TRANSACTION_SUCCEEDED, $hooked->fresh()->status);
    }

    public function receiversTheStoreCannotCompare(): array
    {
        return [
            'the store account is the receiver'   => ['MERCHANT-STORE', 'MERCHANT-STORE'],
            'the store has no saved account id'   => ['', 'MERCHANT-OTHER'],
            'PayPal names no receiver in its reply' => ['MERCHANT-STORE', ''],
            'API keys with an account id left from an old connection' => ['MERCHANT-OLD', 'MERCHANT-STORE', 'api_keys'],
        ];
    }

    /**
     * @dataProvider repliesAfterTheFirstRead
     */
    public function test_confirm_checks_the_receiver_of_the_reply_that_replaces_the_first_read(string $payee, bool $captureFails, string $expected): void
    {
        $orderId = 'ORDER-STORE-' . $this->uniq;
        $transaction = $this->pendingTransaction(['paypal_order_id' => $orderId]);
        $this->storeAccount('MERCHANT-STORE');

        $approved = $this->paypalOrder($transaction);
        $approved['status'] = 'APPROVED';

        $this->payee = $payee;
        $completed = $this->paypalOrder($transaction);

        App::request()->set('payId', $orderId);
        App::request()->set('ref_id', $transaction->uuid);
        $gateway = (new TestablePayPalGatewayCallback())->withPayPalPayment($approved);
        $captureFails
            ? $gateway->withPayPalCapture(new \WP_Error('ORDER_ALREADY_CAPTURED', 'Order already captured.'), $completed)
            : $gateway->withPayPalCapture($completed);

        $reply = WpDieCapture::capture(function () use ($gateway) {
            $gateway->confirmPayPalSinglePayment();
        });

        $this->assertSame($expected === Status::TRANSACTION_SUCCEEDED ? 'success' : 'failed', $reply['json']['status'] ?? null);
        $this->assertSame($expected, $transaction->fresh()->status);
    }

    public function repliesAfterTheFirstRead(): array
    {
        return [
            'the capture reply names another account'              => ['MERCHANT-OTHER', false, Status::TRANSACTION_PENDING],
            'the read after a browser capture names another account' => ['MERCHANT-OTHER', true, Status::TRANSACTION_PENDING],
            'the capture reply names the store account'            => ['MERCHANT-STORE', false, Status::TRANSACTION_SUCCEEDED],
            'the read after a browser capture names the store account' => ['MERCHANT-STORE', true, Status::TRANSACTION_SUCCEEDED],
        ];
    }

    private function storeAccount(string $accountId, string $provider = 'connect'): void
    {
        $handler = 'fluent_cart_payment_settings_paypal';
        $key = (new PayPalSettingsBase())->getMode() . '_account_id';
        BaseGatewaySettings::$allSettings[$handler] = array_merge(
            (array) Arr::get(BaseGatewaySettings::$allSettings, $handler, []),
            [$key => $accountId, 'provider' => $provider]
        );
    }

    public function test_confirm_refuses_a_paypal_order_that_the_store_did_not_create(): void
    {
        $transaction = $this->pendingTransaction(['paypal_order_ids' => ['ORDER-STORE-' . $this->uniq]]);

        $capture = $this->confirm($transaction, 'ORDER-FOREIGN-' . $this->uniq);

        $this->assertSame(422, $capture['status']);
        $this->assertSame('failed', $capture['json']['status'] ?? null);
        $this->assertSame(Status::TRANSACTION_PENDING, $transaction->fresh()->status);
    }

    /**
     * @dataProvider metaWithoutThePaidOrderId
     */
    public function test_confirm_refuses_an_order_id_that_the_store_never_saved(array $meta): void
    {
        $transaction = $this->pendingTransaction($meta);

        $capture = $this->confirm($transaction, 'ORDER-OLDER-' . $this->uniq);

        $this->assertSame(422, $capture['status']);
        $this->assertSame(Status::TRANSACTION_PENDING, $transaction->fresh()->status);
    }

    /**
     * @dataProvider metaWithoutThePaidOrderId
     */
    public function test_capture_webhook_refuses_an_order_id_that_the_store_never_saved(array $meta): void
    {
        $transaction = $this->pendingTransaction($meta);
        $paypalOrderId = 'ORDER-OLDER-' . $this->uniq;
        $this->scriptPayPal('checkout/orders/' . $paypalOrderId, 200, $this->paypalOrder($transaction));

        (new IPN())->processChargeCaptured(['charge' => $this->captureResource($paypalOrderId)]);

        $fresh = $transaction->fresh();
        $this->assertSame(Status::TRANSACTION_PENDING, $fresh->status);
        $this->assertEmpty($fresh->vendor_charge_id);
    }

    public function metaWithoutThePaidOrderId(): array
    {
        return [
            'no order id saved'        => [[]],
            'only the latest order id' => [['paypal_order_id' => 'ORDER-LATEST']],
        ];
    }

    public function test_a_buyer_made_paypal_order_does_not_pay_an_offline_order(): void
    {
        $transaction = $this->pendingTransaction([]);
        $transaction->update(['payment_method' => 'offline_payment']);
        Order::query()->where('id', $transaction->order_id)->update(['payment_method' => 'offline_payment']);

        $capture = $this->confirm($transaction->fresh(), 'ORDER-FOREIGN-' . $this->uniq);

        $this->assertSame(422, $capture['status']);
        $this->assertSame(Status::TRANSACTION_PENDING, $transaction->fresh()->status);
    }

    public function test_an_order_id_saved_before_the_update_joins_the_list(): void
    {
        $olderOrderId = 'ORDER-BEFORE-UPDATE-' . $this->uniq;
        $transaction = $this->pendingTransaction(['paypal_order_id' => $olderOrderId]);
        (new OrderItemFactory())->create($transaction->order_id, [
            'quantity'   => 1,
            'unit_price' => 10000,
            'subtotal'   => 10000,
            'line_total' => 10000,
        ]);

        $this->scriptPayPal('checkout/orders', 201, ['id' => 'ORDER-AFTER-UPDATE-' . $this->uniq, 'status' => 'CREATED', 'links' => []]);
        (new Processor())->handleSinglePayment(new PaymentInstance(Order::query()->find($transaction->order_id)));

        $this->assertSame('success', $this->confirm($transaction->fresh(), $olderOrderId)['json']['status'] ?? null);
    }

    public function test_confirm_accepts_the_paypal_order_that_the_store_created(): void
    {
        $orderId = 'ORDER-STORE-' . $this->uniq;
        $transaction = $this->pendingTransaction(['paypal_order_id' => $orderId]);

        $capture = $this->confirm($transaction, $orderId);

        $this->assertSame('success', $capture['json']['status'] ?? null);
        $this->assertSame(Status::TRANSACTION_SUCCEEDED, $transaction->fresh()->status);
    }

    public function test_confirm_accepts_an_older_paypal_order_from_a_second_open_checkout(): void
    {
        $transaction = $this->pendingTransaction([]);
        (new OrderItemFactory())->create($transaction->order_id, [
            'quantity'   => 1,
            'unit_price' => 10000,
            'subtotal'   => 10000,
            'line_total' => 10000,
        ]);

        // Two tabs place the same order: each creates its own PayPal order.
        $olderOrderId = 'ORDER-TAB-A-' . $this->uniq;
        foreach ([$olderOrderId, 'ORDER-TAB-B-' . $this->uniq] as $paypalOrderId) {
            $this->scriptPayPal('checkout/orders', 201, ['id' => $paypalOrderId, 'status' => 'CREATED', 'links' => []]);
            (new Processor())->handleSinglePayment(new PaymentInstance(Order::query()->find($transaction->order_id)));
        }

        $capture = $this->confirm($transaction->fresh(), $olderOrderId);

        $this->assertSame('success', $capture['json']['status'] ?? null);
        $this->assertSame(Status::TRANSACTION_SUCCEEDED, $transaction->fresh()->status);
    }

    public function test_the_store_keeps_every_paypal_order_it_created(): void
    {
        $transaction = $this->pendingTransaction([]);
        (new OrderItemFactory())->create($transaction->order_id, [
            'quantity'   => 1,
            'unit_price' => 10000,
            'subtotal'   => 10000,
            'line_total' => 10000,
        ]);

        $created = [];
        for ($i = 1; $i <= 6; $i++) {
            $created[] = 'ORDER-' . $i . '-' . $this->uniq;
            $this->scriptPayPal('checkout/orders', 201, ['id' => end($created), 'status' => 'CREATED', 'links' => []]);
            (new Processor())->handleSinglePayment(new PaymentInstance(Order::query()->find($transaction->order_id)));
        }

        $this->assertSame($created, $transaction->fresh()->meta['paypal_order_ids']);
        $this->assertSame('success', $this->confirm($transaction->fresh(), $created[0])['json']['status'] ?? null, 'the oldest order still counts');
    }

    public function test_capture_webhook_refuses_a_paypal_order_that_the_store_did_not_create(): void
    {
        $transaction = $this->pendingTransaction(['paypal_order_ids' => ['ORDER-STORE-' . $this->uniq]]);
        $foreignOrderId = 'ORDER-FOREIGN-' . $this->uniq;

        $this->scriptPayPal('checkout/orders/' . $foreignOrderId, 200, $this->paypalOrder($transaction));

        (new IPN())->processChargeCaptured(['charge' => $this->captureResource($foreignOrderId)]);

        $fresh = $transaction->fresh();
        $this->assertSame(Status::TRANSACTION_PENDING, $fresh->status);
        $this->assertEmpty($fresh->vendor_charge_id);
    }

    public function test_capture_webhook_accepts_the_paypal_order_that_the_store_created(): void
    {
        $orderId = 'ORDER-STORE-' . $this->uniq;
        $transaction = $this->pendingTransaction(['paypal_order_id' => $orderId]);

        $this->scriptPayPal('checkout/orders/' . $orderId, 200, $this->paypalOrder($transaction));

        (new IPN())->processChargeCaptured(['charge' => $this->captureResource($orderId)]);

        $this->assertSame(Status::TRANSACTION_SUCCEEDED, $transaction->fresh()->status);
    }

    public function test_capture_webhook_accepts_a_vaulted_charge_order(): void
    {
        $orderId = 'ORDER-VAULT-' . $this->uniq;
        $transaction = $this->pendingTransaction(['paypal_vault_order_id' => $orderId]);

        $this->scriptPayPal('checkout/orders/' . $orderId, 200, $this->paypalOrder($transaction));

        (new IPN())->processChargeCaptured(['charge' => $this->captureResource($orderId)]);

        $this->assertSame(Status::TRANSACTION_SUCCEEDED, $transaction->fresh()->status);
    }

    public function test_capture_webhook_accepts_a_saved_account_charge_whose_reply_was_lost(): void
    {
        $transaction = $this->pendingTransaction([]);
        $reference = $this->chargeSavedAccountWithLostReply($transaction);

        $orderId = 'ORDER-LOST-' . $this->uniq;
        $paypalOrder = $this->paypalOrder($transaction);
        $paypalOrder['purchase_units'][0]['custom_id'] = $reference;
        $this->scriptPayPal('checkout/orders/' . $orderId, 200, $paypalOrder);

        (new IPN())->processChargeCaptured(['charge' => $this->captureResource($orderId)]);

        $this->assertSame(Status::TRANSACTION_SUCCEEDED, $transaction->fresh()->status);
    }

    public function test_capture_webhook_refuses_a_foreign_order_after_a_saved_account_charge(): void
    {
        $transaction = $this->pendingTransaction([]);
        $this->chargeSavedAccountWithLostReply($transaction);

        // The buyer's own order can carry the transaction uuid, never the store's reference.
        $foreignOrderId = 'ORDER-FOREIGN-' . $this->uniq;
        $paypalOrder = $this->paypalOrder($transaction);
        $paypalOrder['purchase_units'][0]['custom_id'] = $transaction->uuid;
        $this->scriptPayPal('checkout/orders/' . $foreignOrderId, 200, $paypalOrder);

        (new IPN())->processChargeCaptured(['charge' => $this->captureResource($foreignOrderId)]);

        $fresh = $transaction->fresh();
        $this->assertSame(Status::TRANSACTION_PENDING, $fresh->status);
        $this->assertEmpty($fresh->vendor_charge_id);
    }

    public function test_a_background_charge_keeps_an_order_id_that_a_checkout_saved_meanwhile(): void
    {
        $loadedBeforeTheCheckout = $this->pendingTransaction([]);

        OrderTransaction::query()->find($loadedBeforeTheCheckout->id)->update([
            'meta' => ['paypal_order_id' => 'ORDER-CHECKOUT', 'paypal_order_ids' => ['ORDER-CHECKOUT']],
        ]);

        (new Processor())->settleVaultChargeResponse($loadedBeforeTheCheckout, ['id' => 'ORDER-VAULT', 'status' => 'CREATED']);

        $meta = $loadedBeforeTheCheckout->fresh()->meta;
        $this->assertSame(['ORDER-CHECKOUT'], $meta['paypal_order_ids']);
        $this->assertSame('ORDER-VAULT', $meta['paypal_vault_order_id']);
    }

    /**
     * PayPal makes the order, but its reply never reaches the store: no order id is saved.
     */
    private function chargeSavedAccountWithLostReply(OrderTransaction $transaction): string
    {
        $sentCustomId = null;
        $spy = function ($preempt, $args, $url) use (&$sentCustomId) {
            if (substr($url, -15) === 'checkout/orders') {
                $body = json_decode((string) ($args['body'] ?? ''), true);
                $sentCustomId = $body['purchase_units'][0]['custom_id'] ?? null;
            }

            return $preempt;
        };
        add_filter('pre_http_request', $spy, 5, 3);

        try {
            $result = (new Processor())->createVaultChargeOrder(
                $transaction,
                [
                    'reference_id' => $transaction->uuid,
                    'custom_id'    => $transaction->uuid,
                    'amount'       => ['value' => '100.00', 'currency_code' => 'USD'],
                ],
                ['payment_source' => ['paypal' => ['vault_id' => 'VAULT-' . $this->uniq]]],
                ['PayPal-Request-Id' => 'fct_system_charge_' . $this->uniq]
            );
        } finally {
            remove_filter('pre_http_request', $spy, 5);
        }

        $this->assertWPError($result);

        $meta = $transaction->fresh()->meta;
        $this->assertArrayNotHasKey('paypal_vault_order_id', $meta);
        $this->assertCount(1, $meta['paypal_vault_charge_refs']);
        $this->assertSame($meta['paypal_vault_charge_refs'][0], $sentCustomId, 'PayPal gets the saved reference');

        return $meta['paypal_vault_charge_refs'][0];
    }

    private function pendingTransaction(array $meta): OrderTransaction
    {
        $customer = (new CustomerFactory())->create();
        $order = (new OrderFactory())->create([
            'customer_id'    => $customer->id,
            'payment_method' => 'paypal',
            'currency'       => 'USD',
            'total_amount'   => 10000,
            'payment_status' => Status::PAYMENT_PENDING,
        ]);

        $transaction = (new OrderTransactionFactory())->create($order->id, [
            'payment_method' => 'paypal',
            'currency'       => 'USD',
            'total'          => 10000,
            'status'         => Status::TRANSACTION_PENDING,
        ]);
        $transaction->update(['meta' => array_merge($transaction->meta ?? [], $meta)]);

        return $transaction->fresh();
    }

    private function confirm(OrderTransaction $transaction, string $payId): array
    {
        App::request()->set('payId', $payId);
        App::request()->set('ref_id', $transaction->uuid);

        $gateway = (new TestablePayPalGatewayCallback())->withPayPalPayment($this->paypalOrder($transaction));

        return WpDieCapture::capture(function () use ($gateway) {
            $gateway->confirmPayPalSinglePayment();
        });
    }

    private function paypalOrder(OrderTransaction $transaction): array
    {
        return [
            'status'         => 'COMPLETED',
            'purchase_units' => [array_filter(['payee' => $this->payee ? ['merchant_id' => $this->payee] : null]) + [
                'reference_id' => $transaction->uuid,
                'amount'       => ['value' => '100.00', 'currency_code' => 'USD'],
                'payments'     => [
                    'captures' => [['id' => 'CAPTURE-' . $this->uniq, 'status' => 'COMPLETED']],
                ],
            ]],
        ];
    }

    private function captureResource(string $paypalOrderId): array
    {
        return [
            'id'                 => 'CAPTURE-' . $this->uniq,
            'status'             => 'COMPLETED',
            'supplementary_data' => ['related_ids' => ['order_id' => $paypalOrderId]],
        ];
    }
}
