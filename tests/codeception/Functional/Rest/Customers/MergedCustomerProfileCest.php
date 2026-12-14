<?php

namespace Tests\Functional\Rest\Customers;

use FluentCart\App\Models\Customer;
use FluentCart\App\Models\Order;
use PHPUnit\Framework\Assert;
use Tests\Support\Factory\CustomerFactory;
use Tests\Support\Factory\OrderFactory;
use Tests\Support\FunctionalTester;

class MergedCustomerProfileCest
{
    public function verificationConsolidatesHistoricalProfilesAndShowsTheSurvivor(FunctionalTester $I): void
    {
        $I->loginAsSuperAdmin();
        $target = (new CustomerFactory())->createWithUser();
        $source = (new CustomerFactory())->create(['user_id' => $target->user_id, 'email' => 'historic-profile@example.test', 'purchase_count' => 121, 'ltv' => 340250]);
        $order = (new OrderFactory())->create(['customer_id' => $source->id]);
        $I->post('/fluent-cart/v2/customers/' . $source->id . '/mark-email-verified');
        $I->seeResponseCodeIs(200);
        Assert::assertSame((int) $target->id, (int) Order::query()->find($order->id)->customer_id);
        Assert::assertSame(1, Customer::query()->where('user_id', $target->user_id)->count());

        [, $body] = $I->get('/fluent-cart/v2/customers/' . $source->id);
        $I->seeResponseCodeIs(200);
        Assert::assertSame((int) $target->id, $body['customer']['merge']['target_id']);
        Assert::assertSame('completed', $body['customer']['merge']['status']);
        Assert::assertSame(0, (int) $body['customer']['purchase_count']);
        Assert::assertSame(0, (int) $body['customer']['ltv']);

        [, $body] = $I->get('/fluent-cart/v2/customers', ['per_page' => 100]);
        $ids = array_map('intval', array_column($body['customers']['data'], 'id'));
        Assert::assertContains((int) $target->id, $ids);
        Assert::assertNotContains((int) $source->id, $ids);
    }
}
