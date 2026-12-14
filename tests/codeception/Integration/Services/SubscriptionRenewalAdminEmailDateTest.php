<?php

namespace Tests\Integration\Services;

use FluentCart\Api\StoreSettings;
use FluentCart\App\App;
use FluentCart\App\Helpers\Status;
use FluentCart\App\Models\Order;
use FluentCart\App\Models\OrderTransaction;
use FluentCart\App\Services\DateTime\DateFormatter;
use lucatume\WPBrowser\TestCase\WPTestCase;
use Tests\Support\Factory\CustomerFactory;
use Tests\Support\Factory\OrderFactory;
use Tests\Support\Factory\OrderTransactionFactory;
use Tests\Support\Factory\ProductFactory;
use Tests\Support\Factory\SubscriptionFactory;
use Tests\Support\Traits\ConfiguresStoreOrderMode;

/**
 * The admin renewal email gets the renewal order, which stores no checkout
 * timezone. Its renewal date uses the order that started the subscription.
 */
class SubscriptionRenewalAdminEmailDateTest extends WPTestCase
{
    use ConfiguresStoreOrderMode;

    public function tearDown(): void
    {
        parent::tearDown();
        StoreSettings::clearCache();
    }

    public function test_renewal_date_is_in_the_checkout_timezone()
    {
        $this->setStoreSetting('timezone_source', 'fluent_cart');
        $renewedAt = '2028-10-14 20:00:00';

        $customer = (new CustomerFactory())->create();
        $parentOrder = (new OrderFactory())->create(['customer_id' => $customer->id, 'config' => ['user_tz' => 'Asia/Dhaka']]);
        $product = (new ProductFactory())
            ->withVariantAttributes(['payment_type' => 'subscription'])
            ->create();
        $subscription = (new SubscriptionFactory())->create([
            'customer_id'     => $customer->id,
            'parent_order_id' => $parentOrder->id,
            'product_id'      => $product->ID,
            'variation_id'    => $product->variants->first()->id,
        ]);
        $renewalOrder = (new OrderFactory())->create([
            'customer_id' => $customer->id,
            'type'        => Status::ORDER_TYPE_RENEWAL,
            'parent_id'   => $parentOrder->id,
        ]);
        $transaction = (new OrderTransactionFactory())->create($renewalOrder->id, ['subscription_id' => $subscription->id]);
        OrderTransaction::query()->where('id', $transaction->id)->update(['created_at' => $renewedAt]);

        $html = (string) App::make('view')->make('emails.subscription.renewal.admin', [
            'subscription' => $subscription,
            'order'        => Order::query()->find($renewalOrder->id),
        ]);

        $dhaka = DateFormatter::format($renewedAt, true, 'Asia/Dhaka');
        $utc = DateFormatter::format($renewedAt, true, 'UTC');
        $this->assertNotSame($dhaka, $utc);
        $this->assertStringContainsString($dhaka, $html);
        $this->assertStringNotContainsString($utc, $html);
    }
}
