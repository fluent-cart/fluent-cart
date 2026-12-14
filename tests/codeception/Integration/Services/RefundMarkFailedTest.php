<?php

namespace Tests\Integration\Services;

use FluentCart\App\Helpers\Status;
use FluentCart\App\Models\Activity;
use FluentCart\App\Models\Order;
use FluentCart\App\Models\OrderTransaction;
use FluentCart\App\Services\Payments\Refund;
use Tests\Support\DatabaseTestCase;
use Tests\Support\Doubles\FakeRefundGateway;
use Tests\Support\Traits\BuildsRefundFixtures;

class RefundMarkFailedTest extends DatabaseTestCase
{
    use BuildsRefundFixtures;

    public function setUp(): void
    {
        parent::setUp();
        FakeRefundGateway::register();
    }

    public function tearDown(): void
    {
        FakeRefundGateway::remove();
        parent::tearDown();
    }

    public function test_failing_the_only_refund_returns_the_order_to_paid(): void
    {
        $charge = $this->paidCharge();
        $refund = Refund::createOrRecordRefund(['vendor_charge_id' => 're_void', 'total' => 3000], $charge);
        $this->assertSame(Status::PAYMENT_PARTIALLY_REFUNDED, Order::find($charge->order_id)->payment_status);

        $paidEvents = 0;
        $countPaid = function () use (&$paidEvents) {
            $paidEvents++;
        };
        add_action('fluent_cart/order_paid', $countPaid);

        $result = Refund::markRefundFailed($refund);

        remove_action('fluent_cart/order_paid', $countPaid);

        $order = Order::find($charge->order_id);
        $this->assertSame(Status::TRANSACTION_FAILED, $result->status);
        $this->assertSame(Status::TRANSACTION_FAILED, OrderTransaction::find($refund->id)->status);
        $this->assertSame(Status::PAYMENT_PAID, $order->payment_status);
        $this->assertSame(0, (int) $order->total_refund);
        $this->assertSame(0, $this->chargeRefundedTotal($charge->id));
        $this->assertSame(10000, OrderTransaction::find($charge->id)->getMaxRefundableAmount());
        $this->assertSame(0, $paidEvents);
    }

    public function test_failing_one_of_two_refunds_keeps_the_other(): void
    {
        $charge = $this->paidCharge();
        $voided = Refund::createOrRecordRefund(['vendor_charge_id' => 're_void', 'total' => 3000], $charge);
        Refund::createOrRecordRefund(['vendor_charge_id' => 're_kept', 'total' => 2000], OrderTransaction::find($charge->id));

        Refund::markRefundFailed($voided);

        $order = Order::find($charge->order_id);
        $this->assertSame(Status::PAYMENT_PARTIALLY_REFUNDED, $order->payment_status);
        $this->assertSame(2000, (int) $order->total_refund);
        $this->assertSame(2000, $this->chargeRefundedTotal($charge->id));
    }

    public function test_failing_a_full_refund_clears_the_refunded_date(): void
    {
        $charge = $this->paidCharge();
        $refund = Refund::createOrRecordRefund(['vendor_charge_id' => 're_void', 'total' => 10000], $charge);
        $this->assertSame(Status::PAYMENT_REFUNDED, Order::find($charge->order_id)->payment_status);

        Refund::markRefundFailed($refund);

        $order = Order::find($charge->order_id);
        $this->assertSame(Status::PAYMENT_PAID, $order->payment_status);
        $this->assertEmpty($order->refunded_at);
    }

    public function test_failing_the_same_refund_twice_subtracts_once(): void
    {
        $charge = $this->paidCharge();
        $voided = Refund::createOrRecordRefund(['vendor_charge_id' => 're_void', 'total' => 3000], $charge);
        Refund::createOrRecordRefund(['vendor_charge_id' => 're_kept', 'total' => 3000], OrderTransaction::find($charge->id));

        Refund::markRefundFailed($voided);
        Refund::markRefundFailed($voided);

        $this->assertSame(3000, (int) Order::find($charge->order_id)->total_refund);
        $this->assertSame(3000, $this->chargeRefundedTotal($charge->id));
    }

