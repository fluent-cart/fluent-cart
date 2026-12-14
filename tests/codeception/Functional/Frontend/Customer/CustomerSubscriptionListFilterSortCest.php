<?php

namespace Tests\Functional\Frontend\Customer;

use FluentCart\App\Helpers\Helper;
use FluentCart\App\Helpers\Status;
use FluentCart\App\Models\Subscription;
use PHPUnit\Framework\Assert;
use Tests\Support\Factory\CustomerFactory;
use Tests\Support\FunctionalTester;
use Tests\Support\Traits\BuildsSubscriptions;

/**
 * Route: GET /fluent-cart/v2/customer-profile/subscriptions
 * Controller: CustomerSubscriptionController::getSubscriptions
 *
 * The Subscription Plans status tabs and sort popover send `status`, `sort_by`
 * (date|next_billing_date|amount) and `sort_type` (ASC|DESC). A tab lists the rows whose
 * badge shows that status. Unknown values fall back to all statuses and newest first.
 */
class CustomerSubscriptionListFilterSortCest
{
    use BuildsSubscriptions;

    public function customerSeesOnlyOwnSubscriptionsOfTheSelectedStatus(FunctionalTester $I): void
    {
        $userId = $I->loginAs('customer');
        $mine = (new CustomerFactory())->createForUser($userId);
        $other = (new CustomerFactory())->create(['email' => 'other-sub-filter@example.test']);

        $canceled = $this->buildSubscriptionForCustomer($mine->id, ['status' => Status::SUBSCRIPTION_CANCELED]);
        $active = $this->buildSubscriptionForCustomer($mine->id, ['status' => Status::SUBSCRIPTION_ACTIVE]);
        $othersCanceled = $this->buildSubscriptionForCustomer($other->id, ['status' => Status::SUBSCRIPTION_CANCELED]);

        [$status, $body] = $I->get('/fluent-cart/v2/customer-profile/subscriptions', ['status' => Status::SUBSCRIPTION_CANCELED]);

        Assert::assertSame(200, $status, 'subscription list must return 200. Body: ' . wp_json_encode($body));
        $uuids = array_column((array) ($body['subscriptions']['data'] ?? []), 'uuid');
        Assert::assertSame([(string) $canceled->uuid], $uuids, 'the Canceled tab must list only the customer\'s own canceled subscription');
        Assert::assertNotContains((string) $active->uuid, $uuids, 'an active subscription must not show under Canceled');
        Assert::assertNotContains((string) $othersCanceled->uuid, $uuids, 'another customer\'s subscription must never show');
        Assert::assertSame(1, (int) ($body['subscriptions']['total'] ?? -1), 'total must count only the filtered subscriptions');
    }

