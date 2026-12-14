<?php

namespace Tests\Integration\Resources;

use FluentCart\Api\Resource\OrderResource;
use FluentCart\App\Helpers\Helper;
use FluentCart\App\Helpers\Status;
use FluentCart\App\Models\ProductVariation;
use FluentCart\App\Modules\StockManagement\StockManagement;
use Tests\Support\DatabaseTestCase;
use Tests\Support\Factory\CustomerFactory;
use Tests\Support\Factory\OrderFactory;
use Tests\Support\Factory\OrderItemFactory;
use Tests\Support\Factory\ProductFactory;
use Tests\Support\Traits\PlacesStockedOrders;

/**
 * Deleting an order returns its units to stock, so it must fire
 * fluent_cart/product_stock_changed. Rebuild hooks and other
 * stock listeners depend on it.
 */
class OrderRestockStockChangedTest extends DatabaseTestCase
{
    use PlacesStockedOrders;

    private $stockModule;

    protected function setUp(): void
    {
        parent::setUp();
        // The suite boots with stock management off; the restock paths under test need it on
        $settings = get_option(\FluentCart\Api\ModuleSettings::MODULE_SETTINGS_OPTION, []);
        $settings = is_array($settings) ? $settings : [];
        $settings['stock_management'] = ['active' => 'yes'];
        update_option(\FluentCart\Api\ModuleSettings::MODULE_SETTINGS_OPTION, $settings);
        \FluentCart\Api\ModuleSettings::getAllSettings(false);
        $this->stockModule = new StockManagement();
        add_action('fluent_cart/order_status_changed', [$this->stockModule, 'manageStockOnOrderStatusChanged']);
    }

    protected function tearDown(): void
    {
        remove_action('fluent_cart/order_status_changed', [$this->stockModule, 'manageStockOnOrderStatusChanged']);
        $settings = get_option(\FluentCart\Api\ModuleSettings::MODULE_SETTINGS_OPTION, []);
        if (is_array($settings)) {
            unset($settings['stock_management']);
            update_option(\FluentCart\Api\ModuleSettings::MODULE_SETTINGS_OPTION, $settings);
        }
        \FluentCart\Api\ModuleSettings::getAllSettings(false);
        parent::tearDown();
    }

    public function test_resource_delete_of_a_bundle_order_names_every_restocked_child(): void
    {
        $children = [];
        foreach ([30, 20] as $price) {
            $children[] = (new ProductFactory())
                ->withDetailAttributes(['manage_stock' => 1])
                ->withVariantAttributes([
                    'item_price'   => Helper::toCent($price),
                    'manage_stock' => 1,
                    'stock_status' => 'in-stock',
                    'available'    => 8,
                    'total_stock'  => 10,
                    'on_hold'      => 2,
                    'committed'    => 0,
                ])
                ->create();
        }
        $bundle = (new ProductFactory())->createBundle([
            (int) $children[0]->variants->first()->id,
            (int) $children[1]->variants->first()->id,
        ]);
        $bundleVariant = $bundle->variants->first();
        ProductVariation::query()->where('id', $bundleVariant->id)->update([
            'manage_stock' => 1,
            'available'    => 10,
            'total_stock'  => 10,
            'stock_status' => 'in-stock',
        ]);
        [$orderId] = $this->buildPendingOrderWithReservedStock(
            (int) (new CustomerFactory())->create()->id,
            (int) $bundle->ID,
            (int) $bundleVariant->id,
            2,
            Helper::toCent(50),
            'digital',
            Status::ORDER_MODE_TEST
        );

        $fired = [];
        $listener = function ($payload) use (&$fired) {
            $fired[] = array_map('intval', (array) $payload['post_ids']);
        };
        add_action('fluent_cart/product_stock_changed', $listener);
        try {
            $result = OrderResource::delete($orderId);
        } finally {
            remove_action('fluent_cart/product_stock_changed', $listener);
        }

        $this->assertNotInstanceOf(\WP_Error::class, $result, 'The delete must succeed.');
        foreach ($children as $child) {
            $this->assertSame(10, (int) ProductVariation::query()->find($child->variants->first()->id)->available, 'Each bundle child gets its 2 reserved units back.');
        }
        $expected = [(int) $bundle->ID, (int) $children[0]->ID, (int) $children[1]->ID];
        sort($expected);
        $this->assertCount(1, $fired, 'The delete fires fluent_cart/product_stock_changed once.');
        $named = $fired[0];
        sort($named);
        $this->assertSame($expected, $named, 'The event names the bundle and every restocked child.');
    }

