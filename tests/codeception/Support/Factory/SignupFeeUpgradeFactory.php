<?php

namespace Tests\Support\Factory;

use FluentCart\App\Models\Order;

class SignupFeeUpgradeFactory
{
    public function create(int $plan = 20000, int $fee = 75000, int $discount = 0, int $days = 30): array
    {
        $from = (new ProductFactory())->withVariantAttributes([
            'item_price' => $plan,
            'payment_type' => 'subscription',
            'other_info' => ['payment_type' => 'subscription', 'repeat_interval' => 'monthly', 'signup_fee' => $fee],
        ])->create();
        $to = (new ProductFactory())->withVariantAttributes([
            'item_price' => 51000,
            'payment_type' => 'subscription',
            'other_info' => ['payment_type' => 'subscription', 'repeat_interval' => 'monthly', 'signup_fee' => 75000],
        ])->create();
        $customer = (new CustomerFactory())->createWithUser();
        $order = (new OrderFactory())->create([
            'customer_id' => $customer->id,
            'type' => 'subscription',
            'status' => 'completed',
            'payment_status' => 'paid',
            'currency' => 'USD',
            'tax_behavior' => 1,
            'subtotal' => $plan + $fee,
            'total_amount' => $plan + $fee - $discount,
            'total_paid' => $plan + $fee - $discount,
            'config' => ['upgrade_discount' => $discount],
        ]);
        $item = (new OrderItemFactory())->create($order->id, [
            'post_id' => $from->ID,
            'object_id' => $from->variants->first()->id,
            'payment_type' => 'subscription',
            'unit_price' => $plan,
            'subtotal' => $plan,
            'line_total' => $plan,
            'other_info' => ['payment_type' => 'subscription'],
        ]);
        $feeItem = (new OrderItemFactory())->create($order->id, [
            'post_id' => $from->ID,
            'object_id' => $item->object_id,
            'payment_type' => 'signup_fee',
            'unit_price' => $fee,
            'subtotal' => $fee,
            'line_total' => $fee,
            'line_meta' => ['parent_item_id' => $item->id],
        ]);
        $item->line_meta = ['additional_item_ids' => [$feeItem->id]];
        $item->save();
        $subscription = (new SubscriptionFactory())->create([
            'customer_id' => $customer->id,
            'parent_order_id' => $order->id,
            'product_id' => $from->ID,
            'variation_id' => $item->object_id,
            'recurring_amount' => $plan,
            'recurring_total' => $plan,
            'signup_fee' => $fee,
            'next_billing_date' => gmdate('Y-m-d H:i:s', time() + $days * DAY_IN_SECONDS),
        ]);
        $path = (new MetaFactory())->createVariantUpgradePath($item->object_id, [$to->variants->first()->id], true, 750);
        $order = Order::query()->find($order->id);

        return compact('from', 'to', 'customer', 'order', 'item', 'feeItem', 'subscription', 'path');
    }
}
