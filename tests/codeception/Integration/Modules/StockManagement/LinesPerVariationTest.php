<?php

namespace Tests\Integration\Modules\StockManagement;

use FluentCart\Api\ModuleSettings;
use FluentCart\App\Helpers\Helper;
use FluentCart\App\Helpers\Status;
use FluentCart\App\Models\Order;
use FluentCart\App\Models\OrderItem;
use FluentCart\App\Models\OrderMeta;
use FluentCart\App\Models\ProductVariation;
use FluentCart\App\Modules\StockManagement\StockManagement;
use lucatume\WPBrowser\TestCase\WPTestCase;
use Tests\Support\Factory\CustomerFactory;
use Tests\Support\Factory\OrderFactory;
use Tests\Support\Factory\OrderItemFactory;
use Tests\Support\Factory\ProductFactory;

/**
 * An order can hold several lines of one variation (the cart keeps them apart with
 * matched_args). Stock is counted per variation, so every line must count.
 */
class LinesPerVariationTest extends WPTestCase
{
    private StockManagement $module;

    public function setUp(): void
    {
        parent::setUp();
        // fct_* tables are not rolled back by WPTestCase.
        global $wpdb;
        foreach (['fct_product_variations', 'fct_product_details', 'fct_order_items', 'fct_order_meta', 'fct_orders'] as $table) {
            $wpdb->query('TRUNCATE TABLE `' . $wpdb->prefix . $table . '`');
        }
        delete_option(ModuleSettings::MODULE_SETTINGS_OPTION);
        ModuleSettings::getAllSettings(false);

        $this->module = new StockManagement();
    }

    private function makeVariant(string $fulfillment, array $stock = []): ProductVariation
    {
        $product = (new ProductFactory())
            ->withDetailAttributes(['manage_stock' => 1, 'stock_availability' => Helper::IN_STOCK])
            ->withVariantAttributes(array_merge([
                'manage_stock'     => 1,
                'fulfillment_type' => $fulfillment,
                'total_stock'      => 10,
                'available'        => 10,
                'committed'        => 0,
                'on_hold'          => 0,
                'stock_status'     => Helper::IN_STOCK,
            ], $stock))
            ->create();

        return $product->variants->first();
    }

    private function makeOrder(ProductVariation $variant, array $quantities, array $orderOverrides = []): Order
    {
        $customer = (new CustomerFactory())->create();
        $order = (new OrderFactory())->create(array_merge([
            'customer_id'     => $customer->id,
            'shipping_status' => Status::SHIPPING_UNSHIPPED,
        ], $orderOverrides));

        foreach ($quantities as $quantity) {
            (new OrderItemFactory())->create($order->id, [
                'post_id'          => $variant->post_id,
                'object_id'        => $variant->id,
                'quantity'         => $quantity,
                'fulfillment_type' => $variant->fulfillment_type,
            ]);
        }

        return Order::query()->with('order_items')->find($order->id);
    }

    private function create(Order $order): void
    {
        $this->module->manageStockOnOrderCreated(['order' => $order, 'prev_order' => null]);
    }

    /**
     * The state a correct reservation leaves: every unit held, recorded under the first line.
     */
    private function holdAll(Order $order, string $bucket = 'on_hold'): void
    {
        $total = (int) $order->order_items->sum('quantity');
        OrderMeta::query()->create([
            'order_id'   => $order->id,
            'meta_key'   => 'stock_movement',
            'meta_value' => [$order->order_items->first()->id => [$bucket => $total]],
        ]);
    }

    private function stock(ProductVariation $variant): array
    {
        $fresh = ProductVariation::query()->find($variant->id);

        return [(int) $fresh->available, (int) $fresh->on_hold, (int) $fresh->committed];
    }

    private function ledgerTotal(Order $order, string $key): int
    {
        $movement = OrderMeta::query()->where('order_id', $order->id)->where('meta_key', 'stock_movement')->value('meta_value');
        $total = 0;
        foreach ((array) $movement as $entry) {
            $total += (int) ($entry[$key] ?? 0);
        }

        return $total;
    }

