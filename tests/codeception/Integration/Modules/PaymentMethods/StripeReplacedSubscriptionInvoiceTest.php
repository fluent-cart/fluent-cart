<?php

namespace Tests\Integration\Modules\PaymentMethods;

use FluentCart\App\Helpers\Helper;
use FluentCart\App\Helpers\Status;
use FluentCart\App\Models\Activity;
use FluentCart\App\Models\Order;
use FluentCart\App\Models\Subscription;
use FluentCart\App\Modules\PaymentMethods\StripeGateway\StripeSubscriptions;
use FluentCart\App\Modules\PaymentMethods\StripeGateway\Webhook\Webhook;
use FluentCart\App\Modules\Subscriptions\Services\SubscriptionManagementMode;
use Tests\Support\DatabaseTestCase;
use Tests\Support\Factory\OrderFactory;
use Tests\Support\Factory\OrderItemFactory;
use Tests\Support\Factory\OrderTransactionFactory;
use Tests\Support\Traits\BuildsSubscriptions;
use Tests\Support\Traits\ConfiguresStripeTestMode;

/**
 * A Stripe subscription replaced by a reactivation or switch must not bill the
 * local subscription again: its latest open cycle invoice is voided at replace time,
 * and a paid one is never recorded as a renewal of the live subscription.
 */
class StripeReplacedSubscriptionInvoiceTest extends DatabaseTestCase
{
    use BuildsSubscriptions;
    use ConfiguresStripeTestMode;

    /** @var array<int, array{0: string, 1: string}> method, url */
    private array $stripeRequests = [];

    /** @var array<string, array> vendor subscription id => GET body */
    private array $remoteSubscriptions = [];

    /** @var array<string, array> vendor subscription id => expanded latest_invoice */
    private array $latestInvoices = [];

    private int $voidStatusCode = 200;

    private int $deleteStatusCode = 200;

    private int $getStatusCode = 200;

    /** @var callable|null runs when the payment intent is fetched */
    private $onPaymentIntentFetch = null;

    private $stripeHttpMock;

    public function setUp(): void
    {
        parent::setUp();
        $this->enableStripeTestMode();

        $this->stripeHttpMock = function ($preempt, $args, $url) {
            if (strpos($url, 'api.stripe.com') === false) {
                return $preempt;
            }

            $method = strtoupper($args['method'] ?? 'GET');
            $this->stripeRequests[] = [$method, $url];
            $path = strtok($url, '?');
            $code = 200;

            if ($method === 'POST' && preg_match('#/v1/invoices/([^/]+)/void$#', $path, $m)) {
                $code = $this->voidStatusCode;
                $body = $code === 200
                    ? ['id' => $m[1], 'status' => 'void']
                    : ['error' => ['message' => 'test cause']];
            } elseif (preg_match('#/v1/subscriptions/([^/]+)$#', $path, $m)) {
                if ($method === 'DELETE') {
                    $code = $this->deleteStatusCode;
                    $body = $code === 200
                        ? ['id' => $m[1], 'status' => 'canceled', 'canceled_at' => time()]
                        : ['error' => ['message' => 'test cause']];
                } elseif ($this->getStatusCode !== 200) {
                    $code = $this->getStatusCode;
                    $body = ['error' => ['message' => 'test cause']];
                } else {
                    $body = $this->remoteSubscriptions[$m[1]] ?? ['id' => $m[1], 'status' => 'active'];
                    if (isset($this->latestInvoices[$m[1]])) {
                        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
                        $body['latest_invoice'] = in_array('latest_invoice', (array) ($query['expand'] ?? []), true)
                            ? $this->latestInvoices[$m[1]]
                            : $this->latestInvoices[$m[1]]['id'];
                    }
                }
            } else {
                if ($this->onPaymentIntentFetch && strpos($path, '/v1/payment_intents/') !== false) {
                    call_user_func($this->onPaymentIntentFetch);
                }
                $body = [];
            }

            return [
                'headers'  => [],
                'body'     => wp_json_encode($body),
                'response' => ['code' => $code, 'message' => 'OK'],
                'cookies'  => [],
                'filename' => null,
            ];
        };
        add_filter('pre_http_request', $this->stripeHttpMock, 10, 3);
    }