    // Admin create, admin edit and the checkout name their products through this list
    public function test_the_order_product_list_names_bundle_children(): void
    {
        $children = [];
        foreach ([30, 20] as $price) {
            $children[] = (new ProductFactory())
                ->withVariantAttributes(['item_price' => Helper::toCent($price), 'manage_stock' => 1, 'available' => 10, 'total_stock' => 10])
                ->create();
        }
        $bundle = (new ProductFactory())->createBundle([
            (int) $children[0]->variants->first()->id,
            (int) $children[1]->variants->first()->id,
        ]);
        [$orderId] = $this->buildPendingOrderWithReservedStock(
            (int) (new CustomerFactory())->create()->id,
            (int) $bundle->ID,
            (int) $bundle->variants->first()->id,
            1,
            Helper::toCent(50),
            'digital',
            Status::ORDER_MODE_TEST
        );

        $named = array_map('intval', \FluentCart\App\Services\OrderService::pluckProductIds(\FluentCart\App\Models\Order::query()->find($orderId)));
        sort($named);
        $expected = [(int) $bundle->ID, (int) $children[0]->ID, (int) $children[1]->ID];
        sort($expected);

        $this->assertSame($expected, $named, 'The list names the bundle and each child product.');

        // The admin edit path passes order lines as arrays
        $lines = \FluentCart\App\Models\Order::query()->find($orderId)->order_items->toArray();
        $fromLines = array_map('intval', \FluentCart\App\Services\OrderService::productIdsWithBundleChildren($lines));
        sort($fromLines);
        $this->assertSame($expected, $fromLines, 'Order line arrays name the bundle and each child product.');
    }

    public function test_deleting_an_order_fires_stock_changed_for_its_products(): void
    {
        $product = (new ProductFactory())->create();
        $order = (new OrderFactory())->create([
            'customer_id'    => (new CustomerFactory())->create()->id,
            'status'         => Status::ORDER_CANCELED,
            'payment_status' => Status::PAYMENT_PENDING,
        ]);
        (new OrderItemFactory())->create($order->id, [
            'post_id'   => $product->ID,
            'object_id' => $product->variants->first()->id,
        ]);

        $fired = [];
        $listener = function ($payload) use (&$fired) {
            $fired[] = array_map('intval', $payload['post_ids']);
        };
        add_action('fluent_cart/product_stock_changed', $listener);

        $result = OrderResource::delete($order->id);

        remove_action('fluent_cart/product_stock_changed', $listener);

        $this->assertNotInstanceOf(\WP_Error::class, $result, 'The delete must succeed.');
        $this->assertSame([[(int) $product->ID]], $fired, 'Deleting the order must fire StockChanged once, naming its product.');
    }

    public function test_update_statuses_fires_stock_changed_once_on_cancel_and_not_without_a_restock(): void
    {
        $product = (new ProductFactory())
            ->withDetailAttributes(['manage_stock' => 1])
            ->withVariantAttributes(['manage_stock' => 1, 'stock_status' => 'in-stock', 'available' => 10, 'total_stock' => 10, 'on_hold' => 0, 'committed' => 0])
            ->create();
        $variant = $product->variants->first();
        [$orderId] = $this->buildPendingOrderWithReservedStock(
            (int) (new CustomerFactory())->create()->id,
            (int) $product->ID,
            (int) $variant->id,
            2,
            Helper::toCent(10)
        );

        $fired = [];
        $listener = function ($payload) use (&$fired) {
            $fired[] = array_map('intval', (array) $payload['post_ids']);
        };
        add_action('fluent_cart/product_stock_changed', $listener);
        try {
            $processing = OrderResource::updateStatuses([
                'order'                 => \FluentCart\App\Models\Order::query()->with('order_items')->find($orderId),
                'action'                => 'change_order_status',
                'statuses'              => ['order_status' => Status::ORDER_PROCESSING],
                'statuses.order_status' => Status::ORDER_PROCESSING,
                'manage_stock'          => 'true',
            ]);
            $afterProcessing = $fired;

            $canceled = OrderResource::updateStatuses([
                'order'                 => \FluentCart\App\Models\Order::query()->with('order_items')->find($orderId),
                'action'                => 'change_order_status',
                'statuses'              => ['order_status' => Status::ORDER_CANCELED],
                'statuses.order_status' => Status::ORDER_CANCELED,
                'manage_stock'          => 'true',
            ]);
        } finally {
            remove_action('fluent_cart/product_stock_changed', $listener);
        }

        $this->assertNotInstanceOf(\WP_Error::class, $processing, 'The status change must succeed.');
        $this->assertNotInstanceOf(\WP_Error::class, $canceled, 'The cancel must succeed.');
        $this->assertSame([], $afterProcessing, 'A status change that moves no stock fires no stock event.');
        $this->assertSame(10, (int) $variant->fresh()->available, 'The cancel returns the 2 reserved units.');
        $this->assertSame([[(int) $product->ID]], $fired, 'The cancel fires fluent_cart/product_stock_changed once, naming its product.');
    }