    public function test_order_created_holds_every_line(): void
    {
        $variant = $this->makeVariant('physical');
        $order = $this->makeOrder($variant, [2, 1]);

        $this->create($order);

        $this->assertSame([7, 3, 0], $this->stock($variant), '[available, on_hold, committed]');
        $this->assertSame(3, $this->ledgerTotal($order, 'on_hold'));
    }

    public function test_order_paid_commits_every_line(): void
    {
        $variant = $this->makeVariant('digital', ['available' => 7, 'on_hold' => 3]);
        $order = $this->makeOrder($variant, [2, 1]);
        $this->holdAll($order);

        $this->module->manageStockOnOrderPaid(['order' => $order]);

        $this->assertSame([7, 0, 3], $this->stock($variant));
        $this->assertSame(3, $this->ledgerTotal($order, 'committed'));
        $this->assertSame(0, $this->ledgerTotal($order, 'on_hold'));
    }

    public function test_delivery_commits_every_line(): void
    {
        $variant = $this->makeVariant('physical', ['available' => 7, 'on_hold' => 3]);
        $order = $this->makeOrder($variant, [2, 1]);
        $this->holdAll($order);

        $this->module->manageStockOnShippingStatusChanged([
            'order'      => $order,
            'old_status' => Status::SHIPPING_UNSHIPPED,
            'new_status' => Status::SHIPPING_DELIVERED,
        ]);

        $this->assertSame([7, 0, 3], $this->stock($variant));
        $this->assertSame(3, $this->ledgerTotal($order, 'committed'));
    }

    public function test_cancel_returns_every_line(): void
    {
        $variant = $this->makeVariant('physical', ['available' => 7, 'on_hold' => 3]);
        $order = $this->makeOrder($variant, [2, 1]);
        $this->holdAll($order);

        $this->module->manageStockOnOrderStatusChanged(['order' => $order, 'new_status' => 'canceled']);

        $this->assertSame([10, 0, 0], $this->stock($variant));
        $this->assertSame(0, $this->ledgerTotal($order, 'on_hold'));
    }

    public function test_refund_of_both_lines_returns_every_unit(): void
    {
        $variant = $this->makeVariant('physical', ['available' => 7, 'on_hold' => 3]);
        $order = $this->makeOrder($variant, [2, 1]);
        $this->holdAll($order);
        [$first, $second] = $order->order_items->pluck('id')->all();

        $this->module->manageStockOnOrderRefunded([
            'order'              => $order,
            'manage_stock'       => true,
            'new_refunded_items' => [
                ['id' => $first, 'variation_id' => $variant->id, 'restore_quantity' => 2, 'restock_type' => 'cancel', 'shipped_qty' => 0],
                ['id' => $second, 'variation_id' => $variant->id, 'restore_quantity' => 1, 'restock_type' => 'cancel', 'shipped_qty' => 0],
            ],
        ]);

        $this->assertSame([10, 0, 0], $this->stock($variant));
        $this->assertSame(0, $this->ledgerTotal($order, 'on_hold'));
    }

    public function test_order_update_compares_every_line(): void
    {
        $variant = $this->makeVariant('physical', ['available' => 7, 'on_hold' => 3]);
        $oldOrder = $this->makeOrder($variant, [2, 1]);
        $newOrder = $this->makeOrder($variant, [3, 1]);

        $this->module->manageStockOnOrderUpdated(['order' => $newOrder, 'old_order' => $oldOrder]);

        $this->assertSame([6, 4, 0], $this->stock($variant), 'one more unit held: 3 → 4');
    }

    public function test_cancel_of_an_order_held_before_the_fix_returns_only_the_held_unit(): void
    {
        // The old handler held only the last line and wrote the ledger under it.
        $variant = $this->makeVariant('physical', ['available' => 9, 'on_hold' => 1]);
        $order = $this->makeOrder($variant, [2, 1]);
        $last = $order->order_items->last()->id;
        OrderMeta::query()->create([
            'order_id'   => $order->id,
            'meta_key'   => 'stock_movement',
            'meta_value' => [$last => ['on_hold' => 1]],
        ]);

        $this->module->manageStockOnOrderStatusChanged(['order' => $order, 'new_status' => 'canceled']);

        $this->assertSame([10, 0, 0], $this->stock($variant), 'never return more than the order took');
    }