    public function tearDown(): void
    {
        remove_filter('pre_http_request', $this->stripeHttpMock, 10);
        parent::tearDown();
    }

    private function buildStripeSubscription(string $vendorId): array
    {
        [, $product, $order, $subscription] = $this->buildSubscriptionChain([
            'status'                 => Status::SUBSCRIPTION_ACTIVE,
            'current_payment_method' => 'stripe',
            'vendor_subscription_id' => $vendorId,
            'recurring_amount'       => Helper::toCent(100),
            'recurring_total'        => Helper::toCent(100),
            'bill_count'             => 2,
            'next_billing_date'      => gmdate('Y-m-d H:i:s', time() + 20 * DAY_IN_SECONDS),
        ], [], [
            'payment_method' => 'stripe',
            'status'         => Status::ORDER_COMPLETED,
            'payment_status' => Status::PAYMENT_PAID,
            'mode'           => 'test',
        ]);

        (new OrderItemFactory())->create($order->id, [
            'post_id'      => $product->ID,
            'object_id'    => $subscription->variation_id,
            'payment_type' => Status::ORDER_TYPE_SUBSCRIPTION,
            'unit_price'   => Helper::toCent(100),
            'subtotal'     => Helper::toCent(100),
            'line_total'   => Helper::toCent(100),
        ]);

        return [$order->fresh(), $subscription->fresh()];
    }

    private function cycleInvoice(string $invoiceId, string $vendorSubscriptionId, Order $order): array
    {
        return [
            'id'                   => $invoiceId,
            'subscription'         => $vendorSubscriptionId,
            'billing_reason'       => 'subscription_cycle',
            'amount_paid'          => 10000,
            'currency'             => 'usd',
            'payment_intent'       => 'pi_' . $invoiceId,
            'subscription_details' => ['metadata' => ['fct_ref_id' => $order->uuid]],
        ];
    }

    private function snapshot(Subscription $subscription): array
    {
        $fresh = Subscription::query()->find($subscription->id);

        return [
            'orders'            => Order::query()->count(),
            'bill_count'        => (int) $fresh->bill_count,
            'status'            => $fresh->status,
            'next_billing_date' => $fresh->next_billing_date,
            'canceled_at'       => $fresh->canceled_at,
            'vendor_id'         => $fresh->vendor_subscription_id,
        ];
    }

    private function errorLogs(Subscription $subscription)
    {
        return Activity::query()
            ->where('module_name', 'subscription')
            ->where('module_id', $subscription->id)
            ->where('status', 'error')
            ->get();
    }

    private function requestCount(string $method, string $pattern): int
    {
        return count(array_filter($this->stripeRequests, function ($request) use ($method, $pattern) {
            return $request[0] === $method && preg_match($pattern, strtok($request[1], '?'));
        }));
    }

    public function test_paid_invoice_of_replaced_subscription_records_nothing_and_logs_once(): void
    {
        [$order, $subscription] = $this->buildStripeSubscription('sub_NEW');
        $this->remoteSubscriptions['sub_OLD'] = ['id' => 'sub_OLD', 'status' => 'canceled', 'canceled_at' => time()];
        $subscription->cancelReplacedVendorSubscription('stripe', 'sub_OLD', 'test');
        $before = $this->snapshot($subscription);

        $invoice = $this->cycleInvoice('in_OLD1', 'sub_OLD', $order);
        $first = (new Webhook())->processSubscriptionRenewal($invoice);
        $second = (new Webhook())->processSubscriptionRenewal($invoice);

        $this->assertFalse($first);
        $this->assertFalse($second);
        $this->assertSame($before, $this->snapshot($subscription));

        $logs = $this->errorLogs($subscription);
        $this->assertCount(1, $logs, 'a redelivery must not log again');
        $this->assertStringContainsString('in_OLD1', $logs[0]->content);
        $this->assertStringContainsString('https://dashboard.stripe.com/test/payments/pi_in_OLD1', $logs[0]->content);
    }

