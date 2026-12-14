<?php

namespace Tests\Integration\Services;

use FluentCart\App\Models\Order;
use FluentCart\App\Models\OrderItem;
use FluentCart\App\Services\OrderService;
use FluentCart\Framework\Support\Arr;
use Tests\Support\DatabaseTestCase;
use Tests\Support\Factory\CustomerFactory;
use Tests\Support\Factory\OrderFactory;
use Tests\Support\Factory\OrderItemFactory;
use Tests\Support\Traits\BuildsOnetimeBundles;

/**
 * One-time bundle orders placed before 2.3.2 saved only the bundle line. The admin
 * "Generate missing licenses" action restores the child lines from the bundle.
 */
class OrderServiceBundleRestoreTest extends DatabaseTestCase
{
    use BuildsOnetimeBundles;

    public function test_restores_missing_child_lines_once(): void
    {
        $childIds = $this->createBundleChildVariations();
        $variation = $this->createUnflaggedOnetimeBundle($childIds);
        $order = (new OrderFactory())->create(['customer_id' => (new CustomerFactory())->create()->id]);
        $parent = (new OrderItemFactory())->create($order->id, [
            'post_id'      => $variation->post_id,
            'object_id'    => $variation->id,
            'payment_type' => 'onetime',
            'quantity'     => 2,
        ]);

        $order = Order::query()->with('order_items')->find($order->id);
        $this->assertCount(2, Arr::get(OrderService::missingBundleChildItems((int) $order->id, $order->order_items), $parent->id, []), 'Both bundle items are missing.');

        $this->assertSame(2, OrderService::restoreMissingBundleChildItems($order), 'Two child lines are created.');

        $children = OrderItem::query()->where('order_id', $order->id)->where('payment_type', 'bundle')->get();
        $this->assertEqualsCanonicalizing($childIds, array_map('intval', $children->pluck('object_id')->all()), 'One child line per bundle item.');
        foreach ($children as $child) {
            $this->assertEquals($parent->id, Arr::get($child->line_meta, 'bundle_parent_item_id'), 'Each child points to the bundle line.');
            $this->assertSame(2, (int) $child->quantity, 'A child takes the bundle line quantity.');
            $this->assertSame(0, (int) $child->line_total, 'A child line costs nothing.');
        }
        $this->assertEqualsCanonicalizing($children->pluck('id')->all(), Arr::get($parent->fresh()->line_meta, 'bundle_item_ids', []), 'The bundle line lists its children.');

        $this->assertSame(0, OrderService::restoreMissingBundleChildItems($order->fresh()), 'A second run adds nothing.');
        $this->assertSame(3, OrderItem::query()->where('order_id', $order->id)->count());
    }

    public function test_plain_product_line_has_nothing_to_restore(): void
    {
        $order = (new OrderFactory())->create(['customer_id' => (new CustomerFactory())->create()->id]);
        (new OrderItemFactory())->create($order->id);

        $order = Order::query()->with('order_items')->find($order->id);
        $this->assertSame([], OrderService::missingBundleChildItems((int) $order->id, $order->order_items));
        $this->assertSame(0, OrderService::restoreMissingBundleChildItems($order));
    }

    public function test_restores_the_children_sold_not_the_current_ones(): void
    {
        [$a, $b] = $this->createBundleChildVariations();
        [$c] = $this->createBundleChildVariations();
        $variation = $this->createUnflaggedOnetimeBundle([$a, $b]);
        $order = (new OrderFactory())->create(['customer_id' => (new CustomerFactory())->create()->id]);
        (new OrderItemFactory())->create($order->id, [
            'post_id'      => $variation->post_id,
            'object_id'    => $variation->id,
            'payment_type' => 'onetime',
            'other_info'   => ['payment_type' => 'onetime', 'bundle_child_ids' => [$a, $b]],
        ]);
        // The store changed the bundle after the sale.
        $variation->other_info = array_merge($variation->other_info, ['bundle_child_ids' => [$a, $c]]);
        $variation->save();

        OrderService::restoreMissingBundleChildItems(Order::query()->with('order_items')->find($order->id));

        $restored = OrderItem::query()->where('order_id', $order->id)->where('payment_type', 'bundle')->pluck('object_id')->all();
        $this->assertEqualsCanonicalizing([$a, $b], array_map('intval', $restored));
    }

    public function test_a_sale_with_no_children_restores_nothing(): void
    {
        $childIds = $this->createBundleChildVariations();
        $variation = $this->createUnflaggedOnetimeBundle($childIds);
        $order = (new OrderFactory())->create(['customer_id' => (new CustomerFactory())->create()->id]);
        (new OrderItemFactory())->create($order->id, [
            'post_id'      => $variation->post_id,
            'object_id'    => $variation->id,
            'payment_type' => 'onetime',
            'other_info'   => ['payment_type' => 'onetime', 'bundle_child_ids' => []],
        ]);

        $this->assertSame(0, OrderService::restoreMissingBundleChildItems(Order::query()->with('order_items')->find($order->id)));
    }
}
