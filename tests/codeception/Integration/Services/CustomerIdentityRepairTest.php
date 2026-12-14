<?php

namespace Tests\Integration\Services;

use FluentCart\Api\Resource\CustomerResource;
use FluentCart\App\Models\Customer;
use FluentCart\App\Models\CustomerMeta;
use FluentCart\App\Models\Meta;
use FluentCart\App\Models\Order;
use FluentCart\App\Services\CustomerIdentity\CustomerMerger;
use FluentCart\App\Services\CustomerIdentity\CustomerMergeState;
use FluentCart\App\Services\CustomerIdentity\CustomerRecoveryService;
use FluentCart\App\Services\CustomerIdentity\EmailClaimService;
use FluentCart\App\Services\CustomerIdentity\EmailVerificationService;
use FluentCart\App\Services\Filter\CustomerFilter;
use lucatume\WPBrowser\TestCase\WPTestCase;
use Tests\Support\Factory\CustomerFactory;
use Tests\Support\Factory\OrderFactory;
use Tests\Support\Factory\ProductFactory;
use Tests\Support\Factory\SubscriptionFactory;
use Tests\Support\Traits\RunsCustomerRecovery;

class CustomerIdentityRepairTest extends WPTestCase
{
    use RunsCustomerRecovery;

    protected function tearDown(): void
    {
        wp_unschedule_hook(CustomerRecoveryService::HOOK);
        remove_all_actions('fluent_cart/customer_resources_moved');
        remove_all_actions('fluent_cart/customer_email_changed');
        CustomerResource::resetCurrentCustomerRuntimeCache();
        wp_set_current_user(0);
        parent::tearDown();
    }

    public function test_confirmation_merges_historical_siblings_when_the_oldest_email_already_matches(): void
    {
        $target = (new CustomerFactory())->createWithUser();
        $old = (new CustomerFactory())->create(['user_id' => $target->user_id, 'email' => 'old@example.test']);
        $older = (new CustomerFactory())->create(['user_id' => $target->user_id, 'email' => 'older@example.test']);
        $unrelatedGuest = (new CustomerFactory())->create(['email' => $old->email]);
        $order = (new OrderFactory())->create(['customer_id' => $old->id]);
        $subscriptionOrder = (new OrderFactory())->create(['customer_id' => $older->id]);
        $product = (new ProductFactory())->create();
        $subscription = (new SubscriptionFactory())->create([
            'customer_id' => $older->id, 'parent_order_id' => $subscriptionOrder->id,
            'product_id' => $product->ID, 'variation_id' => $product->variants->first()->id,
        ]);
        $guestOrder = (new OrderFactory())->create(['customer_id' => $unrelatedGuest->id]);
        wp_set_current_user($target->user_id);

        $this->assertFalse(EmailVerificationService::isUnverified((int) $target->user_id));
        $this->assertTrue(CustomerMergeState::details($target)['has_linked_duplicates']);
        $this->assertSame('confirmed', EmailClaimService::confirmAdminChange((int) $target->user_id, $target->email));
        $this->assertSame(1, Customer::query()->where('user_id', $target->user_id)->count());
        $this->assertSame((int) $target->id, (int) $order->fresh()->customer_id);
        $this->assertSame((int) $target->id, (int) $subscription->fresh()->customer_id);
        $this->assertSame((int) $unrelatedGuest->id, (int) $guestOrder->fresh()->customer_id);
        $this->assertFalse(EmailVerificationService::isUnverified((int) $target->user_id));
        $this->assertNull(EmailClaimService::getOffer());
        $late = (new OrderFactory())->create(['customer_id' => $old->id]);
        $this->assertNotNull(EmailClaimService::getOffer(), 'Late writes to a historical address remain recoverable.');
        $this->assertSame('confirmed', EmailClaimService::confirmAdminChange((int) $target->user_id, $target->email));
        $this->assertSame((int) $target->id, (int) $late->fresh()->customer_id);
    }

