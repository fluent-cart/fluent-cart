<?php

namespace Tests\Integration\Helpers;

use FluentCart\App\Helpers\AdminOrderProcessor;
use FluentCart\App\Helpers\CheckoutProcessor;
use Tests\Support\DatabaseTestCase;
use Tests\Support\Factory\CustomerFactory;

/**
 * Board 24127: a simple product's variation repeats the product title, so its
 * subscription is named once ("Raum"), not "Raum - Raum".
 */
class SubscriptionItemNameTest extends DatabaseTestCase
{
    public static function cases(): array
    {
        return [
            'checkout, simple product'    => [CheckoutProcessor::class, 'Raum', 'Raum', 'Raum'],
            'checkout, variation'         => [CheckoutProcessor::class, 'Raum', 'Large', 'Raum - Large'],
            'admin order, simple product' => [AdminOrderProcessor::class, 'Raum', 'Raum', 'Raum'],
            'admin order, variation'      => [AdminOrderProcessor::class, 'Raum', 'Large', 'Raum - Large'],
        ];
    }

    /** @dataProvider cases */
    public function test_subscription_item_name(string $processorClass, string $productTitle, string $variationTitle, string $expected): void
    {
        $customer = (new CustomerFactory())->create();

        $processor = new $processorClass([$this->subscriptionItem($productTitle, $variationTitle)], [
            'customer_id'    => $customer->id,
            'payment_method' => 'offline_payment',
        ]);
        $processor->createDraftOrder();

        $this->assertSame($expected, $processor->getSubscription()->item_name);
    }

    private function subscriptionItem(string $productTitle, string $variationTitle): array
    {
        return [
            'object_id'        => 1,
            'post_id'          => 1,
            'quantity'         => 1,
            'unit_price'       => 5000,
            'price'            => 5000,
            'subtotal'         => 5000,
            'line_total'       => 5000,
            'discount_total'   => 0,
            'coupon_discount'  => 0,
            'manual_discount'  => 0,
            'tax_amount'       => 0,
            'shipping_charge'  => 0,
            'cost'             => 0,
            'post_title'       => $productTitle,
            'product_title'    => $productTitle,
            'title'            => $variationTitle,
            'variation_title'  => $variationTitle,
            'fulfillment_type' => 'digital',
            'other_info'       => [
                'payment_type'    => 'subscription',
                'repeat_interval' => 'monthly',
                'times'           => 0,
                'trial_days'      => 0,
                'signup_fee'      => 0,
                'recurring_tax'   => 0,
            ],
        ];
    }
}