    public function test_paid_invoice_of_replaced_subscription_created_at_reactivation_logs(): void
    {
        // sub_MID was created by a reactivation, so its fct_ref_id is the renewal order uuid.
        [$order, $subscription] = $this->buildStripeSubscription('sub_NEW');
        $renewal = (new OrderFactory())->create([
            'customer_id'    => $order->customer_id,
            'parent_id'      => $order->id,
            'type'           => Status::ORDER_TYPE_RENEWAL,
            'payment_method' => 'stripe',
            'status'         => Status::ORDER_COMPLETED,
            'payment_status' => Status::PAYMENT_PAID,
            'mode'           => 'test',
        ]);
        $this->remoteSubscriptions['sub_MID'] = ['id' => 'sub_MID', 'status' => 'canceled', 'canceled_at' => time()];
        SubscriptionManagementMode::rememberReplacedVendorId($subscription, 'sub_MID');
        $before = $this->snapshot($subscription);

        $result = (new Webhook())->processSubscriptionRenewal($this->cycleInvoice('in_MID1', 'sub_MID', $renewal));

        $this->assertFalse($result);
        $this->assertSame($before, $this->snapshot($subscription));
        $logs = $this->errorLogs($subscription);
        $this->assertCount(1, $logs);
        $this->assertStringContainsString('in_MID1', $logs[0]->content);
    }

    public function test_paid_invoice_of_replaced_subscription_without_payment_intent_links_invoice(): void
    {
        [$order, $subscription] = $this->buildStripeSubscription('sub_NEW');
        $this->remoteSubscriptions['sub_OLD'] = ['id' => 'sub_OLD', 'status' => 'canceled', 'canceled_at' => time()];
        SubscriptionManagementMode::rememberReplacedVendorId($subscription, 'sub_OLD');
        $invoice = $this->cycleInvoice('in_OLD3', 'sub_OLD', $order);
        unset($invoice['payment_intent']);

        $result = (new Webhook())->processSubscriptionRenewal($invoice);

        $this->assertFalse($result);
        $logs = $this->errorLogs($subscription);
        $this->assertCount(1, $logs);
        $this->assertStringContainsString('https://dashboard.stripe.com/test/invoices/in_OLD3', $logs[0]->content);
    }

    public function test_paid_invoice_of_current_subscription_records_renewal(): void
    {
        [$order, $subscription] = $this->buildStripeSubscription('sub_NEW');
        $this->remoteSubscriptions['sub_NEW'] = [
            'id'                 => 'sub_NEW',
            'status'             => 'active',
            'current_period_end' => time() + 30 * DAY_IN_SECONDS,
        ];
        $ordersBefore = Order::query()->count();

        $created = (new Webhook())->processSubscriptionRenewal($this->cycleInvoice('in_NEW1', 'sub_NEW', $order));

        $this->assertInstanceOf(Order::class, $created);
        $this->assertSame($ordersBefore + 1, Order::query()->count());
        $this->assertCount(0, $this->errorLogs($subscription));
    }

    public function test_renewal_recorded_by_parallel_delivery_returns_null_without_reading_wp_error(): void
    {
        [$order, $subscription] = $this->buildStripeSubscription('sub_NEW');
        // A parallel delivery records the payment after the early duplicate check.
        $this->onPaymentIntentFetch = function () use ($order, $subscription) {
            $this->onPaymentIntentFetch = null;
            (new OrderTransactionFactory())->create($order->id, [
                'subscription_id'  => $subscription->id,
                'vendor_charge_id' => 'pi_in_RACE1',
                'payment_method'   => 'stripe',
                'status'           => Status::TRANSACTION_SUCCEEDED,
            ]);
        };
        $ordersBefore = Order::query()->count();

        $result = (new Webhook())->processSubscriptionRenewal($this->cycleInvoice('in_RACE1', 'sub_NEW', $order));

        $this->assertNull($result);
        $this->assertSame($ordersBefore, Order::query()->count());
    }

    public function test_paid_invoice_of_old_subscription_after_abandoned_reactivation_records_renewal(): void
    {
        // A gateway reactivation saved sub_NEW, then was never paid: sub_OLD is live and still billing.
        [$order, $subscription] = $this->buildStripeSubscription('sub_NEW');
        $this->remoteSubscriptions['sub_OLD'] = [
            'id'                 => 'sub_OLD',
            'status'             => 'active',
            'current_period_end' => time() + 30 * DAY_IN_SECONDS,
        ];
        $ordersBefore = Order::query()->count();

        $created = (new Webhook())->processSubscriptionRenewal($this->cycleInvoice('in_OLD5', 'sub_OLD', $order));

        $this->assertInstanceOf(Order::class, $created);
        $this->assertSame($ordersBefore + 1, Order::query()->count());
        // bill_count is recounted from charge rows; the fixture has none before this renewal.
        $this->assertSame(1, (int) Subscription::query()->find($subscription->id)->bill_count);
        $this->assertCount(0, $this->errorLogs($subscription));
    }

