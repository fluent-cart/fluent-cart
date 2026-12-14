<?php

namespace Tests\Functional\Frontend\Customer;

use FluentCart\App\Helpers\Helper;
use FluentCart\App\Helpers\Status;
use PHPUnit\Framework\Assert;
use Tests\Support\Factory\CustomerFactory;
use Tests\Support\Factory\OrderFactory;
use Tests\Support\FunctionalTester;

/**
 * Route: GET /fluent-cart/v2/customer-profile/orders
 * Controller: CustomerOrderController::getOrders
 *
 * The Purchase History status tabs and sort popover send `status`, `sort_by`
 * (date|amount) and `sort_type` (ASC|DESC). Unknown values fall back to all
 * statuses and newest first.
 */
class CustomerOrderListFilterSortCest
{
    public function customerSeesOnlyOwnOrdersOfTheSelectedStatus(FunctionalTester $I): void
    {
        $userId = $I->loginAs('customer');
        $mine = (new CustomerFactory())->createForUser($userId);
        $other = (new CustomerFactory())->create(['email' => 'other-filter-sort@example.test']);

        $completed = (new OrderFactory())->create(['customer_id' => $mine->id, 'status' => Status::ORDER_COMPLETED]);
        $processing = (new OrderFactory())->create(['customer_id' => $mine->id, 'status' => Status::ORDER_PROCESSING]);
        $othersCompleted = (new OrderFactory())->create(['customer_id' => $other->id, 'status' => Status::ORDER_COMPLETED]);

        [$status, $body] = $I->get('/fluent-cart/v2/customer-profile/orders', ['status' => Status::ORDER_COMPLETED]);

        Assert::assertSame(200, $status, 'order list must return 200. Body: ' . wp_json_encode($body));
        $uuids = array_column((array) ($body['orders']['data'] ?? []), 'uuid');
        Assert::assertSame([(string) $completed->uuid], $uuids, 'the Completed tab must list only the customer\'s own completed order');
        Assert::assertNotContains((string) $processing->uuid, $uuids, 'a processing order must not show under Completed');
        Assert::assertNotContains((string) $othersCompleted->uuid, $uuids, 'another customer\'s order must never show');
        Assert::assertSame(1, (int) ($body['orders']['total'] ?? -1), 'total must count only the filtered orders');
    }

    public function anUnknownStatusListsAllOfTheCustomersOrders(FunctionalTester $I): void
    {
        $userId = $I->loginAs('customer');
        $mine = (new CustomerFactory())->createForUser($userId);

        (new OrderFactory())->create(['customer_id' => $mine->id, 'status' => Status::ORDER_COMPLETED]);
        (new OrderFactory())->create(['customer_id' => $mine->id, 'status' => Status::ORDER_PROCESSING]);

        foreach (['all', 'not-a-status', "completed' OR 1=1 --"] as $value) {
            [$status, $body] = $I->get('/fluent-cart/v2/customer-profile/orders', ['status' => $value]);

            Assert::assertSame(200, $status, "status={$value} must return 200. Body: " . wp_json_encode($body));
            Assert::assertSame(2, (int) ($body['orders']['total'] ?? -1), "status={$value} must list every order of the customer");
        }
    }

    public function amountSortsTheOrdersBothWays(FunctionalTester $I): void
    {
        $userId = $I->loginAs('customer');
        $mine = (new CustomerFactory())->createForUser($userId);

        $fifty = (new OrderFactory())->create(['customer_id' => $mine->id, 'total_amount' => Helper::toCent(50)]);
        $thirty = (new OrderFactory())->create(['customer_id' => $mine->id, 'total_amount' => Helper::toCent(30)]);
        $hundred = (new OrderFactory())->create(['customer_id' => $mine->id, 'total_amount' => Helper::toCent(100)]);

        [$status, $body] = $I->get('/fluent-cart/v2/customer-profile/orders', ['sort_by' => 'amount', 'sort_type' => 'ASC']);
        Assert::assertSame(200, $status, 'ascending amount sort must return 200. Body: ' . wp_json_encode($body));
        Assert::assertSame(
            [(string) $thirty->uuid, (string) $fifty->uuid, (string) $hundred->uuid],
            array_column((array) $body['orders']['data'], 'uuid'),
            'Amount, Ascending must list the smallest total first'
        );

        [$status, $body] = $I->get('/fluent-cart/v2/customer-profile/orders', ['sort_by' => 'amount', 'sort_type' => 'DESC']);
        Assert::assertSame(200, $status, 'descending amount sort must return 200. Body: ' . wp_json_encode($body));
        Assert::assertSame(
            [(string) $hundred->uuid, (string) $fifty->uuid, (string) $thirty->uuid],
            array_column((array) $body['orders']['data'], 'uuid'),
            'Amount, Descending must list the largest total first'
        );
    }

