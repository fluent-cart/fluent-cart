<?php

namespace Tests\Functional\Rest\Customers;

use FluentCart\App\Models\Activity;
use FluentCart\App\Models\Customer;
use FluentCart\App\Models\Order;
use FluentCart\App\Services\CustomerIdentity\EmailClaimService;
use PHPUnit\Framework\Assert;
use Tests\Support\Factory\CustomerFactory;
use Tests\Support\Factory\OrderFactory;
use Tests\Support\Factory\WPUserFactory;
use Tests\Support\FunctionalTester;

/**
 * POST /customers/{id}/mark-email-verified when one account has two linked customer records.
 */
class MarkEmailVerifiedCest
{
    public function _before(FunctionalTester $I): void
    {
        $I->resetFluentCartTables();
    }

    public function adminCanVerifyAnAccountWhoseSecondRecordHoldsTheEmail(FunctionalTester $I): void
    {
        $I->loginAsSuperAdmin();
        $email = 'pair-' . uniqid('', true) . '@example.test';
        $userId = WPUserFactory::create(['user_email' => $email]);
        $older = (new CustomerFactory())->create(['email' => 'older-' . uniqid('', true) . '@example.test', 'user_id' => $userId]);
        $sibling = (new CustomerFactory())->create(['email' => $email, 'user_id' => $userId]);
        $siblingOrder = (new OrderFactory())->create(['customer_id' => $sibling->id]);

        // John clicked the button on the second record; the account record is still the older one.
        [, $body] = $I->post('/fluent-cart/v2/customers/' . (int) $sibling->id . '/mark-email-verified');

        $I->seeResponseCodeIs(200);
        Assert::assertSame('Email marked as verified.', $body['message'] ?? null);
        Assert::assertSame($email, Customer::query()->find($older->id)->email);
        Assert::assertSame((int) $older->id, (int) Order::query()->find($siblingOrder->id)->customer_id);
        Assert::assertSame(1, Customer::query()->where('user_id', $userId)->count());

        // The audit entry belongs to the surviving record; on the emptied one it would offer recovery again.
        $logged = Activity::query()->where('module_type', Customer::class)->where('title', 'Email marked as verified');
        Assert::assertSame(1, (clone $logged)->where('module_id', $older->id)->count());
        Assert::assertSame(0, (clone $logged)->where('module_id', $sibling->id)->count());
        wp_set_current_user($userId);
        Assert::assertNull(EmailClaimService::getOffer(), 'The portal does not ask to confirm again');
    }

    public function adminCannotVerifyAnEmailLinkedToAnotherAccount(FunctionalTester $I): void
    {
        $I->loginAsSuperAdmin();
        $email = 'taken-' . uniqid('', true) . '@example.test';
        $userId = WPUserFactory::create(['user_email' => $email]);
        $own = (new CustomerFactory())->create(['email' => 'own-' . uniqid('', true) . '@example.test', 'user_id' => $userId]);
        $otherOwner = WPUserFactory::create();
        $foreign = (new CustomerFactory())->create(['email' => $email, 'user_id' => $otherOwner]);

        $I->post('/fluent-cart/v2/customers/' . (int) $own->id . '/mark-email-verified');

        $I->seeResponseCodeIs(409);
        Assert::assertSame($otherOwner, (int) Customer::query()->find($foreign->id)->user_id);
        Assert::assertNotSame($email, Customer::query()->find($own->id)->email);
    }
}