    public function test_failed_cancel_still_stops_old_subscription_renewals(): void
    {
        [$order, $subscription] = $this->buildStripeSubscription('sub_NEW');
        $this->deleteStatusCode = 400;
        $this->latestInvoices['sub_OLD'] = ['id' => 'in_CYCLE', 'status' => 'open', 'billing_reason' => 'subscription_cycle'];

        $result = $subscription->cancelReplacedVendorSubscription('stripe', 'sub_OLD', 'test');
        $before = $this->snapshot($subscription);
        $renewal = (new Webhook())->processSubscriptionRenewal($this->cycleInvoice('in_OLD6', 'sub_OLD', $order));

        $this->assertInstanceOf(\WP_Error::class, $result);
        $this->assertSame(1, $this->requestCount('POST', '#/v1/invoices/in_CYCLE/void$#'));
        $this->assertFalse($renewal);
        $this->assertSame($before, $this->snapshot($subscription));
    }

    public function test_paid_invoice_of_replaced_id_set_back_as_current_records_renewal(): void
    {
        // An admin re-linked the row to a subscription recorded as replaced.
        [$order, $subscription] = $this->buildStripeSubscription('sub_OLD');
        SubscriptionManagementMode::rememberReplacedVendorId($subscription, 'sub_OLD');
        $this->remoteSubscriptions['sub_OLD'] = [
            'id'                 => 'sub_OLD',
            'status'             => 'active',
            'current_period_end' => time() + 30 * DAY_IN_SECONDS,
        ];
        $ordersBefore = Order::query()->count();

        $created = (new Webhook())->processSubscriptionRenewal($this->cycleInvoice('in_OLD7', 'sub_OLD', $order));

        $this->assertInstanceOf(Order::class, $created);
        $this->assertSame($ordersBefore + 1, Order::query()->count());
    }

    public function test_replace_voids_latest_open_cycle_invoice(): void
    {
        [, $subscription] = $this->buildStripeSubscription('sub_NEW');
        $this->latestInvoices['sub_OLD'] = ['id' => 'in_CYCLE', 'status' => 'open', 'billing_reason' => 'subscription_cycle'];

        $result = $subscription->cancelReplacedVendorSubscription('stripe', 'sub_OLD', 'test');

        $this->assertTrue($result);
        $this->assertSame(1, $this->requestCount('DELETE', '#/v1/subscriptions/sub_OLD$#'));
        $this->assertSame(1, $this->requestCount('POST', '#/v1/invoices/in_CYCLE/void$#'));
        $this->assertCount(0, $this->errorLogs($subscription));
        $this->assertTrue(SubscriptionManagementMode::isReplacedVendorId($subscription->fresh(), 'sub_OLD'));
    }

    public function test_replace_skips_latest_invoice_that_is_paid_or_not_a_cycle(): void
    {
        [, $subscription] = $this->buildStripeSubscription('sub_NEW');
        $this->latestInvoices['sub_OLD'] = ['id' => 'in_UPDATE', 'status' => 'open', 'billing_reason' => 'subscription_update'];
        $this->latestInvoices['sub_PAID'] = ['id' => 'in_PAID', 'status' => 'paid', 'billing_reason' => 'subscription_cycle'];

        $this->assertTrue($subscription->cancelReplacedVendorSubscription('stripe', 'sub_OLD', 'test'));
        $this->assertTrue($subscription->cancelReplacedVendorSubscription('stripe', 'sub_PAID', 'test'));

        $this->assertSame(0, $this->requestCount('POST', '#/v1/invoices/[^/]+/void$#'));
    }

