<?php

namespace Tests\Functional\Rest\Customers;

use FluentCart\App\Models\CustomerAddresses;
use FluentCart\App\Services\Renderer\CheckoutFieldsSchema;
use PHPUnit\Framework\Assert;
use Tests\Support\Factory\CustomerAddressFactory;
use Tests\Support\Factory\CustomerFactory;
use Tests\Support\FunctionalTester;

class UpdateCustomerAddressCest
{
    private function addressPayload(int $addressId): array
    {
        return [
            'id'        => $addressId,
            'name'      => 'Same Person',
            'email'     => 'same@example.test',
            'address_1' => '5 New Street',
            'city'      => 'New York',
            'state'     => 'NY',
            'postcode'  => '10001',
            'country'   => 'US',
        ];
    }

    /**
     * "Admin cannot update another customer's address through this customer's URL."
     */
    public function adminCannotUpdateAddressOfAnotherCustomer(FunctionalTester $I): void
    {
        $I->loginAsSuperAdmin();
        $factory  = new CustomerFactory();
        $customer = $factory->create(['email' => 'addr-owner-a-' . uniqid('', true) . '@example.test']);
        $other    = $factory->create(['email' => 'addr-owner-b-' . uniqid('', true) . '@example.test']);
        $address  = (new CustomerAddressFactory())->create((int) $other->id, ['address_1' => '1 Other Street']);

        [$status, $body] = $I->put('/fluent-cart/v2/customers/' . (int) $customer->id . '/address', $this->addressPayload((int) $address->id));

        Assert::assertSame(404, $status, 'An address of another customer must not be found. Body: ' . wp_json_encode($body));
        Assert::assertSame('1 Other Street', (string) CustomerAddresses::query()->find((int) $address->id)->address_1, 'The other customer\'s address must not change');
    }

    /**
     * "Admin cannot update an address through customer ID 0."
     */
    public function adminCannotUpdateAddressThroughCustomerZero(FunctionalTester $I): void
    {
        $I->loginAsSuperAdmin();
        $owner   = (new CustomerFactory())->create(['email' => 'addr-zero-' . uniqid('', true) . '@example.test']);
        $address = (new CustomerAddressFactory())->create((int) $owner->id, ['address_1' => '1 Owner Street']);

        [$status, $body] = $I->put('/fluent-cart/v2/customers/0/address', $this->addressPayload((int) $address->id));

        Assert::assertSame(404, $status, 'Customer ID 0 owns no address. Body: ' . wp_json_encode($body));
        Assert::assertSame('1 Owner Street', (string) CustomerAddresses::query()->find((int) $address->id)->address_1, 'The address must not change');
    }

    /**
     * "Updating an address without a type or primary flag keeps its saved type and primary flag."
     */
    public function updatingAddressKeepsTypeAndPrimaryFlag(FunctionalTester $I): void
    {
        $I->loginAsSuperAdmin();
        $customer = (new CustomerFactory())->create(['email' => 'addr-keep-type-' . uniqid('', true) . '@example.test']);
        $address  = (new CustomerAddressFactory())->create((int) $customer->id, ['type' => 'shipping', 'is_primary' => 1]);

        [$status, $body] = $I->put('/fluent-cart/v2/customers/' . (int) $customer->id . '/address', $this->addressPayload((int) $address->id));

        Assert::assertSame(200, $status, 'The update must succeed. Body: ' . wp_json_encode($body));
        $row = CustomerAddresses::query()->find((int) $address->id);
        Assert::assertSame('5 New Street', (string) $row->address_1, 'A sent field must change');
        Assert::assertSame('shipping', (string) $row->type, 'The type must keep its saved value');
        Assert::assertSame(1, (int) $row->is_primary, 'The address must stay primary');
    }

    /**
     * "Updating the company name of a billing address without a type saves the company name."
     */
    public function updatingBillingCompanyWithoutTypeSavesIt(FunctionalTester $I): void
    {
        $I->loginAsSuperAdmin();
        $settings = CheckoutFieldsSchema::getFieldsSettings();
        $settings['business_details']['company_name'] = ['enabled' => 'yes', 'required' => 'no'];
        fluent_cart_update_option('_fc_checkout_fields', $settings);
        CheckoutFieldsSchema::resetFieldsCache();
        $customer = (new CustomerFactory())->create(['email' => 'addr-company-' . uniqid('', true) . '@example.test']);
        $address  = (new CustomerAddressFactory())->create((int) $customer->id, ['type' => 'billing']);

        [$status, $body] = $I->put(
            '/fluent-cart/v2/customers/' . (int) $customer->id . '/address',
            array_merge($this->addressPayload((int) $address->id), ['company_name' => 'Acme Ltd'])
        );
        CheckoutFieldsSchema::resetFieldsCache();

        Assert::assertSame(200, $status, 'The update must succeed. Body: ' . wp_json_encode($body));
        $meta = CustomerAddresses::query()->find((int) $address->id)->meta;
        Assert::assertSame('Acme Ltd', $meta['other_data']['company_name'] ?? null, 'The company name must be saved on the billing address');
    }
}
