<?php

namespace Tests\Integration\Resources;

use FluentCart\Api\Resource\CustomerResource;
use FluentCart\App\Models\Customer;
use lucatume\WPBrowser\TestCase\WPTestCase;
use Tests\Support\Factory\CustomerFactory;
use Tests\Support\Factory\WPUserFactory;
use Tests\Support\Factory\OrderFactory;
use Tests\Support\Traits\SimulatesRecoveryStorage;

/**
 * Tests for CustomerResource::getCurrentCustomer().
 *
 * @runTestsInSeparateProcesses
 *
 * Run each test in a fresh process because both Helper::getCurrentUser() and
 * CustomerResource::getCurrentCustomer() cache their results in function static
 * variables in the current codebase.
 */
class CustomerResourceGetCurrentTest extends WPTestCase
{
    use SimulatesRecoveryStorage;
    protected function setUp(): void
    {
        parent::setUp();
        CustomerResource::resetCurrentCustomerRuntimeCache();
    }

    protected function tearDown(): void
    {
        $this->restoreRecoveryEngine();
        CustomerResource::resetCurrentCustomerRuntimeCache();
        wp_set_current_user(0);
        parent::tearDown();
    }

    public function test_failed_guest_link_does_not_create_a_replacement_profile(): void
    {
        global $wpdb;
        $guest = (new CustomerFactory())->create();
        $order = (new OrderFactory())->create(['customer_id' => $guest->id]);
        $userId = WPUserFactory::create(['user_email' => $guest->email]);
        wp_set_current_user($userId);
        $count = Customer::query()->count();
        $this->reportRecoveryEngine($wpdb->users);

        $this->assertNull(CustomerResource::getCurrentCustomer(true), 'A rejected guest link must stop profile creation.');
        $this->assertSame($count, Customer::query()->count(), 'No replacement customer is inserted.');
        $this->assertEmpty($guest->fresh()->user_id, 'The guest remains unlinked.');
        $this->assertSame((int) $guest->id, (int) $order->fresh()->customer_id, 'The purchase stays on its original profile.');

        $this->restoreRecoveryEngine();
        $resolved = CustomerResource::getCurrentCustomer(true);
        $this->assertNotNull($resolved, 'The same request can retry once linking is safe.');
        $this->assertSame((int) $guest->id, (int) $resolved->id, 'Retry links the existing history.');
        $this->assertSame($userId, (int) $guest->fresh()->user_id, 'The guest is linked to its verified owner.');
    }

    public function test_explicit_creation_still_works_without_an_eligible_guest(): void
    {
        $userId = WPUserFactory::create();
        wp_set_current_user($userId);
        $resolved = CustomerResource::getCurrentCustomer(true);
        $this->assertNotNull($resolved, 'A new buyer can create a customer profile.');
        $this->assertSame($userId, (int) $resolved->user_id, 'The new profile belongs to the buyer.');
    }

    // =========================================================================
    // Spec 68: Returns null when user is not logged in
    // =========================================================================

    public function test_returns_null_when_not_logged_in(): void
    {
        wp_set_current_user(0);

        $result = CustomerResource::getCurrentCustomer();

        $this->assertNull($result);
    }

    // =========================================================================
    // Spec 69: Returns existing customer matched by user_id or email
    // =========================================================================

    public function test_returns_existing_customer_for_logged_in_user(): void
    {
        $factory = new CustomerFactory();
        $email = 'gc-exist-' . wp_generate_password(4, false) . '@example.com';
        $userId = static::factory()->user->create([
            'user_email' => $email,
            'role'       => 'subscriber',
        ]);

        $customer = $factory->create([
            'email'   => $email,
            'user_id' => $userId,
        ]);

        wp_set_current_user($userId);

        $result = CustomerResource::getCurrentCustomer();

        $this->assertNotNull($result);
        $this->assertSame($customer->id, $result->id);
        $this->assertSame($email, $result->email);
    }

}