    public function test_replace_of_already_canceled_subscription_still_voids(): void
    {
        [, $subscription] = $this->buildStripeSubscription('sub_NEW');
        $this->remoteSubscriptions['sub_OLD'] = ['id' => 'sub_OLD', 'status' => 'canceled', 'canceled_at' => time()];
        $this->latestInvoices['sub_OLD'] = ['id' => 'in_CYCLE', 'status' => 'open', 'billing_reason' => 'subscription_cycle'];

        $result = $subscription->cancelReplacedVendorSubscription('stripe', 'sub_OLD', 'test');

        $this->assertTrue($result);
        $this->assertSame(0, $this->requestCount('DELETE', '#/v1/subscriptions/sub_OLD$#'));
        $this->assertSame(1, $this->requestCount('POST', '#/v1/invoices/in_CYCLE/void$#'));
    }

    public function test_replace_voids_uncollectible_cycle_invoice(): void
    {
        [, $subscription] = $this->buildStripeSubscription('sub_NEW');
        $this->remoteSubscriptions['sub_OLD'] = ['id' => 'sub_OLD', 'status' => 'canceled', 'canceled_at' => time()];
        $this->latestInvoices['sub_OLD'] = ['id' => 'in_DUNNED', 'status' => 'uncollectible', 'billing_reason' => 'subscription_cycle'];

        $result = $subscription->cancelReplacedVendorSubscription('stripe', 'sub_OLD', 'test');

        $this->assertTrue($result);
        $this->assertSame(1, $this->requestCount('POST', '#/v1/invoices/in_DUNNED/void$#'));
    }

    public function test_plain_cancel_voids_nothing(): void
    {
        [, $subscription] = $this->buildStripeSubscription('sub_OLD');
        $this->latestInvoices['sub_OLD'] = ['id' => 'in_CYCLE', 'status' => 'open', 'billing_reason' => 'subscription_cycle'];

        $result = (new StripeSubscriptions())->cancel('sub_OLD', [
            'mode'            => 'test',
            'subscription_id' => $subscription->id,
        ]);

        $this->assertIsArray($result);
        $this->assertSame(0, $this->requestCount('POST', '#/v1/invoices/[^/]+/void$#'));
    }

    public function test_replaced_paypal_subscription_is_recorded(): void
    {
        [, $subscription] = $this->buildStripeSubscription('sub_NEW');
        $blockPayPal = function ($preempt, $args, $url) {
            return strpos($url, 'paypal.com') === false ? $preempt : new \WP_Error('http_blocked', 'test cause');
        };
        add_filter('pre_http_request', $blockPayPal, 5, 3);

        $subscription->cancelReplacedVendorSubscription('paypal', 'I-OLD', 'test');
        remove_filter('pre_http_request', $blockPayPal, 5);

        $this->assertTrue(SubscriptionManagementMode::isReplacedVendorId(Subscription::query()->find($subscription->id), 'I-OLD'));
    }

    public function test_failed_void_logs_and_cancel_still_succeeds(): void
    {
        [, $subscription] = $this->buildStripeSubscription('sub_NEW');
        $this->latestInvoices['sub_OLD'] = ['id' => 'in_CYCLE', 'status' => 'open', 'billing_reason' => 'subscription_cycle'];
        $this->voidStatusCode = 400;

        $result = $subscription->cancelReplacedVendorSubscription('stripe', 'sub_OLD', 'test');

        $this->assertTrue($result);
        $logs = $this->errorLogs($subscription);
        $this->assertCount(1, $logs);
        $this->assertStringContainsString('in_CYCLE', $logs[0]->content);
    }

    public function test_failed_lookup_logs_unchecked_invoice(): void
    {
        [, $subscription] = $this->buildStripeSubscription('sub_NEW');
        $this->getStatusCode = 400;

        $result = $subscription->cancelReplacedVendorSubscription('stripe', 'sub_OLD', 'test');

        $this->assertInstanceOf(\WP_Error::class, $result);
        $this->assertSame(0, $this->requestCount('POST', '#/v1/invoices/[^/]+/void$#'));
        $this->assertSame(0, $this->requestCount('DELETE', '#/v1/subscriptions/sub_OLD$#'));
        $titles = array_map(function ($log) {
            return $log->title;
        }, $this->errorLogs($subscription)->all());
        $this->assertContains('Old subscription invoice not checked', $titles);
    }
}