    public function test_a_shipping_status_change_fires_no_stock_event(): void
    {
        // Shipping moves units between on_hold and committed only; available, what listeners show, never changes
        $product = (new ProductFactory())
            ->withDetailAttributes(['manage_stock' => 1])
            ->withVariantAttributes(['manage_stock' => 1, 'fulfillment_type' => 'physical', 'stock_status' => 'in-stock', 'available' => 10, 'total_stock' => 10, 'on_hold' => 0, 'committed' => 0])
            ->create();
        $variant = $product->variants->first();
        [$orderId] = $this->buildPendingOrderWithReservedStock(
            (int) (new CustomerFactory())->create()->id,
            (int) $product->ID,
            (int) $variant->id,
            2,
            Helper::toCent(10),
            'physical'
        );

        $fired = [];
        $listener = function ($payload) use (&$fired) {
            $fired[] = array_map('intval', (array) $payload['post_ids']);
        };
        add_action('fluent_cart/product_stock_changed', $listener);
        try {
            $result = OrderResource::updateStatuses([
                'order'                    => \FluentCart\App\Models\Order::query()->with('order_items')->find($orderId),
                'action'                   => 'change_shipping_status',
                'statuses'                 => ['shipping_status' => Status::SHIPPING_SHIPPED],
                'statuses.shipping_status' => Status::SHIPPING_SHIPPED,
                'manage_stock'             => 'true',
            ]);
        } finally {
            remove_action('fluent_cart/product_stock_changed', $listener);
        }

        $this->assertNotInstanceOf(\WP_Error::class, $result, 'The shipping status change must succeed.');
        $this->assertSame(Status::SHIPPING_SHIPPED, \FluentCart\App\Models\Order::query()->find($orderId)->shipping_status, 'The order is shipped.');
        $this->assertSame(8, (int) $variant->fresh()->available, 'Shipping leaves available stock as it was.');
        $this->assertSame([], $fired, 'A shipping status change fires no stock event.');
    }

    public function test_cancel_restock_outside_update_statuses_fires_stock_changed(): void
    {
        // A gateway webhook or a subscription cancel reaches only the order_status_changed listener
        $product = (new ProductFactory())->withVariantAttributes(['manage_stock' => 1, 'available' => 5])->create();
        $order = (new OrderFactory())->create([
            'customer_id' => (new CustomerFactory())->create()->id,
            'status'      => Status::ORDER_CANCELED,
        ]);
        (new OrderItemFactory())->create($order->id, [
            'post_id'   => $product->ID,
            'object_id' => $product->variants->first()->id,
        ]);

        $fired = [];
        $listener = function ($payload) use (&$fired) {
            $fired[] = array_map('intval', $payload['post_ids']);
        };
        add_action('fluent_cart/product_stock_changed', $listener);

        (new StockManagement())->manageStockOnOrderStatusChanged([
            'new_status' => Status::ORDER_CANCELED,
            'order'      => $order->load('order_items'),
        ]);

        remove_action('fluent_cart/product_stock_changed', $listener);

        $this->assertSame(6, (int) $product->variants->first()->fresh()->available, 'The cancel must return the unit to stock.');
        $this->assertSame([[(int) $product->ID]], $fired, 'The cancel restock must fire StockChanged once, naming its product.');
    }
}
