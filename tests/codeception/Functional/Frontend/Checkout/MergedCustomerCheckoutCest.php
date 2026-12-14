<?php

namespace Tests\Functional\Frontend\Checkout;

use Codeception\Example;
use FluentCart\Api\Resource\CustomerResource;
use FluentCart\App\Listeners\Order\OrderPaid;
use FluentCart\App\Models\Customer;
use FluentCart\App\Models\Order;
use FluentCart\App\Services\CustomerIdentity\CustomerMergeState;
use FluentCart\App\Services\CustomerIdentity\EmailClaimService;
use PHPUnit\Framework\Assert;
use Tests\Support\Factory\CustomerFactory;
use Tests\Support\Factory\OrderFactory;
use Tests\Support\Factory\ProductFactory;
use Tests\Support\Factory\WPUserFactory;
use Tests\Support\FunctionalTester;
use Tests\Support\Traits\BuildsEmailClaims;
use Tests\Support\Traits\PlacesCheckoutOrders;

class MergedCustomerCheckoutCest
{
    use BuildsEmailClaims;
    use PlacesCheckoutOrders;

    public function _before(FunctionalTester $I): void
    {
        $I->logout();
        $this->registerStubCheckoutGateway();
        $this->captureMail();
        $this->configurePortalPage();
        $this->setStoreSetting('require_customer_email_verification', 'yes');
        $this->setStoreSetting('user_account_creation_mode', 'all');
        CustomerResource::resetCurrentCustomerRuntimeCache();
    }

    public function _after(FunctionalTester $I): void
    {
        $this->removeStubCheckoutGateway();
        $this->releaseMail();
        $I->disarmStockListeners();
        $I->logout();
        CustomerResource::resetCurrentCustomerRuntimeCache();
    }

    /**
     * @example {"signedIn": true}
     * @example {"signedIn": false}
     */
    public function purchaseAtAnOldMergedEmailStaysWithItsBuyer(FunctionalTester $I, Example $example): void
    {
        $owner = (new CustomerFactory())->createWithUser();
        $oldEmail = 'reused-merged-email@example.test';
        $source = (new CustomerFactory())->create(['user_id' => $owner->user_id, 'email' => $oldEmail]);
        $historicalOrder = (new OrderFactory())->create(['customer_id' => $source->id]);
        Assert::assertSame('confirmed', EmailClaimService::confirmAdminChange((int) $owner->user_id, $owner->email), 'The original owner merges their historical profile.');
        Assert::assertSame((int) $owner->id, CustomerMergeState::targetId((int) $source->id), 'The old email belongs to a retained source alias.');
        Assert::assertSame((int) $owner->id, (int) $historicalOrder->fresh()->customer_id, 'The historical order reaches its original owner.');

        $buyerId = $example['signedIn'] ? WPUserFactory::create(['user_email' => $oldEmail]) : 0;
        wp_set_current_user($buyerId);
        CustomerResource::resetCurrentCustomerRuntimeCache();
        Assert::assertNull(CustomerResource::getCurrentCustomer(), 'The buyer starts without a customer and cannot claim the alias.');

        $variation = (new ProductFactory())->withVariantAttributes(['item_price' => 2468])->create()->variants->first();
        $cart = $this->buildInstantCart($I, [[$variation, 1]], ['user_id' => $buyerId]);
        [$status, $body] = $I->postCapturingJsonDie('/fluent-cart/v2/checkout/place-order', $this->checkoutPayload($cart->cart_hash, [
            'billing_email' => $oldEmail,
        ]));
        Assert::assertSame(200, $status, 'Checkout succeeds: ' . wp_json_encode($body));
        Assert::assertSame('success', $body['status'] ?? null, 'The gateway accepts the checkout.');
        $purchase = Order::query()->find($cart->fresh()->order_id);
        Assert::assertNotNull($purchase, 'Checkout stores the buyer\'s order.');
        Assert::assertSame(2468, (int) $purchase->total_amount, 'The purchase keeps the exact checkout total.');
        $purchaseCustomerId = (int) $purchase->customer_id;

        // A genuine late historical write must remain recoverable by the old owner.
        $lateOrder = (new OrderFactory())->create(['customer_id' => $source->id]);
        wp_set_current_user((int) $owner->user_id);
        CustomerResource::resetCurrentCustomerRuntimeCache();
        Assert::assertSame('recovery', EmailClaimService::getOffer()['reason'] ?? null, 'The owner can recover their late history.');
        Assert::assertSame('confirmed', EmailClaimService::confirm($this->issueClaimAndGetToken()), 'The owner confirms their own current inbox.');
        Assert::assertSame((int) $owner->id, (int) $lateOrder->fresh()->customer_id, 'Recovery still moves legitimate late history.');
        Assert::assertNotSame((int) $owner->id, (int) $purchase->fresh()->customer_id, 'Recovery must never transfer the other buyer\'s new purchase to the old owner.');
        Assert::assertSame($purchaseCustomerId, (int) $purchase->fresh()->customer_id, 'The buyer\'s order keeps its customer throughout recovery.');
        Assert::assertNotSame((int) $source->id, $purchaseCustomerId, 'Checkout must not write orders onto a merged source.');
        Assert::assertEmpty($source->fresh()->user_id, 'The alias remains unlinked.');
        Assert::assertSame((int) $owner->id, CustomerMergeState::targetId((int) $source->id), 'The alias keeps its historical owner.');
        Assert::assertNull(EmailClaimService::getOffer(), 'The original owner has no further history to claim.');

        wp_set_current_user($buyerId);
        CustomerResource::resetCurrentCustomerRuntimeCache();
        if (!$example['signedIn']) {
            Assert::assertEmpty($purchase->fresh()->customer->user_id, 'Guest checkout starts with an unlinked customer.');
            OrderPaid::maybeCreateUser($purchase->fresh());
            $buyer = get_user_by('email', $oldEmail);
            Assert::assertInstanceOf(\WP_User::class, $buyer, 'Paid guest checkout can create an account instead of rejecting a merged source.');
            $buyerId = (int) $buyer->ID;
            wp_set_current_user($buyerId);
            CustomerResource::resetCurrentCustomerRuntimeCache();
        }

        Assert::assertSame($buyerId, (int) Customer::query()->find($purchaseCustomerId)->user_id, 'The purchase profile belongs to the buyer\'s login.');
        $current = CustomerResource::getCurrentCustomer();
        Assert::assertNotNull($current, 'The buyer can resolve their own customer profile.');
        Assert::assertSame([$purchase->id], $current->orders()->pluck('id')->toArray(), 'The buyer sees their new purchase and none of the original owner\'s history.');
        Assert::assertNull(EmailClaimService::getOffer(), 'The buyer does not need recovery to access their purchase.');
    }
}
