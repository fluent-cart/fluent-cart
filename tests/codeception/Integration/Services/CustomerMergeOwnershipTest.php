<?php

namespace Tests\Integration\Services;

use FluentCart\Api\Resource\CustomerResource;
use FluentCart\App\Models\Customer;
use FluentCart\App\Models\Meta;
use FluentCart\App\Models\Order;
use FluentCart\App\Services\AuthService;
use FluentCart\App\Services\CustomerIdentity\CustomerMerger;
use FluentCart\App\Services\CustomerIdentity\CustomerMergeState;
use FluentCart\App\Services\CustomerIdentity\CustomerRecoveryService;
use FluentCart\App\Services\CustomerIdentity\EmailClaimService;
use lucatume\WPBrowser\TestCase\WPTestCase;
use Tests\Support\Factory\CustomerFactory;
use Tests\Support\Factory\OrderFactory;
use Tests\Support\Factory\WPUserFactory;
use Tests\Support\Traits\RunsCustomerRecovery;

class CustomerMergeOwnershipTest extends WPTestCase
{
    use RunsCustomerRecovery;

    protected function tearDown(): void
    {
        wp_unschedule_hook(CustomerRecoveryService::HOOK);
        CustomerResource::resetCurrentCustomerRuntimeCache();
        wp_set_current_user(0);
        parent::tearDown();
    }

    public function test_confirmation_preserves_a_foreign_alias_and_its_remaining_order(): void
    {
        $owner = (new CustomerFactory())->createWithUser();
        $claimant = (new CustomerFactory())->createWithUser();
        $source = (new CustomerFactory())->create(['email' => $claimant->email]);
        CustomerMergeState::record((int) $source->id, (int) $owner->id);
        $order = (new OrderFactory())->create(['customer_id' => $source->id]);

        $this->assertSame('confirmed', EmailClaimService::confirmAdminChange((int) $claimant->user_id, $claimant->email), 'The claimant can confirm their own email.');
        $this->assertSame((int) $source->id, (int) $order->fresh()->customer_id, 'Email proof must not transfer another account\'s mapped history.');
        $this->assertSame((int) $owner->id, CustomerMergeState::details($source->fresh())['target_id'], 'The established mapping must remain unchanged.');
        $this->assertFalse(CustomerRecoveryService::hasRecoverableSources($claimant->email, (int) $claimant->id), 'A foreign alias must not produce a recovery offer.');

        $this->assertSame('confirmed', EmailClaimService::confirmAdminChange((int) $owner->user_id, $owner->email), 'The original owner can still recover historical addresses.');
        $this->assertSame((int) $owner->id, (int) $order->fresh()->customer_id, 'The order reaches its established owner.');
    }

    public function test_confirmation_without_a_customer_does_not_adopt_a_foreign_alias(): void
    {
        $owner = (new CustomerFactory())->createWithUser();
        $userId = WPUserFactory::create(['user_email' => 'new-claimant@example.test'], false);
        $source = (new CustomerFactory())->create(['email' => 'new-claimant@example.test']);
        CustomerMergeState::record((int) $source->id, (int) $owner->id);
        $order = (new OrderFactory())->create(['customer_id' => $source->id]);

        $this->assertSame('confirmed', EmailClaimService::confirmAdminChange($userId, $source->email), 'The claimant gets their own profile.');
        $this->assertEmpty($source->fresh()->user_id, 'An alias must not become the claimant\'s main profile.');
        $this->assertNotSame((int) $source->id, (int) Customer::query()->where('user_id', $userId)->value('id'), 'The claimant uses a separate customer.');
        $this->assertSame((int) $source->id, (int) $order->fresh()->customer_id, 'The mapped purchase remains protected.');
    }