    public function test_background_merge_drains_historical_addresses_and_reports_the_survivor(): void
    {
        $target = (new CustomerFactory())->createWithUser();
        $source = (new CustomerFactory())->create(['user_id' => $target->user_id, 'email' => 'old-large@example.test']);
        for ($i = 0; $i < 121; $i++) {
            (new OrderFactory())->create(['customer_id' => $source->id, 'payment_status' => 'paid', 'total_paid' => 100]);
        }
        $source->recountStat();
        $userId = (int) $target->user_id;
        $this->assertSame('recovering', EmailClaimService::confirmAdminChange($userId, $target->email));
        $this->assertEmpty($source->fresh()->user_id);
        $details = CustomerMergeState::details($source->fresh());
        $this->assertSame((int) $target->id, $details['target_id']);
        $this->assertSame('pending', $details['status']);

        $this->runNextRecoveryBatch($userId);
        $this->assertSame(21, Order::query()->where('customer_id', $source->id)->count());
        $this->assertSame(21, (int) $source->fresh()->purchase_count);
        $this->assertSame(100, (int) $target->fresh()->purchase_count, 'Each committed batch updates the retained purchase count.');
        $this->assertSame(10000, (int) $target->fresh()->ltv, 'Each committed batch updates the retained lifetime value.');
        (new OrderFactory())->create(['customer_id' => $source->id, 'payment_status' => 'paid', 'total_paid' => 100]);
        for ($i = 0; $i < 4; $i++) {
            $state = $this->runNextRecoveryBatch($userId);
            if ($state['status'] !== 'pending') {
                break;
            }
        }
        $this->assertSame('completed', $state['status']);
        $this->assertSame(122, Order::query()->where('customer_id', $target->id)->count());
        $this->assertSame(0, (int) $source->fresh()->purchase_count);
        $this->assertSame(0, (int) $source->fresh()->ltv);
        $this->assertFalse(CustomerMergeState::details($source->fresh())['has_remaining_resources']);
    }

    public function test_failed_merge_rolls_back_unlinks_statistics_and_merge_markers(): void
    {
        $target = (new CustomerFactory())->createWithUser();
        $source = (new CustomerFactory())->create(['user_id' => $target->user_id, 'email' => 'rollback@example.test', 'purchase_count' => 9]);
        $order = (new OrderFactory())->create(['customer_id' => $source->id]);
        add_action('fluent_cart/customer_resources_moved', function () {
            throw new \RuntimeException('Handoff failed');
        });
        $this->assertSame('failed', EmailClaimService::confirmAdminChange((int) $target->user_id, $target->email));
        $this->assertSame((int) $target->user_id, (int) $source->fresh()->user_id);
        $this->assertSame((int) $source->id, (int) $order->fresh()->customer_id);
        $this->assertSame(9, (int) $source->fresh()->purchase_count);
        $this->assertSame(0, Meta::query()->where('object_type', CustomerMergeState::TYPE)->count());
    }

    public function test_foreground_incomplete_status_survives_reload_and_clears_after_recovery(): void
    {
        $target = (new CustomerFactory())->createWithUser();
        $source = (new CustomerFactory())->create(['user_id' => $target->user_id, 'email' => 'incomplete@example.test']);
        $order = (new OrderFactory())->create(['customer_id' => $source->id]);
        $userId = (int) $target->user_id;
        add_action('fluent_cart/customer_resources_moved', function ($payload) {
            CustomerMeta::query()->create([
                'customer_id' => $payload['from_customer_id'], 'meta_key' => 'extension_pending', 'meta_value' => 'kept',
            ]);
        });

        $this->assertSame('incomplete', EmailClaimService::confirmAdminChange($userId, $target->email), 'Resources left by an extension must report incomplete.');
        wp_cache_delete($userId, 'user_meta');
        $this->assertSame('incomplete', CustomerMergeState::details($target->fresh())['status'], 'The retained profile must show the warning after reload.');
        $details = CustomerMergeState::details($source->fresh());
        $this->assertSame('incomplete', $details['status'], 'The source must not describe an incomplete merge as completed.');
        $this->assertTrue($details['has_remaining_resources'], 'The leftover resource remains recoverable.');
        $this->assertSame((int) $target->id, $details['target_id'], 'The source still points to the retained profile.');
        $this->assertSame((int) $target->id, (int) $order->fresh()->customer_id, 'The order moves despite the incomplete extension handoff.');
        $this->assertSame('kept', $source->fresh()->getMeta('extension_pending'), 'The extension data must survive.');

        remove_all_actions('fluent_cart/customer_resources_moved');
        $this->assertSame('confirmed', EmailClaimService::confirmAdminChange($userId, $target->email), 'A retry recovers the remaining resource.');
        wp_cache_delete($userId, 'user_meta');
        $this->assertSame('completed', CustomerMergeState::details($target->fresh())['status'], 'A successful retry clears the retained warning.');
        $this->assertSame('completed', CustomerMergeState::details($source->fresh())['status'], 'A successful retry clears the source warning.');
        $this->assertFalse(CustomerMergeState::details($source->fresh())['has_remaining_resources'], 'The source is drained.');
        $this->assertSame('kept', $target->fresh()->getMeta('extension_pending'), 'Recovery preserves the extension data.');

        (new OrderFactory())->create(['customer_id' => $source->id]);
        $details = CustomerMergeState::details($source->fresh());
        $this->assertSame('completed', $details['status'], 'A late write does not change the prior merge result.');
        $this->assertTrue($details['has_remaining_resources'], 'Late history still triggers the recovery notice.');
    }