    public function test_failing_a_refund_awaiting_resync_frees_the_charge_amount(): void
    {
        $charge = $this->paidCharge();
        $charge->meta = ['refunded_total' => 3000];
        $charge->save();
        $refund = OrderTransaction::query()->create([
            'order_id'         => $charge->order_id,
            'order_type'       => 'payment',
            'transaction_type' => Status::TRANSACTION_TYPE_REFUND,
            'status'           => Status::TRANSACTION_REFUNDED,
            'total'            => 3000,
            'payment_method'   => $charge->payment_method,
            'payment_mode'     => 'test',
            'currency'         => 'USD',
            'vendor_charge_id' => 're_void',
            'meta'             => ['parent_id' => $charge->id, 'local_sync' => 'pending'],
        ]);
        $this->assertTrue($refund->isAwaitingResync());

        Refund::markRefundFailed($refund);

        $order = Order::find($charge->order_id);
        $this->assertSame(0, $this->chargeRefundedTotal($charge->id));
        $this->assertSame(10000, OrderTransaction::find($charge->id)->getMaxRefundableAmount());
        $this->assertSame(Status::PAYMENT_PAID, $order->payment_status);
        $this->assertSame(0, (int) $order->total_refund);
    }

    public function test_failing_the_only_refund_of_an_order_saved_with_net_total_paid_returns_it_to_paid(): void
    {
        $charge = $this->paidCharge();
        $refund = Refund::createOrRecordRefund(['vendor_charge_id' => 're_void', 'total' => 3000], $charge);
        Order::query()->where('id', $charge->order_id)->update(['total_paid' => 7000]);

        Refund::markRefundFailed($refund);

        $order = Order::find($charge->order_id);
        $this->assertSame(Status::PAYMENT_PAID, $order->payment_status);
        $this->assertSame(0, (int) $order->total_refund);
        $this->assertSame(7000, (int) $order->total_paid);
    }

    public function test_failing_a_pending_refund_writes_an_activity(): void
    {
        $charge = $this->paidCharge();
        $refund = OrderTransaction::query()->create([
            'order_id'         => $charge->order_id,
            'order_type'       => 'payment',
            'transaction_type' => Status::TRANSACTION_TYPE_REFUND,
            'status'           => Status::TRANSACTION_PENDING,
            'total'            => 3000,
            'payment_method'   => $charge->payment_method,
            'payment_mode'     => 'test',
            'currency'         => 'USD',
            'vendor_charge_id' => 're_void',
            'meta'             => ['parent_id' => $charge->id],
        ]);
        $this->assertSame(7000, OrderTransaction::find($charge->id)->getMaxRefundableAmount());

        $result = Refund::markRefundFailed($refund);

        $activities = Activity::query()
            ->where('module_name', 'Order')
            ->where('module_id', $charge->order_id)
            ->where('title', 'Refund cancelled at the gateway')
            ->get();
        $order = Order::find($charge->order_id);
        $this->assertSame(Status::TRANSACTION_FAILED, $result->status);
        $this->assertCount(1, $activities);
        $this->assertStringContainsString('pending refund', $activities->first()->content);
        $this->assertSame(Status::PAYMENT_PAID, $order->payment_status);
        $this->assertSame(0, (int) $order->total_refund);
        $this->assertSame(10000, OrderTransaction::find($charge->id)->getMaxRefundableAmount());
    }

    public function test_a_charge_row_is_left_alone(): void
    {
        $charge = $this->paidCharge();

        $result = Refund::markRefundFailed($charge);

        $this->assertSame(Status::TRANSACTION_SUCCEEDED, $result->status);
        $this->assertSame(Status::PAYMENT_PAID, Order::find($charge->order_id)->payment_status);
    }
}