    public function test_trusted_login_does_not_attach_a_foreign_alias_by_email(): void
    {
        $owner = (new CustomerFactory())->createWithUser();
        $userId = WPUserFactory::create(['user_email' => 'login-claimant@example.test']);
        $source = (new CustomerFactory())->create(['email' => 'login-claimant@example.test']);
        CustomerMergeState::record((int) $source->id, (int) $owner->id);
        wp_set_current_user($userId);
        CustomerResource::resetCurrentCustomerRuntimeCache();

        $resolved = CustomerResource::getCurrentCustomer(true);

        $this->assertNotNull($resolved, 'The login can create its own customer.');
        $this->assertNotSame((int) $source->id, (int) $resolved->id, 'The login must not adopt the historical alias.');
        $this->assertEmpty($source->fresh()->user_id, 'Resolving the login preserves the alias.');
    }

    public function test_registration_does_not_create_an_account_from_a_mapped_source(): void
    {
        $owner = (new CustomerFactory())->createWithUser();
        $source = (new CustomerFactory())->create(['email' => 'alias-register@example.test']);
        CustomerMergeState::record((int) $source->id, (int) $owner->id);

        $result = AuthService::createUserFromCustomer($source);

        $this->assertWPError($result, 'A mapped source cannot be used to register a new owner.');
        $this->assertFalse(get_user_by('email', $source->email), 'Rejected registration creates no WordPress account.');
        $this->assertEmpty($source->fresh()->user_id, 'The mapped source remains unlinked.');
    }

    /** @dataProvider customerResourceClasses */
    public function test_customer_creation_does_not_reuse_a_mapped_email(string $resource): void
    {
        $owner = (new CustomerFactory())->createWithUser();
        $userId = WPUserFactory::create(['user_email' => 'checkout-claimant@example.test']);
        $source = (new CustomerFactory())->create(['email' => 'checkout-claimant@example.test']);
        CustomerMergeState::record((int) $source->id, (int) $owner->id);
        wp_set_current_user($userId);

        $result = $resource::create(['email' => $source->email, 'user_id' => $userId, 'first_name' => 'New', 'last_name' => 'Owner']);

        $this->assertFalse(is_wp_error($result), 'A separate customer can be created.');
        $this->assertSame(1, Customer::query()->where('user_id', $userId)->count(), 'The checkout creates a customer for this login.');
        $this->assertEmpty($source->fresh()->user_id, 'The existing alias is not reused.');
    }

    public static function customerResourceClasses(): array
    {
        return [[CustomerResource::class], [\FluentCart\Api\Resource\FrontendResource\CustomerResource::class]];
    }

    public function test_direct_absorb_cannot_override_a_foreign_mapping(): void
    {
        $owner = (new CustomerFactory())->createWithUser();
        $other = (new CustomerFactory())->createWithUser();
        $source = (new CustomerFactory())->create();
        CustomerMergeState::record((int) $source->id, (int) $owner->id);
        $order = (new OrderFactory())->create(['customer_id' => $source->id]);

        $this->assertFalse(CustomerMerger::absorb($source, $other), 'The transfer boundary must enforce mapping ownership.');
        $this->assertSame((int) $source->id, (int) $order->fresh()->customer_id, 'A rejected merge moves no order.');
        $this->assertSame((int) $owner->id, CustomerMergeState::details($source->fresh())['target_id'], 'A rejected merge changes no mapping.');
    }

    public function test_absorb_rechecks_a_source_link_changed_after_it_was_loaded(): void
    {
        $target = (new CustomerFactory())->createWithUser();
        $source = (new CustomerFactory())->create();
        $order = (new OrderFactory())->create(['customer_id' => $source->id]);
        Customer::query()->where('id', $source->id)->update(['user_id' => WPUserFactory::create()]);

        $this->assertFalse(CustomerMerger::absorb($source, $target), 'A stale model must not bypass the live ownership check.');
        $this->assertSame((int) $source->id, (int) $order->fresh()->customer_id, 'The newly linked owner keeps the order.');
    }