    /**
     * An order held before lines were summed: lines of 2 and 1, but only the last line's 1 unit
     * was held, recorded under that line.
     */
    private function makeHeldBeforeTheFix(string $fulfillment): array
    {
        $variant = $this->makeVariant($fulfillment, ['available' => 9, 'on_hold' => 1]);
        $order = $this->makeOrder($variant, [2, 1]);
        OrderMeta::query()->create([
            'order_id'   => $order->id,
            'meta_key'   => 'stock_movement',
            'meta_value' => [$order->order_items->last()->id => ['on_hold' => 1]],
        ]);

        return [$variant, $order];
    }

    public function test_delivery_of_an_order_held_before_the_fix_moves_only_the_held_unit(): void
    {
        [$variant, $order] = $this->makeHeldBeforeTheFix('physical');

        $this->module->manageStockOnShippingStatusChanged([
            'order'      => $order,
            'old_status' => Status::SHIPPING_UNSHIPPED,
            'new_status' => Status::SHIPPING_DELIVERED,
        ]);

        $this->assertSame([9, 0, 1], $this->stock($variant));
    }

    public function test_payment_of_an_order_held_before_the_fix_commits_only_the_held_unit(): void
    {
        [$variant, $order] = $this->makeHeldBeforeTheFix('digital');

        $this->module->manageStockOnOrderPaid(['order' => $order]);

        $this->assertSame([9, 0, 1], $this->stock($variant));
    }

    public function test_edit_of_an_order_held_before_the_fix_compares_with_the_held_unit(): void
    {
        [$variant, $order] = $this->makeHeldBeforeTheFix('physical');
        $oldOrder = Order::query()->with('order_items')->find($order->id);
        OrderItem::query()->where('id', $order->order_items->first()->id)->delete();
        $newOrder = Order::query()->with('order_items')->find($order->id);

        $this->module->manageStockOnOrderUpdated(['order' => $newOrder, 'old_order' => $oldOrder]);

        $this->assertSame([9, 1, 0], $this->stock($variant), 'the remaining 1-unit line is the unit held');
    }

    public function test_edit_after_a_partial_refund_holds_only_the_units_kept(): void
    {
        $variant = $this->makeVariant('physical');
        $order = $this->makeOrder($variant, [3]);
        $this->create($order);
        $item = $order->order_items->first();
        $this->module->manageStockOnOrderRefunded([
            'order'              => $order,
            'manage_stock'       => true,
            'new_refunded_items' => [
                ['id' => $item->id, 'variation_id' => $variant->id, 'restore_quantity' => 1, 'restock_type' => 'cancel', 'shipped_qty' => 0],
            ],
        ]);
        $this->assertSame([8, 2, 0], $this->stock($variant), 'precondition: one unit refunded');

        // The same order, quantity 3 → 4, with one unit already refunded: 3 units are kept, so 1 more is held.
        $oldOrder = Order::query()->with('order_items')->find($order->id);
        OrderItem::query()->where('id', $item->id)->update([
            'quantity'  => 4,
            'line_meta' => ['refunded_quantity' => 1],
        ]);
        $newOrder = Order::query()->with('order_items')->find($order->id);

        $this->module->manageStockOnOrderUpdated(['order' => $newOrder, 'old_order' => $oldOrder]);

        $this->assertSame([7, 3, 0], $this->stock($variant));
    }

    public function test_shipment_delete_releases_a_refunded_unit_of_the_second_line(): void
    {
        $variant = $this->makeVariant('physical', ['available' => 7, 'committed' => 3]);
        $order = $this->makeOrder($variant, [2, 1], ['shipping_status' => Status::SHIPPING_DELIVERED]);
        $this->holdAll($order, 'committed');
        $second = $order->order_items->last()->id;

        $this->module->releaseUnshippedRefunds($order, [$second => 1]);

        $this->assertSame([7, 0, 2], $this->stock($variant), 'one committed unit released, not restocked');
        $this->assertSame(2, $this->ledgerTotal($order, 'committed'));
    }
}
