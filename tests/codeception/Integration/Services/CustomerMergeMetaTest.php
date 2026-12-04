<?php

namespace Tests\Integration\Services;

use FluentCart\App\Models\CustomerMeta;
use FluentCart\App\Models\Customer;
use FluentCart\App\Services\CustomerIdentity\CustomerRecoveryService;
use FluentCart\App\Services\CustomerIdentity\EmailClaimService;
use lucatume\WPBrowser\TestCase\WPTestCase;
use Tests\Support\Factory\CustomerFactory;
use Tests\Support\Factory\OrderFactory;
use Tests\Support\Traits\RunsCustomerRecovery;

class CustomerMergeMetaTest extends WPTestCase
{
    use RunsCustomerRecovery;

    protected function tearDown(): void
    {
        wp_unschedule_hook(CustomerRecoveryService::HOOK);
        parent::tearDown();
    }

    /** @dataProvider guestOrder */
    public function test_guest_and_sibling_meta_survive_in_either_source_order(bool $guestFirst): void
    {
        $target = (new CustomerFactory())->createWithUser();
        $first = (new CustomerFactory())->create(['email' => $target->email, 'user_id' => $guestFirst ? null : $target->user_id]);
        $second = (new CustomerFactory())->create(['email' => $target->email, 'user_id' => $guestFirst ? $target->user_id : null]);
        $target->updateMeta('customer_tax_info', 'target-tax');
        $first->updateMeta('customer_tax_info', 'first-tax');
        $second->updateMeta('customer_tax_info', 'second-tax');

        $this->assertSame('confirmed', EmailClaimService::confirmAdminChange($target->user_id, $target->email), 'All sources merge');

        $this->assertSame('target-tax', $target->getMeta('customer_tax_info'), 'The target keeps its active value');
        $this->assertSame('first-tax', $target->getMeta('_merged_' . $first->id . '_customer_tax_info'), 'The first source is archived');
        $this->assertSame('second-tax', $target->getMeta('_merged_' . $second->id . '_customer_tax_info'), 'The second source is archived');
        $this->assertSame(0, CustomerMeta::query()->whereIn('customer_id', [$first->id, $second->id])->count(), 'Every source row moves');
    }

    public static function guestOrder(): array
    {
        return [[true], [false]];
    }

    public function test_meta_written_after_queuing_is_archived_when_the_batch_runs(): void
    {
        $target = (new CustomerFactory())->createWithUser();
        $source = (new CustomerFactory())->create(['email' => $target->email, 'user_id' => $target->user_id]);
        $target->updateMeta('customer_tax_info', 'target-tax');
        for ($i = 0; $i < 101; $i++) {
            (new OrderFactory())->create(['customer_id' => $source->id]);
        }
        $this->assertSame('recovering', EmailClaimService::confirmAdminChange($target->user_id, $target->email), 'Recovery is queued');
        $late = $source->updateMeta('customer_tax_info', 'late-tax');

        for ($i = 0; $i < 3; $i++) {
            $state = $this->runNextRecoveryBatch($target->user_id);
        }

        $this->assertSame('completed', $state['status'], 'The queued recovery finishes');
        $this->assertSame('target-tax', $target->getMeta('customer_tax_info'), 'The active value remains');
        $this->assertSame('late-tax', $target->getMeta('_merged_' . $source->id . '_customer_tax_info'), 'Late metadata survives');
        $this->assertSame((int) $target->id, (int) CustomerMeta::query()->where('id', $late->id)->value('customer_id'), 'The original meta row moves');
    }

    /** @dataProvider longKeyCharacters */
    public function test_long_conflicting_keys_keep_distinct_archives(string $character): void
    {
        $target = (new CustomerFactory())->createWithUser();
        $source = (new CustomerFactory())->create(['email' => $target->email, 'user_id' => $target->user_id]);
        $prefix = str_repeat($character, 181);
        $target->updateMeta($prefix . 'x', 'target-x');
        $target->updateMeta($prefix . 'y', 'target-y');
        $source->updateMeta($prefix . 'x', 'source-x');
        $source->updateMeta($prefix . 'y', 'source-y');

        $this->assertSame('confirmed', EmailClaimService::confirmAdminChange($target->user_id, $target->email), 'Long keys do not block confirmation');

        $meta = CustomerMeta::query()->where('customer_id', $target->id)->pluck('meta_value', 'meta_key')->toArray();
        $this->assertEqualsCanonicalizing(['target-x', 'target-y', 'source-x', 'source-y'], array_values($meta), 'Every distinct value has a distinct key');
        foreach (array_keys($meta) as $key) {
            $this->assertLessThanOrEqual(192, mb_strlen($key), 'Archive keys fit the schema');
        }
    }