    public function test_record_cannot_replace_an_existing_mapping(): void
    {
        $owner = (new CustomerFactory())->createWithUser();
        $other = (new CustomerFactory())->createWithUser();
        $source = (new CustomerFactory())->create();
        CustomerMergeState::record((int) $source->id, (int) $owner->id);
        $rejected = false;
        try {
            CustomerMergeState::record((int) $source->id, (int) $other->id);
        } catch (\RuntimeException $exception) {
            $rejected = true;
        }
        $this->assertTrue($rejected, 'Recording an alias must not overwrite a different owner.');
        $this->assertSame((int) $owner->id, CustomerMergeState::details($source->fresh())['target_id'], 'The original mapping survives rejection.');
    }

    public function test_merging_a_retained_profile_keeps_its_aliases_on_the_same_login(): void
    {
        $target = (new CustomerFactory())->createWithUser();
        $previousTarget = (new CustomerFactory())->create(['user_id' => $target->user_id, 'email' => 'previous-target@example.test']);
        $source = (new CustomerFactory())->create(['email' => 'old-alias@example.test']);
        CustomerMergeState::record((int) $source->id, (int) $previousTarget->id);
        $order = (new OrderFactory())->create(['customer_id' => $source->id]);

        $this->assertSame('confirmed', EmailClaimService::confirmAdminChange((int) $target->user_id, $target->email), 'Consolidating two retained profiles on one login remains supported.');
        $this->assertSame((int) $target->id, CustomerMergeState::details($source->fresh())['target_id'], 'The older alias follows its retained profile to the survivor.');
        $this->assertSame((int) $target->id, (int) $order->fresh()->customer_id, 'Same-account history still moves.');
    }

    public function test_queued_email_recovery_preserves_foreign_mappings(): void
    {
        $owner = (new CustomerFactory())->createWithUser();
        $target = (new CustomerFactory())->createWithUser();
        $source = (new CustomerFactory())->create(['email' => $target->email]);
        CustomerMergeState::record((int) $source->id, (int) $owner->id);
        $order = (new OrderFactory())->create(['customer_id' => $source->id]);
        $this->createRecoverySources($target);

        $this->assertSame('recovering', EmailClaimService::confirmAdminChange((int) $target->user_id, $target->email), 'Six guest sources require queued recovery.');
        for ($i = 0; $i < 8; $i++) {
            $state = $this->runNextRecoveryBatch((int) $target->user_id);
            if ($state['status'] !== 'pending') {
                break;
            }
        }
        $this->assertSame('completed', $state['status'], 'Eligible guest recovery finishes.');
        $this->assertSame(6, Order::query()->where('customer_id', $target->id)->count(), 'Only genuinely unowned guest history moves.');
        $this->assertSame((int) $source->id, (int) $order->fresh()->customer_id, 'The foreign alias keeps its order.');
        $this->assertSame((int) $owner->id, CustomerMergeState::details($source->fresh())['target_id'], 'The foreign mapping is not replaced by a worker.');
    }

    public function test_queued_source_ids_do_not_override_a_changed_mapping(): void
    {
        $target = (new CustomerFactory())->createWithUser();
        $other = (new CustomerFactory())->createWithUser();
        $source = (new CustomerFactory())->create(['user_id' => $target->user_id, 'email' => 'old-job@example.test']);
        for ($i = 0; $i < 101; $i++) {
            (new OrderFactory())->create(['customer_id' => $source->id]);
        }
        $this->assertSame('recovering', EmailClaimService::confirmAdminChange((int) $target->user_id, $target->email), 'The source is reserved for a queued merge.');
        Meta::query()->where('object_type', CustomerMergeState::TYPE)->where('object_id', $source->id)
            ->where('meta_key', 'target')->update(['meta_value' => (string) $other->id]);

        $state = $this->runNextRecoveryBatch((int) $target->user_id);

        $this->assertSame('cancelled', $state['status'], 'A queued source list must not grant authority over a changed mapping.');
        $this->assertSame(101, Order::query()->where('customer_id', $source->id)->count(), 'No order moves after ownership changes.');
        $this->assertSame((int) $other->id, CustomerMergeState::details($source->fresh())['target_id'], 'The worker preserves the current mapping.');
    }
}
