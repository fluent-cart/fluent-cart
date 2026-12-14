<?php

namespace Tests\Functional\Rest\Customers;

use FluentCart\App\Models\CustomerAddresses;
use PHPUnit\Framework\Assert;
use Tests\Support\Factory\CustomerAddressFactory;
use Tests\Support\Factory\CustomerFactory;
use Tests\Support\FunctionalTester;

class DeleteCustomerAddressCest
{
    /**
     * "Admin cannot delete another customer's address through this customer's URL."
     */
    public function adminCannotDeleteAddressOfAnotherCustomer(FunctionalTester $I): void
    {
        $I->loginAsSuperAdmin();
        $factory  = new CustomerFactory();
        $customer = $factory->create(['email' => 'addr-del-a-' . uniqid('', true) . '@example.test']);
        $other    = $factory->create(['email' => 'addr-del-b-' . uniqid('', true) . '@example.test']);
        $addresses = new CustomerAddressFactory();
        $addresses->create((int) $other->id, ['type' => 'billing', 'is_primary' => 1]);
        $foreign = $addresses->create((int) $other->id, ['type' => 'billing', 'is_primary' => 0]);

        [$status, $body] = $I->delete('/fluent-cart/v2/customers/' . (int) $customer->id . '/address', [
            'address' => ['id' => (int) $foreign->id],
        ]);

        Assert::assertSame(404, $status, 'An address of another customer must not be found. Body: ' . wp_json_encode($body));
        Assert::assertNotNull(CustomerAddresses::query()->find((int) $foreign->id), 'The other customer\'s address must not be deleted');
    }

    /**
     * "Admin cannot delete an address through customer ID 0."
     */
    public function adminCannotDeleteAddressThroughCustomerZero(FunctionalTester $I): void
    {
        $I->loginAsSuperAdmin();
        $owner     = (new CustomerFactory())->create(['email' => 'addr-del-zero-' . uniqid('', true) . '@example.test']);
        $addresses = new CustomerAddressFactory();
        $addresses->create((int) $owner->id, ['type' => 'billing', 'is_primary' => 1]);
        $target = $addresses->create((int) $owner->id, ['type' => 'billing', 'is_primary' => 0]);

        [$status, $body] = $I->delete('/fluent-cart/v2/customers/0/address', [
            'address' => ['id' => (int) $target->id],
        ]);

        Assert::assertSame(404, $status, 'Customer ID 0 owns no address. Body: ' . wp_json_encode($body));
        Assert::assertNotNull(CustomerAddresses::query()->find((int) $target->id), 'The address must not be deleted');
    }
}
