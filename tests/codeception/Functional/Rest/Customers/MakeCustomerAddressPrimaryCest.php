<?php

namespace Tests\Functional\Rest\Customers;

use FluentCart\App\Models\CustomerAddresses;
use PHPUnit\Framework\Assert;
use Tests\Support\Factory\CustomerAddressFactory;
use Tests\Support\Factory\CustomerFactory;
use Tests\Support\FunctionalTester;

class MakeCustomerAddressPrimaryCest
{
    /**
     * "Making an unknown address primary is rejected and the current primary address stays primary."
     */
    public function makingUnknownAddressPrimaryKeepsCurrentPrimary(FunctionalTester $I): void
    {
        $I->loginAsSuperAdmin();
        $customer = (new CustomerFactory())->create(['email' => 'addr-primary-unknown-' . uniqid('', true) . '@example.test']);
        $primary  = (new CustomerAddressFactory())->create((int) $customer->id, ['type' => 'billing', 'is_primary' => 1]);

        [$status, $body] = $I->post('/fluent-cart/v2/customers/' . (int) $customer->id . '/address/make-primary', [
            'addressId' => 9999999,
            'type'      => 'billing',
        ]);

        Assert::assertSame(404, $status, 'An unknown address must not be found. Body: ' . wp_json_encode($body));
        Assert::assertSame(1, (int) CustomerAddresses::query()->find((int) $primary->id)->is_primary, 'The current primary address must stay primary');
    }

    /**
     * "Admin cannot make another customer's address primary through this customer's URL."
     */
    public function adminCannotMakeAddressOfAnotherCustomerPrimary(FunctionalTester $I): void
    {
        $I->loginAsSuperAdmin();
        $factory  = new CustomerFactory();
        $customer = $factory->create(['email' => 'addr-primary-a-' . uniqid('', true) . '@example.test']);
        $other    = $factory->create(['email' => 'addr-primary-b-' . uniqid('', true) . '@example.test']);
        $primary  = (new CustomerAddressFactory())->create((int) $customer->id, ['type' => 'billing', 'is_primary' => 1]);
        $foreign  = (new CustomerAddressFactory())->create((int) $other->id, ['type' => 'billing', 'is_primary' => 0]);

        [$status, $body] = $I->post('/fluent-cart/v2/customers/' . (int) $customer->id . '/address/make-primary', [
            'addressId' => (int) $foreign->id,
            'type'      => 'billing',
        ]);

        Assert::assertSame(404, $status, 'An address of another customer must not be found. Body: ' . wp_json_encode($body));
        Assert::assertSame(1, (int) CustomerAddresses::query()->find((int) $primary->id)->is_primary, 'The current primary address must stay primary');
        Assert::assertSame(0, (int) CustomerAddresses::query()->find((int) $foreign->id)->is_primary, 'The other customer\'s address must not change');
    }

    /**
     * "Making an address primary without a type uses the address's own type."
     */
    public function makingAddressPrimaryWithoutTypeUsesItsOwnType(FunctionalTester $I): void
    {
        $I->loginAsSuperAdmin();
        $customer = (new CustomerFactory())->create(['email' => 'addr-primary-notype-' . uniqid('', true) . '@example.test']);
        $factory  = new CustomerAddressFactory();
        $old      = $factory->create((int) $customer->id, ['type' => 'shipping', 'is_primary' => 1]);
        $new      = $factory->create((int) $customer->id, ['type' => 'shipping', 'is_primary' => 0]);

        [$status, $body] = $I->post('/fluent-cart/v2/customers/' . (int) $customer->id . '/address/make-primary', [
            'addressId' => (int) $new->id,
        ]);

        Assert::assertSame(200, $status, 'The address must become primary. Body: ' . wp_json_encode($body));
        Assert::assertSame(1, (int) CustomerAddresses::query()->find((int) $new->id)->is_primary, 'The address must be primary');
        Assert::assertSame(0, (int) CustomerAddresses::query()->find((int) $old->id)->is_primary, 'The old primary address of the same type must stop being primary');
    }
}
