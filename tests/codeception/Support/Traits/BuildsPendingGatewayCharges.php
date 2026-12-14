<?php

namespace Tests\Support\Traits;

use FluentCart\App\Helpers\Status;
use FluentCart\App\Models\Order;
use FluentCart\App\Models\OrderTransaction;
use Tests\Support\Factory\CustomerFactory;
use Tests\Support\Factory\OrderFactory;
use Tests\Support\Factory\OrderTransactionFactory;

/**
 * A pending order with one pending charge transaction, as a gateway leaves it
 * between place-order and the buyer's confirmation.
 */
trait BuildsPendingGatewayCharges
{
    /**
     * @param array<string, mixed> $transactionOverrides extra fct_order_transactions columns
     * @return array{0: Order, 1: OrderTransaction}
     */
    protected function pendingGatewayCharge(string $paymentMethod, int $totalCents, array $transactionOverrides = []): array
    {
        $customer = (new CustomerFactory())->create();
        $order = (new OrderFactory())->create([
            'customer_id'    => $customer->id,
            'payment_method' => $paymentMethod,
            'currency'       => 'USD',
            'total_amount'   => $totalCents,
            'mode'           => Status::ORDER_MODE_TEST,
            'status'         => Status::ORDER_ON_HOLD,
            'payment_status' => Status::PAYMENT_PENDING,
        ]);
        $transaction = (new OrderTransactionFactory())->create($order->id, array_merge([
            'payment_method'      => $paymentMethod,
            'payment_method_type' => $paymentMethod,
            'payment_mode'        => Status::ORDER_MODE_TEST,
            'currency'            => 'USD',
            'total'               => $totalCents,
            'status'              => Status::TRANSACTION_PENDING,
        ], $transactionOverrides));

        return [$order, $transaction];
    }
}