    public function dateAscendingListsTheOldestOrderFirst(FunctionalTester $I): void
    {
        $userId = $I->loginAs('customer');
        $mine = (new CustomerFactory())->createForUser($userId);

        $newest = (new OrderFactory())->create(['customer_id' => $mine->id, 'created_at' => '2026-12-03 10:00:00']);
        $oldest = (new OrderFactory())->create(['customer_id' => $mine->id, 'created_at' => '2026-12-01 10:00:00']);
        $middle = (new OrderFactory())->create(['customer_id' => $mine->id, 'created_at' => '2026-12-02 10:00:00']);

        [$status, $body] = $I->get('/fluent-cart/v2/customer-profile/orders', ['sort_by' => 'date', 'sort_type' => 'ASC']);

        Assert::assertSame(200, $status, 'date sort must return 200. Body: ' . wp_json_encode($body));
        Assert::assertSame(
            [(string) $oldest->uuid, (string) $middle->uuid, (string) $newest->uuid],
            array_column((array) $body['orders']['data'], 'uuid'),
            'Date, Ascending must list the oldest order first'
        );
    }

    public function eachUnknownSortValueFallsBackOnItsOwn(FunctionalTester $I): void
    {
        $userId = $I->loginAs('customer');
        $mine = (new CustomerFactory())->createForUser($userId);

        $older = (new OrderFactory())->create(['customer_id' => $mine->id, 'created_at' => '2026-12-01 10:00:00', 'total_amount' => Helper::toCent(500)]);
        $newer = (new OrderFactory())->create(['customer_id' => $mine->id, 'created_at' => '2026-12-05 10:00:00', 'total_amount' => Helper::toCent(5)]);

        // Each value falls back on its own: an unknown field becomes date, an unknown direction DESC.
        // The older order has the bigger total, so each case lists a different order first.
        $cases = [
            [['sort_by' => 'total_amount; DROP TABLE x', 'sort_type' => 'sideways'], [$newer, $older], 'both unknown: date, newest first'],
            [['sort_by' => 'not-a-field', 'sort_type' => 'ASC'], [$older, $newer], 'unknown field keeps ASC: date, oldest first'],
            [['sort_by' => 'amount', 'sort_type' => 'sideways'], [$older, $newer], 'unknown direction keeps amount: largest total first'],
        ];

        foreach ($cases as [$query, $expected, $label]) {
            [$status, $body] = $I->get('/fluent-cart/v2/customer-profile/orders', $query);

            Assert::assertSame(200, $status, "{$label} must still return 200. Body: " . wp_json_encode($body));
            Assert::assertSame(
                array_map(function ($order) {
                    return (string) $order->uuid;
                }, $expected),
                array_column((array) $body['orders']['data'], 'uuid'),
                $label
            );
        }
    }

    public function customerCanFindAnOrderByTheNumberShownInTheTable(FunctionalTester $I): void
    {
        $userId = $I->loginAs('customer');
        $mine = (new CustomerFactory())->createForUser($userId);

        $wanted = (new OrderFactory())->create(['customer_id' => $mine->id]);
        (new OrderFactory())->create(['customer_id' => $mine->id]);

        // The table shows the uuid as "#A7K2P9X4M1Q8"; customers paste it with or without the "#".
        foreach ([(string) $wanted->uuid, '#' . $wanted->uuid] as $search) {
            [$status, $body] = $I->get('/fluent-cart/v2/customer-profile/orders', ['search' => $search]);

            Assert::assertSame(200, $status, "search={$search} must return 200. Body: " . wp_json_encode($body));
            Assert::assertSame(
                [(string) $wanted->uuid],
                array_column((array) ($body['orders']['data'] ?? []), 'uuid'),
                "search={$search} must find exactly the order with that number"
            );
        }
    }

    public function renewalOrdersStayHiddenUnderAStatusTab(FunctionalTester $I): void
    {
        $userId = $I->loginAs('customer');
        $mine = (new CustomerFactory())->createForUser($userId);

        $parent = (new OrderFactory())->create([
            'customer_id' => $mine->id,
            'status'      => Status::ORDER_COMPLETED,
            'type'        => Status::ORDER_TYPE_SUBSCRIPTION,
        ]);
        $renewal = (new OrderFactory())->create([
            'customer_id' => $mine->id,
            'status'      => Status::ORDER_COMPLETED,
            'type'        => Status::ORDER_TYPE_RENEWAL,
            'parent_id'   => $parent->id,
        ]);

        [$status, $body] = $I->get('/fluent-cart/v2/customer-profile/orders', ['status' => Status::ORDER_COMPLETED]);

        Assert::assertSame(200, $status, 'order list must return 200. Body: ' . wp_json_encode($body));
        $uuids = array_column((array) ($body['orders']['data'] ?? []), 'uuid');
        Assert::assertContains((string) $parent->uuid, $uuids, 'the subscription order must show under Completed');
        Assert::assertNotContains((string) $renewal->uuid, $uuids, 'a renewal order must stay hidden, as on the unfiltered list');
    }
}