    public function activeAndTrialingTabsFollowTheBadge(FunctionalTester $I): void
    {
        $userId = $I->loginAs('customer');
        $mine = (new CustomerFactory())->createForUser($userId);
        $plainActive = $this->buildSubscriptionForCustomer($mine->id, ['status' => Status::SUBSCRIPTION_ACTIVE]);
        // Stored active, still inside its trial days: the badge says Trialing.
        $activeInTrial = $this->buildSubscriptionForCustomer($mine->id, [
            'status'     => Status::SUBSCRIPTION_ACTIVE,
            'trial_days' => 30,
        ]);
        // Stored active, trial days long over: the badge says Active.
        $trialEnded = $this->buildSubscriptionForCustomer($mine->id, [
            'status'     => Status::SUBSCRIPTION_ACTIVE,
            'trial_days' => 7,
        ]);
        // created_at is not fillable, so set it after create().
        Subscription::query()->where('id', $trialEnded->id)->update(['created_at' => gmdate('Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS)]);
        // Stored trialing only to delay the gateway charge: the badge says Active.
        $simulatedTrial = $this->buildSubscriptionForCustomer($mine->id, [
            'status' => Status::SUBSCRIPTION_TRIALING,
            'config' => ['is_trial_days_simulated' => 'yes'],
        ]);
        $realTrial = $this->buildSubscriptionForCustomer($mine->id, ['status' => Status::SUBSCRIPTION_TRIALING]);

        $expected = [
            Status::SUBSCRIPTION_ACTIVE   => [(string) $plainActive->uuid, (string) $trialEnded->uuid, (string) $simulatedTrial->uuid],
            Status::SUBSCRIPTION_TRIALING => [(string) $activeInTrial->uuid, (string) $realTrial->uuid],
        ];

        foreach ($expected as $tab => $uuids) {
            [$status, $body] = $I->get('/fluent-cart/v2/customer-profile/subscriptions', ['status' => $tab]);

            Assert::assertSame(200, $status, "status={$tab} must return 200. Body: " . wp_json_encode($body));
            $rows = (array) ($body['subscriptions']['data'] ?? []);
            $listed = array_column($rows, 'uuid');
            sort($listed);
            sort($uuids);
            Assert::assertSame($uuids, $listed, "the {$tab} tab must list exactly the subscriptions whose badge reads {$tab}");
            Assert::assertSame(
                array_fill(0, count($rows), $tab),
                array_column($rows, 'overridden_status'),
                "every row under the {$tab} tab must carry a {$tab} badge"
            );
        }
    }

    public function anUnknownStatusListsEverySubscription(FunctionalTester $I): void
    {
        $userId = $I->loginAs('customer');
        $mine = (new CustomerFactory())->createForUser($userId);

        $this->buildSubscriptionForCustomer($mine->id, ['status' => Status::SUBSCRIPTION_ACTIVE]);
        $this->buildSubscriptionForCustomer($mine->id, ['status' => Status::SUBSCRIPTION_EXPIRED]);

        foreach (['all', 'not-a-status', "active' OR 1=1 --"] as $value) {
            [$status, $body] = $I->get('/fluent-cart/v2/customer-profile/subscriptions', ['status' => $value]);

            Assert::assertSame(200, $status, "status={$value} must return 200. Body: " . wp_json_encode($body));
            Assert::assertSame(2, (int) ($body['subscriptions']['total'] ?? -1), "status={$value} must list every subscription of the customer");
        }
    }

    public function amountSortsBothWays(FunctionalTester $I): void
    {
        $userId = $I->loginAs('customer');
        $mine = (new CustomerFactory())->createForUser($userId);

        $fifty = $this->buildSubscriptionForCustomer($mine->id, ['recurring_total' => Helper::toCent(50)]);
        $ten = $this->buildSubscriptionForCustomer($mine->id, ['recurring_total' => Helper::toCent(10)]);
        $hundred = $this->buildSubscriptionForCustomer($mine->id, ['recurring_total' => Helper::toCent(100)]);

        $cases = [
            'ASC'  => [$ten, $fifty, $hundred],
            'DESC' => [$hundred, $fifty, $ten],
        ];

        foreach ($cases as $direction => $expected) {
            [$status, $body] = $I->get('/fluent-cart/v2/customer-profile/subscriptions', ['sort_by' => 'amount', 'sort_type' => $direction]);

            Assert::assertSame(200, $status, "amount {$direction} must return 200. Body: " . wp_json_encode($body));
            Assert::assertSame(
                array_map(function ($sub) {
                    return (string) $sub->uuid;
                }, $expected),
                array_column((array) $body['subscriptions']['data'], 'uuid'),
                "Amount, {$direction} must order by the recurring total"
            );
        }
    }

    public function nextPaymentListsRenewingPlansFirstBothWays(FunctionalTester $I): void
    {
        $userId = $I->loginAs('customer');
        $mine = (new CustomerFactory())->createForUser($userId);

        $later = $this->buildSubscriptionForCustomer($mine->id, ['next_billing_date' => '2027-03-01 00:00:00']);
        $ended = $this->buildSubscriptionForCustomer($mine->id, ['status' => Status::SUBSCRIPTION_EXPIRED, 'next_billing_date' => null]);
        $sooner = $this->buildSubscriptionForCustomer($mine->id, ['next_billing_date' => '2027-01-01 00:00:00']);
        // Plans that will not renew but keep a date earlier than every renewing plan.
        $canceledKeepsDate = $this->buildSubscriptionForCustomer($mine->id, [
            'status'            => Status::SUBSCRIPTION_CANCELED,
            'next_billing_date' => '2026-12-20 00:00:00',
        ]);
        $cancelScheduled = $this->buildSubscriptionForCustomer($mine->id, [
            'status'            => Status::SUBSCRIPTION_ACTIVE,
            'next_billing_date' => '2026-12-25 00:00:00',
            'canceled_at'       => gmdate('Y-m-d H:i:s', time() + 10 * DAY_IN_SECONDS),
        ]);
        // A zero date reads as "no date" through the model; set it raw, past the accessor.
        $zeroDate = $this->buildSubscriptionForCustomer($mine->id);
        Subscription::query()->where('id', $zeroDate->id)->update(['next_billing_date' => '0000-00-00 00:00:00']);

        $notRenewing = [(string) $ended->uuid, (string) $canceledKeepsDate->uuid, (string) $cancelScheduled->uuid, (string) $zeroDate->uuid];
        sort($notRenewing);

        $cases = [
            'ASC'  => [(string) $sooner->uuid, (string) $later->uuid],
            'DESC' => [(string) $later->uuid, (string) $sooner->uuid],
        ];

        foreach ($cases as $direction => $renewing) {
            [$status, $body] = $I->get('/fluent-cart/v2/customer-profile/subscriptions', ['sort_by' => 'next_billing_date', 'sort_type' => $direction]);

            Assert::assertSame(200, $status, "next payment {$direction} must return 200. Body: " . wp_json_encode($body));
            $uuids = array_column((array) $body['subscriptions']['data'], 'uuid');
            Assert::assertSame($renewing, array_slice($uuids, 0, 2), "Next Payment, {$direction} must list the renewing plans first, ordered by date");
            $tail = array_slice($uuids, 2);
            sort($tail);
            Assert::assertSame($notRenewing, $tail, "Next Payment, {$direction} must list ended, canceled, cancel-scheduled and zero-dated plans after every renewing plan");
        }
    }

    public function eachUnknownSortValueFallsBackOnItsOwn(FunctionalTester $I): void
    {
        $userId = $I->loginAs('customer');
        $mine = (new CustomerFactory())->createForUser($userId);

        // The older plan has the bigger amount, so each case lists a different plan first. The newer
        // plan is inserted first, so its id is lower: only a real date sort puts it first.
        $newer = $this->buildSubscriptionForCustomer($mine->id, ['recurring_total' => Helper::toCent(5)]);
        $older = $this->buildSubscriptionForCustomer($mine->id, ['recurring_total' => Helper::toCent(500)]);
        // created_at is not fillable, so set it after create().
        Subscription::query()->where('id', $newer->id)->update(['created_at' => '2026-12-05 10:00:00']);
        Subscription::query()->where('id', $older->id)->update(['created_at' => '2026-12-01 10:00:00']);

        $cases = [
            [['sort_by' => 'recurring_total; DROP TABLE x', 'sort_type' => 'sideways'], [$newer, $older], 'both unknown: date, newest first'],
            [['sort_by' => 'not-a-field', 'sort_type' => 'ASC'], [$older, $newer], 'unknown field keeps ASC: date, oldest first'],
            [['sort_by' => 'amount', 'sort_type' => 'sideways'], [$older, $newer], 'unknown direction keeps amount: largest first'],
        ];

        foreach ($cases as [$query, $expected, $label]) {
            [$status, $body] = $I->get('/fluent-cart/v2/customer-profile/subscriptions', $query);

            Assert::assertSame(200, $status, "{$label} must still return 200. Body: " . wp_json_encode($body));
            Assert::assertSame(
                array_map(function ($sub) {
                    return (string) $sub->uuid;
                }, $expected),
                array_column((array) $body['subscriptions']['data'], 'uuid'),
                $label
            );
        }
    }
}
