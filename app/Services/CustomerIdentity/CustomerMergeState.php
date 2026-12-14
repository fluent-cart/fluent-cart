<?php

namespace FluentCart\App\Services\CustomerIdentity;

use FluentCart\App\Models\Customer;
use FluentCart\App\Models\Meta;
use FluentCart\App\Models\User;
use FluentCart\Framework\Database\Orm\Builder;

class CustomerMergeState
{
    const TYPE = 'customer_merge';

    public static function hasLinkedDuplicates(int $userId): bool
    {
        return $userId > 0 && Customer::query()->where('user_id', $userId)->limit(2)->pluck('id')->count() > 1;
    }

    public static function record(int $sourceId, int $targetId): void
    {
        Customer::query()->getConnection()->transaction(function () use ($sourceId, $targetId) {
            $source = Customer::query()->where('id', $sourceId)->lockForUpdate()->first();
            $existingTarget = static::targetId($sourceId, true);
            if (!$source || $sourceId === $targetId || !$targetId || ($existingTarget && $existingTarget !== $targetId)) {
                throw new \RuntimeException('Customer merge ownership changed.');
            }
            Meta::query()->updateOrCreate([
                'object_type' => static::TYPE,
                'object_id' => $sourceId,
                'meta_key' => 'target',
            ], ['meta_value' => $targetId]);
            // Keep older aliases pointed at the surviving customer after a later merge.
            Meta::query()->where('object_type', static::TYPE)->where('meta_key', 'target')
                ->where('meta_value', (string) $sourceId)->update(['meta_value' => (string) $targetId]);
        });
    }

    public static function targetId(int $sourceId, bool $lock = false): int
    {
        $query = Meta::query()->where('object_type', static::TYPE)->where('object_id', $sourceId)->where('meta_key', 'target');
        if ($lock) {
            $query->lockForUpdate();
        }
        return (int) $query->value('meta_value');
    }

    public static function unmapped(Builder $query): Builder
    {
        return $query->whereNotExists(function ($aliases) {
            $aliases->selectRaw('1')->from('fct_meta')->where('object_type', static::TYPE)
                ->where('meta_key', 'target')->whereColumn('object_id', 'fct_customers.id');
        });
    }

    public static function supportsLinkingTransactions(): bool
    {
        global $wpdb;
        static $tables = null;
        if ($tables === null) {
            $tables = [(new Customer())->getTable(), (new Meta())->getTable()];
        }
        return CustomerMerger::tablesSupportTransactions([
            $wpdb->users,
            $wpdb->prefix . $tables[0],
            $wpdb->prefix . $tables[1],
        ]);
    }

    public static function setUser(int $customerId, int $userId, ?string $expectedEmail = null): bool
    {
        if (!static::supportsLinkingTransactions()) {
            return false;
        }
        return Customer::query()->getConnection()->transaction(function () use ($customerId, $userId, $expectedEmail) {
            $user = $userId ? User::query()->where('ID', $userId)->lockForUpdate()->first() : null;
            if ($userId && (!$user || Customer::query()->where('user_id', $userId)->exists())) {
                return false;
            }
            $customer = Customer::query()->where('id', $customerId)->lockForUpdate()->first();
            if (!$customer || static::targetId($customerId, true) || ($userId && $customer->user_id)) {
                return false;
            }
            if ($expectedEmail !== null && (!$user
                || !EmailVerificationService::isSame($user->user_email, $expectedEmail)
                || !EmailVerificationService::isSame($customer->email, $expectedEmail))) {
                return false;
            }
            $customer->user_id = $userId ?: null;
            return $customer->save();
        });
    }

    public static function details(Customer $customer): array
    {
        $targetId = static::targetId((int) $customer->id);
        $target = $targetId ? Customer::query()->find($targetId) : $customer;
        if (!$target) {
            return [];
        }
        $progress = $target->user_id ? CustomerRecoveryService::progress((int) $target->user_id) : [];
        if ((int) ($progress['customer_id'] ?? 0) !== (int) $target->id) {
            $progress = [];
        }
        $user = $target->user_id ? get_userdata((int) $target->user_id) : false;
        return [
            'target_id' => $targetId,
            'status' => $progress['status'] ?? ($targetId ? 'completed' : ''),
            'has_remaining_resources' => $targetId && CustomerMerger::hasRecoverableCustomers(Customer::query()->where('id', $customer->id)),
            'has_linked_duplicates' => static::hasLinkedDuplicates((int) $target->user_id),
            'has_recoverable_history' => $user && CustomerRecoveryService::hasRecoverableSources($user->user_email, (int) $target->id),
            'account_email' => $user ? $user->user_email : '',
        ];
    }

    public static function visibleCustomers(Builder $query): Builder
    {
        return $query->where(function ($visible) {
            $visible->whereNotExists(function ($aliases) {
                $aliases->selectRaw('1')->from('fct_meta')->where('object_type', static::TYPE)
                    ->where('meta_key', 'target')->whereColumn('object_id', 'fct_customers.id');
            })->orWhere('user_id', '>', 0)->orWhere(function ($remaining) {
                CustomerMerger::withRecoverableResources($remaining);
            });
        });
    }
}