    public function test_merge_details_ignore_progress_for_another_retained_customer(): void
    {
        $target = (new CustomerFactory())->createWithUser();
        $source = (new CustomerFactory())->create();
        $other = (new CustomerFactory())->create(['user_id' => $target->user_id]);
        CustomerMergeState::record((int) $source->id, (int) $target->id);
        update_user_meta((int) $target->user_id, CustomerRecoveryService::META_KEY, [
            'customer_id' => (int) $other->id, 'status' => 'incomplete',
        ]);

        $this->assertSame('', CustomerMergeState::details($target)['status'], 'Another target\'s progress must not mark this profile incomplete.');
        $this->assertSame('completed', CustomerMergeState::details($source)['status'], 'Another merge must not change this source\'s result.');
    }

    public function test_foreground_result_rolls_back_when_finalization_throws(): void
    {
        $target = (new CustomerFactory())->createWithUser();
        $email = $target->email;
        $target->update(['email' => 'before-finalization@example.test']);
        $source = (new CustomerFactory())->create(['user_id' => $target->user_id]);
        $order = (new OrderFactory())->create(['customer_id' => $source->id]);
        $userId = (int) $target->user_id;
        $previous = ['customer_id' => (int) $target->id, 'status' => 'incomplete', 'email' => $email];
        update_user_meta($userId, CustomerRecoveryService::META_KEY, $previous);
        $duringFinalization = [];
        add_action('fluent_cart/customer_email_changed', function ($payload) use ($userId, &$duringFinalization) {
            $duringFinalization = CustomerRecoveryService::progress($userId);
            throw new \RuntimeException('Finalization failed');
        });

        $this->assertSame('failed', EmailClaimService::confirmAdminChange($userId, $email), 'Finalization errors fail the confirmation.');
        $this->assertSame('completed', $duringFinalization['status'] ?? '', 'The foreground result was written before the failure.');
        wp_cache_delete($userId, 'user_meta');
        $this->assertSame($previous, CustomerRecoveryService::progress($userId), 'Rollback restores the previous durable result.');
        $this->assertSame((int) $source->id, (int) $order->fresh()->customer_id, 'Rollback restores order ownership.');
        $this->assertSame($userId, (int) $source->fresh()->user_id, 'Rollback restores the source login link.');
    }

    public function test_retained_source_statistics_are_recounted_and_empty_sources_leave_the_customer_list(): void
    {
        $target = (new CustomerFactory())->createWithUser();
        $source = (new CustomerFactory())->create(['purchase_count' => 121, 'ltv' => 340250]);
        (new OrderFactory())->create(['customer_id' => $source->id, 'payment_status' => 'paid', 'total_paid' => 100]);

        $this->assertTrue(CustomerMerger::absorb($source, $target));
        $this->assertSame(0, (int) $source->fresh()->purchase_count);
        $this->assertSame(0, (int) $source->fresh()->ltv);
        $ids = (new CustomerFilter())->buildQuery()->pluck('id')->map('intval')->toArray();
        $this->assertNotContains((int) $source->id, $ids);
        $this->assertContains((int) $target->id, $ids);
        $this->assertNotNull($source->fresh());

        (new OrderFactory())->create(['customer_id' => $source->id]);
        $ids = (new CustomerFilter())->buildQuery()->pluck('id')->map('intval')->toArray();
        $this->assertContains((int) $source->id, $ids, 'Late writes must remain visible for recovery.');
    }

}