    public function test_an_existing_archive_is_preserved_when_the_same_source_collides_again(): void
    {
        $target = (new CustomerFactory())->createWithUser();
        $source = (new CustomerFactory())->create(['email' => $target->email, 'user_id' => $target->user_id]);
        $target->updateMeta('customer_tax_info', 'target-tax');
        $archiveKey = '_merged_' . $source->id . '_customer_tax_info';
        $target->updateMeta($archiveKey, 'earlier-tax');
        $incoming = $source->updateMeta('customer_tax_info', 'new-tax');

        $this->assertSame('confirmed', EmailClaimService::confirmAdminChange($target->user_id, $target->email), 'Repeated recovery succeeds');

        $this->assertSame('earlier-tax', $target->getMeta($archiveKey), 'The previous archive stays intact');
        $this->assertSame('new-tax', CustomerMeta::query()->where('id', $incoming->id)->value('meta_value'), 'The new row is not deleted');
        $keys = CustomerMeta::query()->where('customer_id', $target->id)->pluck('meta_key')->toArray();
        $this->assertCount(3, array_unique($keys), 'The incoming value gets a separate archive key');
    }

    public static function longKeyCharacters(): array
    {
        return [['a'], ['é']];
    }

    /** @dataProvider mergeExecution */
    public function test_failed_transfer_rolls_back_meta_archives(bool $queued): void
    {
        $target = (new CustomerFactory())->createWithUser();
        $source = (new CustomerFactory())->create(['email' => $target->email, 'user_id' => $target->user_id]);
        $target->updateMeta('customer_tax_info', 'target-tax');
        if ($queued) {
            for ($i = 0; $i < 101; $i++) {
                $source->updateMeta('filler_' . $i, 'kept');
            }
        }
        $incoming = $source->updateMeta('customer_tax_info', 'source-tax');
        if ($queued) {
            $this->assertSame('recovering', EmailClaimService::confirmAdminChange($target->user_id, $target->email), 'Recovery is queued');
        }
        $fail = function () {
            throw new \RuntimeException('Transfer failed');
        };
        add_action('fluent_cart/customer_resources_moved', $fail);
        try {
            if ($queued) {
                $this->runNextRecoveryBatch($target->user_id);
                $state = $this->runNextRecoveryBatch($target->user_id);
                $this->assertSame(1, $state['attempts'], 'The failed batch remains retryable');
            } else {
                $this->assertSame('failed', EmailClaimService::confirmAdminChange($target->user_id, $target->email), 'The confirmation reports the exception');
            }
        } finally {
            remove_action('fluent_cart/customer_resources_moved', $fail);
        }

        if (!$queued) {
            $this->assertSame((int) $target->user_id, (int) Customer::query()->find($source->id)->user_id, 'Foreground failure also rolls back unlinking');
        } else {
            $this->assertEmpty(Customer::query()->find($source->id)->user_id, 'Queuing already committed the unlink');
        }
        $this->assertSame('customer_tax_info', CustomerMeta::query()->where('id', $incoming->id)->value('meta_key'), 'The rename rolls back');
        $this->assertSame((int) $source->id, (int) CustomerMeta::query()->where('id', $incoming->id)->value('customer_id'), 'The transfer rolls back');
        $this->assertSame('target-tax', $target->getMeta('customer_tax_info'), 'The target value is unchanged');
        $this->assertSame('source-tax', CustomerMeta::query()->where('id', $incoming->id)->value('meta_value'), 'The incoming value is never deleted');
    }

    public static function mergeExecution(): array
    {
        return [[false], [true]];
    }
}
