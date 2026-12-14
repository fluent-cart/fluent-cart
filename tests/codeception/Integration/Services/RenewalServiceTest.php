<?php

namespace Tests\Integration\Services;

use FluentCart\App\Helpers\Status;
use FluentCart\App\Models\Order;
use FluentCart\App\Models\OrderTransaction;
use FluentCart\App\Models\Subscription;
use FluentCart\App\Modules\StoreManagedRenewal\Services\RenewalService;
use FluentCart\App\Modules\Subscriptions\Services\SubscriptionManagementMode;
use FluentCart\App\Modules\Subscriptions\Services\SystemChargeService;
use FluentCart\App\Modules\Subscriptions\Services\SubscriptionService;
use FluentCart\App\Services\Payments\SubscriptionHelper;
use Tests\Support\DatabaseTestCase;
use Tests\Support\FakeSystemGateway;
use Tests\Support\Factory\CustomerFactory;
use Tests\Support\Factory\OrderFactory;
use Tests\Support\Factory\OrderItemFactory;
use Tests\Support\Factory\ProductFactory;
use Tests\Support\Factory\SubscriptionFactory;
use Tests\Support\Traits\ConfiguresStoreOrderMode;

class RenewalServiceTest extends DatabaseTestCase
{
    use ConfiguresStoreOrderMode;

    private CustomerFactory $customerFactory;
    private ProductFactory $productFactory;
    private OrderFactory $orderFactory;
    private OrderItemFactory $itemFactory;
    private SubscriptionFactory $subscriptionFactory;
    private array $postponedBillingDates = [];
    private array $queuedCharges = [];

    public function setUp(): void
    {
        parent::setUp();

        $this->customerFactory = new CustomerFactory();
        $this->productFactory = new ProductFactory();
        $this->orderFactory = new OrderFactory();
        $this->itemFactory = new OrderItemFactory();
        $this->subscriptionFactory = new SubscriptionFactory();

        // OrderFactory creates live-mode orders; renewals only run when the
        // store mode matches.
        $this->setStoreOrderMode('live');

        // Other classes commit subscriptions past the per-test rollback; a due
        // one would be picked ahead of this test's fixtures. RenewalService opens
        // its own transaction, which commits this update, so tearDown restores it.
        $this->postponedBillingDates = Subscription::query()->pluck('next_billing_date', 'id')->all();
        Subscription::query()->update(['next_billing_date' => gmdate('Y-m-d H:i:s', time() + 30 * DAY_IN_SECONDS)]);
    }

    public function tearDown(): void
    {
        foreach ($this->queuedCharges as $args) {
            as_unschedule_all_actions(SystemChargeService::HOOK, $args, SystemChargeService::SCHEDULER_GROUP);
            as_unschedule_all_actions(SystemChargeService::RECONCILE_HOOK, [$args[0]], SystemChargeService::SCHEDULER_GROUP);
        }
        foreach ($this->postponedBillingDates as $id => $date) {
            Subscription::query()->where('id', $id)->update(['next_billing_date' => $date]);
        }
        parent::tearDown();
    }

    public function test_create_renewal_invoice_copies_parent_address_and_tax_snapshot(): void
    {
        ['subscription' => $subscription, 'order' => $order] = $this->makeSubscriptionSetup([
            'collection_method' => 'manual',
            'billing_interval'  => 'daily',
            'next_billing_date' => gmdate('Y-m-d H:i:s', time() - HOUR_IN_SECONDS),
        ]);

        $order->updateMeta('tax_id', 'VAT-ABC-123');
        $order->updateMeta('vat_tax_id', 'VAT-LEGACY-456');
        $order->updateMeta('business_info', [
            'company_name' => 'Acme Inc.',
            'tax_number'   => 'VAT-ABC-123',
        ]);
        $order->updateMeta('store_business_info', [
            'business_name' => 'FluentCart Store',
            'seller_tax_id' => 'SELLER-123',
        ]);

        $created = RenewalService::createRenewalOrders($subscription);

        $this->assertFalse(is_wp_error($created));
        $this->assertCount(1, $created);

        $invoice = Order::query()->find($created[0]->id);

        $this->assertSame('123 Main St', $invoice->billing_address->address_1);
        $this->assertSame('456 Oak Ave', $invoice->shipping_address->address_1);
        $this->assertSame('VAT-ABC-123', $invoice->getMeta('tax_id'));
        $this->assertSame('VAT-LEGACY-456', $invoice->getMeta('vat_tax_id'));
        $this->assertSame('Acme Inc.', $invoice->getMeta('business_info')['company_name']);
        $this->assertSame('SELLER-123', $invoice->getMeta('store_business_info')['seller_tax_id']);
    }

    public function test_create_renewal_invoice_copies_parent_custom_field_answers(): void
    {
        ['subscription' => $subscription, 'order' => $order] = $this->makeSubscriptionSetup([
            'collection_method' => 'manual',
            'billing_interval'  => 'daily',
            'next_billing_date' => gmdate('Y-m-d H:i:s', time() - HOUR_IN_SECONDS),
        ]);

        $answers = [
            'note'   => ['label' => 'Note', 'type' => 'text', 'value' => 'Leave at door'],
            'ref'    => ['label' => 'Ref', 'type' => 'hidden', 'value' => 'partner-7'],
            'upload' => ['label' => 'Upload', 'type' => 'file', 'value' => [['file' => 'cartA/upload/x-photo.png', 'name' => 'photo.png', 'size' => 1]]],
        ];
        $order->updateMeta('custom_fields_data', $answers);

        $created = RenewalService::createRenewalOrders($subscription);

        $this->assertFalse(is_wp_error($created));
        $this->assertSame($answers, Order::query()->find($created[0]->id)->getMeta('custom_fields_data'));
    }

    public function test_process_due_subscriptions_ignores_non_ready_and_automatic_subscriptions(): void
    {
        for ($i = 0; $i < 25; $i++) {
            $this->makeSubscriptionSetup([
                'collection_method' => 'manual',
                'billing_interval'  => 'monthly',
                'next_billing_date' => gmdate('Y-m-d H:i:s', time() + (14 * DAY_IN_SECONDS)),
            ]);
        }

        ['order' => $automaticOrder] = $this->makeSubscriptionSetup([
            'collection_method' => 'automatic',
            'billing_interval'  => 'daily',
            'next_billing_date' => gmdate('Y-m-d H:i:s', time() - HOUR_IN_SECONDS),
        ]);

        ['order' => $dueOrder] = $this->makeSubscriptionSetup([
            'collection_method' => 'manual',
            'billing_interval'  => 'daily',
            'next_billing_date' => gmdate('Y-m-d H:i:s', time() - HOUR_IN_SECONDS),
        ]);

        $result = RenewalService::processDueSubscriptions(1);

        $this->assertSame(1, $result['processed']);
        $this->assertFalse($this->hasRenewalInvoice($automaticOrder->id));
        $this->assertTrue($this->hasRenewalInvoice($dueOrder->id));
    }

    public function test_process_due_subscriptions_skips_live_subscriptions_when_store_is_in_test_mode(): void
    {
        ['order' => $liveOrder] = $this->makeSubscriptionSetup([
            'collection_method' => 'manual',
            'billing_interval'  => 'daily',
            'next_billing_date' => gmdate('Y-m-d H:i:s', time() - HOUR_IN_SECONDS),
        ]);

        $this->setStoreOrderMode('test');

        $result = RenewalService::processDueSubscriptions(5);

        $this->assertSame(0, $result['processed']);
        $this->assertSame(0, $result['failed']);
        $this->assertFalse($this->hasRenewalInvoice($liveOrder->id));
    }

    public function test_create_renewal_orders_rejects_store_mode_mismatch(): void
    {
        ['subscription' => $subscription] = $this->makeSubscriptionSetup([
            'collection_method' => 'manual',
            'billing_interval'  => 'daily',
            'next_billing_date' => gmdate('Y-m-d H:i:s', time() - HOUR_IN_SECONDS),
        ]);

        $this->setStoreOrderMode('test');

        $created = RenewalService::createRenewalOrders($subscription);

        $this->assertTrue(is_wp_error($created));
        $this->assertSame('store_mode_mismatch', $created->get_error_code());
    }

    public function test_malformed_mode_guard_value_keeps_guard_enabled(): void
    {
        ['subscription' => $subscription] = $this->makeSubscriptionSetup([
            'collection_method' => 'manual',
            'billing_interval'  => 'daily',
            'next_billing_date' => gmdate('Y-m-d H:i:s', time() - HOUR_IN_SECONDS),
        ]);

        $this->setStoreOrderMode('test');
        // A value written past the request sanitizer (import, plugin,
        // direct update_option) must fail closed, not disable the guard.
        $this->setStoreSetting('subscription_mode_guard', 'true');

        $created = RenewalService::createRenewalOrders($subscription);

        $this->assertTrue(is_wp_error($created));
        $this->assertSame('store_mode_mismatch', $created->get_error_code());
    }

    public function test_disabled_mode_guard_lets_live_subscriptions_renew_in_test_mode(): void
    {
        ['order' => $liveOrder, 'subscription' => $subscription] = $this->makeSubscriptionSetup([
            'collection_method' => 'manual',
            'billing_interval'  => 'daily',
            'next_billing_date' => gmdate('Y-m-d H:i:s', time() - HOUR_IN_SECONDS),
        ]);

        $this->setStoreOrderMode('test');
        $this->setStoreSetting('subscription_mode_guard', 'no');

        $created = RenewalService::createRenewalOrders($subscription);
        $this->assertFalse(is_wp_error($created));
        $this->assertTrue($this->hasRenewalInvoice($liveOrder->id));
    }

    public function test_expire_canceled_subscriptions_expires_store_billed_once_paid_time_ends(): void
    {
        $fired = [];
        add_action('fluent_cart/subscription_expired_validity', function ($data) use (&$fired) {
            $fired[] = (int) $data['subscription']->id;
        });

        $pastDate = gmdate('Y-m-d H:i:s', time() - HOUR_IN_SECONDS);
        ['subscription' => $manual] = $this->makeSubscriptionSetup([
            'collection_method' => 'manual',
            'status'            => Status::SUBSCRIPTION_CANCELED,
            'next_billing_date' => $pastDate,
        ]);
        ['subscription' => $system] = $this->makeSubscriptionSetup([
            'collection_method' => 'system',
            'status'            => Status::SUBSCRIPTION_CANCELED,
            'next_billing_date' => $pastDate,
        ]);

        $result = RenewalService::expireCanceledSubscriptions(20);
        RenewalService::expireCanceledSubscriptions(20);

        $this->assertSame(2, $result['expired']);
        $this->assertSame([(int) $manual->id, (int) $system->id], $fired);

        foreach ([$manual, $system] as $subscription) {
            $fresh = Subscription::query()->find($subscription->id);
            $this->assertSame(Status::SUBSCRIPTION_CANCELED, $fresh->status);
            $this->assertNull($fresh->next_billing_date);
            $this->assertNotEmpty($fresh->getMeta('validity_expired_at'));
        }
    }

    public function test_expire_canceled_subscriptions_skips_rows_it_does_not_own(): void
    {
        $fired = 0;
        add_action('fluent_cart/subscription_expired_validity', function () use (&$fired) {
            $fired++;
        });

        $pastDate = gmdate('Y-m-d H:i:s', time() - HOUR_IN_SECONDS);
        $skipped = [
            // Paid time not over yet.
            $this->makeSubscriptionSetup([
                'collection_method' => 'manual',
                'status'            => Status::SUBSCRIPTION_CANCELED,
                'next_billing_date' => gmdate('Y-m-d H:i:s', time() + DAY_IN_SECONDS),
            ])['subscription'],
            // The upgraded-to subscription owns validity.
            $this->makeSubscriptionSetup([
                'collection_method' => 'manual',
                'status'            => Status::SUBSCRIPTION_CANCELED,
                'next_billing_date' => $pastDate,
                'config'            => ['upgraded_to_sub_id' => 999],
            ])['subscription'],
            // Gateway-billed: the automatic sweep owns it.
            $this->makeSubscriptionSetup([
                'collection_method' => 'automatic',
                'status'            => Status::SUBSCRIPTION_CANCELED,
                'next_billing_date' => $pastDate,
            ])['subscription'],
        ];

        $result = RenewalService::expireCanceledSubscriptions(20);

        $this->assertSame(0, $result['expired']);
        $this->assertSame(0, $fired);
        foreach ($skipped as $subscription) {
            $fresh = Subscription::query()->find($subscription->id);
            $this->assertNotNull($fresh->next_billing_date);
            $this->assertEmpty($fresh->getMeta('validity_expired_at'));
        }
    }

    public function test_expire_canceled_subscriptions_expires_again_after_admin_extends_the_date(): void
    {
        $fired = 0;
        add_action('fluent_cart/subscription_expired_validity', function () use (&$fired) {
            $fired++;
        });

        $subscription = $this->makeSubscriptionSetup([
            'collection_method' => 'manual',
            'status'            => Status::SUBSCRIPTION_CANCELED,
            'next_billing_date' => gmdate('Y-m-d H:i:s', time() - HOUR_IN_SECONDS),
        ])['subscription'];

        RenewalService::expireCanceledSubscriptions(20);

        $updated = SubscriptionService::updateSubscription(
            Subscription::query()->find($subscription->id),
            ['next_billing_date' => gmdate('Y-m-d H:i:s', time() + DAY_IN_SECONDS)]
        );
        $this->assertNotWPError($updated);

        Subscription::query()->where('id', $subscription->id)->update([
            'next_billing_date' => gmdate('Y-m-d H:i:s', time() - HOUR_IN_SECONDS),
        ]);

        $result = RenewalService::expireCanceledSubscriptions(20);

        $this->assertSame(1, $result['expired']);
        $this->assertSame(2, $fired);
        $this->assertNull(Subscription::query()->find($subscription->id)->next_billing_date);
    }

    public function test_expired_cancel_keeps_access_denied_after_the_date_is_cleared(): void
    {
        ['subscription' => $subscription, 'order' => $order] = $this->makeSubscriptionSetup([
            'collection_method' => 'manual',
            'status'            => Status::SUBSCRIPTION_CANCELED,
            'next_billing_date' => gmdate('Y-m-d H:i:s', time() - HOUR_IN_SECONDS),
        ]);
        // Paid today, so a date rebuilt from payments lands a month ahead.
        Order::query()->where('id', $order->id)->update(['payment_status' => Status::PAYMENT_PAID]);

        $this->assertFalse(Subscription::query()->find($subscription->id)->hasAccessValidity());

        $result = RenewalService::expireCanceledSubscriptions(20);

        $this->assertSame(1, $result['expired']);
        $fresh = Subscription::query()->find($subscription->id);
        $this->assertNull($fresh->next_billing_date);
        $this->assertFalse($fresh->hasAccessValidity());
    }

    public function test_sync_keeps_recorded_expiry_on_a_canceled_subscription(): void
    {
        $subscriptionId = $this->makeExpiredCanceledSubscription();

        SubscriptionService::syncSubscriptionStates(Subscription::query()->find($subscriptionId), []);

        $fresh = Subscription::query()->find($subscriptionId);
        $this->assertNull($fresh->next_billing_date);
        $this->assertNotEmpty($fresh->getMeta('validity_expired_at'));
        $this->assertFalse($fresh->hasAccessValidity());
    }

    public function test_sync_to_active_rebuilds_the_date_and_clears_recorded_expiry(): void
    {
        $subscriptionId = $this->makeExpiredCanceledSubscription();

        SubscriptionService::syncSubscriptionStates(Subscription::query()->find($subscriptionId), [
            'status' => Status::SUBSCRIPTION_ACTIVE,
        ]);

        $fresh = Subscription::query()->find($subscriptionId);
        $this->assertNotNull($fresh->next_billing_date);
        $this->assertEmpty($fresh->getMeta('validity_expired_at'));
    }

    public function test_recorded_expiry_gives_no_reactivation_trial_credit(): void
    {
        $subscriptionId = $this->makeExpiredCanceledSubscription();

        $fresh = Subscription::query()->find($subscriptionId);
        $this->assertFalse($fresh->hasReactivationTrialCredit());
        $this->assertSame(0, $fresh->getReactivationTrialDays());
    }

    public function test_expire_canceled_subscriptions_keeps_expiry_when_delivery_throws(): void
    {
        ['subscription' => $subscription] = $this->makeSubscriptionSetup([
            'collection_method' => 'manual',
            'status'            => Status::SUBSCRIPTION_CANCELED,
            'next_billing_date' => gmdate('Y-m-d H:i:s', time() - HOUR_IN_SECONDS),
        ]);

        $listener = function () {
            throw new \RuntimeException('listener down');
        };
        add_action('fluent_cart/subscription_expired_validity', $listener);

        try {
            $first = RenewalService::expireCanceledSubscriptions(20);

            $this->assertSame(0, $first['expired']);
            $this->assertCount(1, $first['errors']);
            $fresh = Subscription::query()->find($subscription->id);
            $this->assertNull($fresh->next_billing_date);
            $this->assertNotEmpty($fresh->getMeta('validity_expired_at'));
            $this->assertFalse($fresh->hasAccessValidity());

            $second = RenewalService::expireCanceledSubscriptions(20);

            $this->assertSame(0, $second['expired']);
            $this->assertCount(0, $second['errors']);
        } finally {
            remove_action('fluent_cart/subscription_expired_validity', $listener);
        }
    }

    public function test_expire_canceled_subscriptions_skips_other_store_mode(): void
    {
        ['subscription' => $subscription] = $this->makeSubscriptionSetup([
            'collection_method' => 'manual',
            'status'            => Status::SUBSCRIPTION_CANCELED,
            'next_billing_date' => gmdate('Y-m-d H:i:s', time() - HOUR_IN_SECONDS),
        ]);

        $this->setStoreOrderMode('test');

        $result = RenewalService::expireCanceledSubscriptions(20);

        $this->assertSame(0, $result['expired']);
        $this->assertNotNull(Subscription::query()->find($subscription->id)->next_billing_date);
    }

    // A reactivation checkout pays a new renewal order while the failed invoice still holds its retry.
    public function test_a_paid_renewal_voids_the_other_open_invoice_of_the_subscription(): void
    {
        ['subscription' => $subscription, 'order' => $parent] = $this->makeSubscriptionSetup([
            'collection_method' => 'system',
            'status'            => Status::SUBSCRIPTION_PAST_DUE,
        ]);
        $invoice = $this->makeOpenInvoiceWithQueuedRetry($subscription);

        $other = $this->orderFactory->create([
            'customer_id'    => $subscription->customer_id,
            'parent_id'      => $parent->id,
            'type'           => Status::ORDER_TYPE_RENEWAL,
            'payment_method' => 'stripe',
        ]);
        $this->markPaid($other, $subscription);
        RenewalService::handleRenewalPaid(['order' => Order::query()->find($other->id)]);

        $invoice = Order::query()->find($invoice->id);
        $this->assertSame(Status::ORDER_CANCELED, $invoice->status);
        $this->assertSame(Status::PAYMENT_FAILED, $invoice->payment_status);
        $this->assertSame((int) $other->id, (int) $invoice->getMeta('replaced_by_order_id'), 'its pay link no longer takes payment');
        $this->assertSame(Status::TRANSACTION_FAILED, OrderTransaction::query()->where('order_id', $invoice->id)->first()->status);
        $this->assertFalse(SystemChargeService::hasQueuedCharge($invoice), 'the retry no longer charges the card');
        $this->assertEmpty(Subscription::query()->find($subscription->id)->getMeta('system_charge_state', []));
        $this->assertSame(Status::PAYMENT_PAID, Order::query()->find($other->id)->payment_status);
    }

    // A bank debit already sent cannot be stopped; only its reconcile job records it if no webhook arrives.
    public function test_a_paid_renewal_leaves_a_settling_invoice_and_its_reconcile_job(): void
    {
        ['subscription' => $subscription, 'order' => $parent] = $this->makeSubscriptionSetup([
            'collection_method' => 'system',
            'status'            => Status::SUBSCRIPTION_PAST_DUE,
        ]);
        $invoice = $this->makeOpenInvoiceWithQueuedRetry($subscription);
        Order::query()->where('id', $invoice->id)->update(['payment_status' => Status::PAYMENT_SCHEDULED]);
        $subscription->updateMeta('system_charge_state', ['status' => 'processing', 'order_id' => $invoice->id, 'attempts' => 2, 'reconcile_checks' => 0]);
        as_schedule_single_action(time() + DAY_IN_SECONDS, SystemChargeService::RECONCILE_HOOK, [$invoice->id], SystemChargeService::SCHEDULER_GROUP);

        $other = $this->orderFactory->create([
            'customer_id'    => $subscription->customer_id,
            'parent_id'      => $parent->id,
            'type'           => Status::ORDER_TYPE_RENEWAL,
            'payment_method' => 'stripe',
        ]);
        $this->markPaid($other, $subscription);
        RenewalService::handleRenewalPaid(['order' => Order::query()->find($other->id)]);

        $this->assertSame(Status::PAYMENT_SCHEDULED, Order::query()->find($invoice->id)->payment_status);
        $this->assertNotFalse(as_next_scheduled_action(SystemChargeService::RECONCILE_HOOK, [$invoice->id], SystemChargeService::SCHEDULER_GROUP));
        $this->assertSame('processing', Subscription::query()->find($subscription->id)->getMeta('system_charge_state', [])['status'] ?? null);
    }

    // The paid renewal already covers the period, so a debit that then fails must not be retried.
    public function test_a_failed_debit_on_a_replaced_settling_invoice_is_voided_not_retried(): void
    {
        FakeSystemGateway::register();
        ['subscription' => $subscription, 'order' => $parent] = $this->makeSubscriptionSetup([
            'collection_method'      => 'system',
            'status'                 => Status::SUBSCRIPTION_PAST_DUE,
            'current_payment_method' => FakeSystemGateway::SLUG,
        ]);
        $invoice = $this->makeOpenInvoiceWithQueuedRetry($subscription);
        as_unschedule_all_actions(SystemChargeService::HOOK, [$invoice->id, 2], SystemChargeService::SCHEDULER_GROUP);
        Order::query()->where('id', $invoice->id)->update(['payment_status' => Status::PAYMENT_SCHEDULED]);
        $subscription->updateMeta('system_charge_state', ['status' => 'processing', 'order_id' => $invoice->id, 'attempts' => 2, 'reconcile_checks' => 0]);
        $this->queuedCharges[] = [$invoice->id, 3];

        $other = $this->orderFactory->create([
            'customer_id'    => $subscription->customer_id,
            'parent_id'      => $parent->id,
            'type'           => Status::ORDER_TYPE_RENEWAL,
            'payment_method' => 'stripe',
        ]);
        $this->markPaid($other, $subscription);
        RenewalService::handleRenewalPaid(['order' => Order::query()->find($other->id)]);

        $failures = 0;
        $countFailure = function () use (&$failures) {
            $failures++;
        };
        add_action('fluent_cart/subscriptions/system_charge_failed', $countFailure);
        (new SystemChargeService())->reconcileProcessingCharge($invoice->id);
        remove_action('fluent_cart/subscriptions/system_charge_failed', $countFailure);
        FakeSystemGateway::remove();

        $invoice = Order::query()->find($invoice->id);
        $this->assertSame(Status::ORDER_CANCELED, $invoice->status);
        $this->assertSame(Status::PAYMENT_FAILED, $invoice->payment_status);
        $this->assertFalse(as_next_scheduled_action(SystemChargeService::HOOK, [$invoice->id, 3], SystemChargeService::SCHEDULER_GROUP), 'no retry charges the paid period');
        $this->assertEmpty(Subscription::query()->find($subscription->id)->getMeta('system_charge_state', []));
        $this->assertSame(0, $failures, 'no charge-failed email for a replaced invoice');
    }

    // The invoice voided by the cancel bills the period the reactivation just paid.
    public function test_a_paid_reactivation_marks_the_invoice_voided_by_the_cancel(): void
    {
        ['subscription' => $subscription, 'order' => $parent] = $this->makeSubscriptionSetup([
            'collection_method' => 'system',
            'status'            => Status::SUBSCRIPTION_PAST_DUE,
        ]);
        $invoice = $this->makeOpenInvoiceWithQueuedRetry($subscription);
        SubscriptionService::voidPendingRenewals($subscription, 'Subscription canceled');
        Subscription::query()->where('id', $subscription->id)->update(['status' => Status::SUBSCRIPTION_CANCELED]);

        $reactivation = $this->orderFactory->create([
            'customer_id'    => $subscription->customer_id,
            'parent_id'      => $parent->id,
            'type'           => Status::ORDER_TYPE_RENEWAL,
            'payment_method' => 'stripe',
        ]);
        $this->markPaid($reactivation, $subscription);
        RenewalService::handleRenewalPaid(['order' => Order::query()->find($reactivation->id)]);

        $this->assertSame((int) $reactivation->id, (int) Order::query()->find($invoice->id)->getMeta('replaced_by_order_id'));
        $this->assertFalse(Order::query()->find($reactivation->id)->getMeta('replaced_by_order_id'));
    }

    // A processing marker left on an invoice the admin voided is not a settling debit.
    public function test_a_stale_settling_marker_does_not_keep_the_open_invoice(): void
    {
        ['subscription' => $subscription, 'order' => $parent] = $this->makeSubscriptionSetup([
            'collection_method' => 'system',
            'status'            => Status::SUBSCRIPTION_PAST_DUE,
        ]);
        $voided = $this->orderFactory->create([
            'customer_id'    => $subscription->customer_id,
            'parent_id'      => $parent->id,
            'type'           => Status::ORDER_TYPE_RENEWAL,
            'status'         => Status::ORDER_CANCELED,
            'payment_status' => Status::PAYMENT_FAILED,
            'payment_method' => 'stripe',
        ]);
        $invoice = $this->makeOpenInvoiceWithQueuedRetry($subscription);
        $subscription->updateMeta('system_charge_state', ['status' => 'processing', 'order_id' => $voided->id]);

        $other = $this->orderFactory->create([
            'customer_id'    => $subscription->customer_id,
            'parent_id'      => $parent->id,
            'type'           => Status::ORDER_TYPE_RENEWAL,
            'payment_method' => 'stripe',
        ]);
        $this->markPaid($other, $subscription);
        RenewalService::handleRenewalPaid(['order' => Order::query()->find($other->id)]);

        $invoice = Order::query()->find($invoice->id);
        $this->assertSame(Status::ORDER_CANCELED, $invoice->status);
        $this->assertFalse(SystemChargeService::hasQueuedCharge($invoice), 'the retry no longer charges the card');
        $this->assertSame((int) $other->id, (int) $invoice->getMeta('replaced_by_order_id'));
    }

    // Gateway confirmations sync the subscription before renewal_paid, so the final installment completes it first.
    public function test_a_paid_final_installment_voids_the_other_open_invoice(): void
    {
        ['subscription' => $subscription, 'order' => $parent] = $this->makeSubscriptionSetup([
            'collection_method' => 'manual',
            'status'            => Status::SUBSCRIPTION_PAST_DUE,
            'bill_times'        => 2,
        ]);
        $this->markPaid($parent, $subscription);
        $invoice = $this->orderFactory->create([
            'customer_id'    => $subscription->customer_id,
            'parent_id'      => $parent->id,
            'type'           => Status::ORDER_TYPE_RENEWAL,
            'payment_status' => Status::PAYMENT_PENDING,
            'payment_method' => 'mollie',
        ]);

        $reactivation = $this->orderFactory->create([
            'customer_id'    => $subscription->customer_id,
            'parent_id'      => $parent->id,
            'type'           => Status::ORDER_TYPE_RENEWAL,
            'payment_method' => 'mollie',
        ]);
        $this->markPaid($reactivation, $subscription);
        $subscription = SubscriptionService::syncSubscriptionStates(Subscription::query()->find($subscription->id), [
            'status' => Status::SUBSCRIPTION_ACTIVE,
        ]);
        $this->assertSame(Status::SUBSCRIPTION_COMPLETED, $subscription->status, 'fixture: final installment completes it');

        RenewalService::handleRenewalPaid(['order' => Order::query()->find($reactivation->id)]);

        $invoice = Order::query()->find($invoice->id);
        $this->assertSame(Status::ORDER_CANCELED, $invoice->status);
        $this->assertSame((int) $reactivation->id, (int) $invoice->getMeta('replaced_by_order_id'), 'its pay link no longer takes payment');
        $subscription = Subscription::query()->find($subscription->id);
        $this->assertSame(Status::SUBSCRIPTION_COMPLETED, $subscription->status);
        $this->assertNull($subscription->next_billing_date);
    }

    // The gateway confirmation converts the sub before renewal_paid fires.
    public function test_a_renewal_that_starts_a_gateway_subscription_voids_the_other_open_invoice(): void
    {
        ['subscription' => $subscription, 'order' => $parent] = $this->makeSubscriptionSetup([
            'collection_method' => 'manual',
            'status'            => Status::SUBSCRIPTION_PAST_DUE,
        ]);
        $invoice = $this->orderFactory->create([
            'customer_id'    => $subscription->customer_id,
            'parent_id'      => $parent->id,
            'type'           => Status::ORDER_TYPE_RENEWAL,
            'payment_status' => Status::PAYMENT_PENDING,
            'payment_method' => 'stripe',
        ]);

        $reactivation = $this->orderFactory->create([
            'customer_id'    => $subscription->customer_id,
            'parent_id'      => $parent->id,
            'type'           => Status::ORDER_TYPE_RENEWAL,
            'payment_method' => 'stripe',
        ]);
        $this->markPaid($reactivation, $subscription);
        $transaction = OrderTransaction::query()->where('order_id', $reactivation->id)->first();
        SubscriptionManagementMode::flagAutomaticConversion($transaction, 'manual');
        $this->assertTrue(SubscriptionManagementMode::completeAutomaticConversion($transaction, 'stripe', 'Stripe'), 'fixture: converted');
        $nextBillingDate = Subscription::query()->find($subscription->id)->next_billing_date;

        RenewalService::handleRenewalPaid(['order' => Order::query()->find($reactivation->id)]);

        $invoice = Order::query()->find($invoice->id);
        $this->assertSame(Status::ORDER_CANCELED, $invoice->status);
        $this->assertSame((int) $reactivation->id, (int) $invoice->getMeta('replaced_by_order_id'), 'its pay link no longer takes payment');
        $subscription = Subscription::query()->find($subscription->id);
        $this->assertSame('automatic', $subscription->collection_method);
        $this->assertSame($nextBillingDate, $subscription->next_billing_date, 'the gateway owns the date');
        $this->assertEmpty(Order::query()->find($reactivation->id)->getMeta('renewal_processed'));
    }

    // Pay Now, Charge Now and Charge Next Renewal Now all pay the open invoice itself.
    public function test_paying_the_open_invoice_itself_still_renews(): void
    {
        ['subscription' => $subscription] = $this->makeSubscriptionSetup([
            'collection_method' => 'system',
            'status'            => Status::SUBSCRIPTION_ACTIVE,
        ]);
        $invoice = $this->makeOpenInvoiceWithQueuedRetry($subscription);
        $dueDate = gmdate('Y-m-d H:i:s', time() + 5 * DAY_IN_SECONDS);
        $invoice->updateMeta('due_date', $dueDate);

        $this->markPaid($invoice, $subscription);
        RenewalService::handleRenewalPaid(['order' => Order::query()->find($invoice->id)]);

        $invoice = Order::query()->find($invoice->id);
        $this->assertSame(Status::PAYMENT_PAID, $invoice->payment_status);
        $this->assertSame(Status::ORDER_COMPLETED, $invoice->status);
        $this->assertEquals(1, $invoice->getMeta('renewal_processed'));
        $this->assertGreaterThan(strtotime($dueDate), strtotime(Subscription::query()->find($subscription->id)->next_billing_date));
    }

    public function test_a_due_zero_total_renewal_completes_once_and_advances_the_date(): void
    {
        ['subscription' => $subscription] = $this->makeSubscriptionSetup([
            'collection_method' => 'manual',
            'status'            => Status::SUBSCRIPTION_PAST_DUE,
        ]);
        $dueDate = gmdate('Y-m-d H:i:s', time() - DAY_IN_SECONDS);
        $invoice = $this->makeZeroTotalInvoice($subscription, $dueDate);
        ['subscription' => $notDueSubscription] = $this->makeSubscriptionSetup(['collection_method' => 'manual']);
        $notDue = $this->makeZeroTotalInvoice($notDueSubscription, gmdate('Y-m-d H:i:s', time() + 3 * DAY_IN_SECONDS));

        $renewed = 0;
        $countRenewed = function ($data) use (&$renewed, $invoice) {
            if ((int) $data['order']->id === (int) $invoice->id) {
                $renewed++;
            }
        };
        add_action('fluent_cart/subscription_renewed', $countRenewed);
        RenewalService::processNoChargeRenewals(100);
        RenewalService::processNoChargeRenewals(100);
        remove_action('fluent_cart/subscription_renewed', $countRenewed);

        $invoice = Order::query()->find($invoice->id);
        $this->assertSame(Status::PAYMENT_PAID, $invoice->payment_status);
        $this->assertSame(Status::ORDER_COMPLETED, $invoice->status);
        $transaction = OrderTransaction::query()->where('order_id', $invoice->id)->first();
        $this->assertSame(Status::TRANSACTION_SUCCEEDED, $transaction->status);
        $this->assertTrue($transaction->meta['no_charge_renewal']);
        $this->assertSame(1, $renewed, 'the renewal-paid lifecycle runs once');

        $subscription = Subscription::query()->find($subscription->id);
        $this->assertSame(Status::SUBSCRIPTION_ACTIVE, $subscription->status);
        $this->assertSame(
            gmdate('Y-m-d H:i:s', SubscriptionHelper::addBillingInterval($dueDate, 'monthly', SubscriptionHelper::getBillingSchedule($subscription))),
            $subscription->next_billing_date,
            'a late zero-total invoice keeps the due-date cadence'
        );
        $this->assertSame(1, (int) $subscription->bill_count);
        $this->assertSame(Status::PAYMENT_PENDING, Order::query()->find($notDue->id)->payment_status, 'not due yet');
    }

    public function test_a_zero_total_final_installment_completes_the_subscription(): void
    {
        ['subscription' => $subscription, 'order' => $parent] = $this->makeSubscriptionSetup([
            'collection_method' => 'manual',
            'status'            => Status::SUBSCRIPTION_ACTIVE,
            'bill_times'        => 2,
        ]);
        $this->markPaid($parent, $subscription);
        $invoice = $this->makeZeroTotalInvoice($subscription, gmdate('Y-m-d H:i:s', time() - HOUR_IN_SECONDS));

        $this->assertTrue(RenewalService::completeNoChargeRenewal($invoice));

        $subscription = Subscription::query()->find($subscription->id);
        $this->assertSame(Status::SUBSCRIPTION_COMPLETED, $subscription->status);
        $this->assertSame(2, (int) $subscription->bill_count);
    }

    public function test_a_zero_total_system_renewal_is_never_sent_to_the_gateway(): void
    {
        FakeSystemGateway::register();
        ['subscription' => $subscription] = $this->makeSubscriptionSetup([
            'collection_method'      => 'system',
            'status'                 => Status::SUBSCRIPTION_ACTIVE,
            'current_payment_method' => FakeSystemGateway::SLUG,
        ]);
        $invoice = $this->makeZeroTotalInvoice($subscription, gmdate('Y-m-d H:i:s', time() - 60), Status::PAYMENT_SCHEDULED);

        (new SystemChargeService())->executeCharge($invoice->id, 1);
        $chargeCalls = FakeSystemGateway::$chargeCalls;
        FakeSystemGateway::remove();

        $this->assertSame(0, $chargeCalls);
        $this->assertSame(Status::PAYMENT_PAID, Order::query()->find($invoice->id)->payment_status);
        $this->assertGreaterThan(time(), strtotime(Subscription::query()->find($subscription->id)->next_billing_date));
    }

    public function test_a_no_charge_renewal_cut_off_before_the_claim_is_finished_on_the_next_run(): void
    {
        ['subscription' => $subscription] = $this->makeSubscriptionSetup(['collection_method' => 'manual']);
        $invoice = $this->makeZeroTotalInvoice($subscription, gmdate('Y-m-d H:i:s', time() - HOUR_IN_SECONDS));
        OrderTransaction::query()->where('order_id', $invoice->id)->update([
            'status' => Status::TRANSACTION_SUCCEEDED,
            'meta'   => json_encode(['no_charge_renewal' => true]),
        ]);

        $this->assertTrue(RenewalService::completeNoChargeRenewal($invoice));
        $this->assertSame(Status::PAYMENT_PAID, Order::query()->find($invoice->id)->payment_status);
    }

    public function test_a_zero_total_invoice_does_not_revive_an_expired_subscription(): void
    {
        ['subscription' => $subscription] = $this->makeSubscriptionSetup([
            'collection_method' => 'manual',
            'status'            => Status::SUBSCRIPTION_EXPIRED,
        ]);
        $invoice = $this->makeZeroTotalInvoice($subscription, gmdate('Y-m-d H:i:s', time() - DAY_IN_SECONDS));

        $this->assertFalse(RenewalService::completeNoChargeRenewal($invoice));
        $this->assertSame(Status::PAYMENT_PENDING, Order::query()->find($invoice->id)->payment_status);
        $this->assertSame(Status::SUBSCRIPTION_EXPIRED, Subscription::query()->find($subscription->id)->status);
    }

    public function test_the_overdue_sweep_never_marks_a_zero_total_invoice_past_due(): void
    {
        ['subscription' => $subscription] = $this->makeSubscriptionSetup([
            'collection_method' => 'manual',
            'status'            => Status::SUBSCRIPTION_ACTIVE,
        ]);
        $this->makeZeroTotalInvoice($subscription, gmdate('Y-m-d H:i:s', time() - DAY_IN_SECONDS));

        $results = RenewalService::processOverdueRenewals(20);

        $this->assertSame(0, $results['past_due']);
        $this->assertSame(Status::SUBSCRIPTION_ACTIVE, Subscription::query()->find($subscription->id)->status);
    }

    private function makeZeroTotalInvoice(Subscription $subscription, string $dueDate, string $paymentStatus = Status::PAYMENT_PENDING): Order
    {
        $invoice = $this->orderFactory->create([
            'customer_id'    => $subscription->customer_id,
            'parent_id'      => $subscription->parent_order_id,
            'type'           => Status::ORDER_TYPE_RENEWAL,
            'status'         => Status::ORDER_ON_HOLD,
            'payment_status' => $paymentStatus,
            'payment_method' => $subscription->current_payment_method,
            'total_amount'   => 0,
            'total_paid'     => 0,
        ]);
        OrderTransaction::query()->create([
            'order_id'         => $invoice->id,
            'subscription_id'  => $subscription->id,
            'order_type'       => Status::ORDER_TYPE_RENEWAL,
            'transaction_type' => Status::TRANSACTION_TYPE_CHARGE,
            'payment_method'   => $subscription->current_payment_method,
            'status'           => Status::TRANSACTION_PENDING,
            'total'            => 0,
            'uuid'             => wp_generate_uuid4(),
        ]);
        $invoice->updateMeta('due_date', $dueDate);

        return Order::query()->find($invoice->id);
    }

    private function markPaid(Order $order, Subscription $subscription): void
    {
        Order::query()->where('id', $order->id)->update(['status' => Status::ORDER_COMPLETED, 'payment_status' => Status::PAYMENT_PAID]);
        OrderTransaction::query()->updateOrCreate(['order_id' => $order->id], [
            'order_type'       => Status::ORDER_TYPE_RENEWAL,
            'subscription_id'  => $subscription->id,
            'transaction_type' => Status::TRANSACTION_TYPE_CHARGE,
            'payment_method'   => 'stripe',
            'status'           => Status::TRANSACTION_SUCCEEDED,
            'total'            => 2621,
            'uuid'             => wp_generate_uuid4(),
        ]);
    }

    private function makeOpenInvoiceWithQueuedRetry(Subscription $subscription): Order
    {
        $invoice = $this->orderFactory->create([
            'customer_id'    => $subscription->customer_id,
            'parent_id'      => $subscription->parent_order_id,
            'type'           => Status::ORDER_TYPE_RENEWAL,
            'payment_status' => Status::PAYMENT_PENDING,
            'payment_method' => 'stripe',
            'total_amount'   => 2621,
        ]);
        OrderTransaction::query()->create([
            'order_id'       => $invoice->id,
            'order_type'     => Status::ORDER_TYPE_RENEWAL,
            'payment_method' => 'stripe',
            'status'         => Status::TRANSACTION_PENDING,
            'total'          => 2621,
            'uuid'           => wp_generate_uuid4(),
        ]);

        $subscription->updateMeta('system_charge_state', ['order_id' => $invoice->id, 'attempts' => 2, 'max_attempts' => 4]);
        $args = [$invoice->id, 2];
        as_schedule_single_action(time() + DAY_IN_SECONDS, SystemChargeService::HOOK, $args, SystemChargeService::SCHEDULER_GROUP);
        $this->queuedCharges[] = $args;

        $invoice = Order::query()->find($invoice->id);
        $this->assertTrue(SystemChargeService::hasQueuedCharge($invoice), 'fixture: retry queued');

        return $invoice;
    }

    private function makeSubscriptionSetup(array $subscriptionOverrides = []): array
    {
        $customer = $this->customerFactory->create();
        $product = $this->productFactory
            ->withVariantAttributes(['payment_type' => Status::ORDER_TYPE_SUBSCRIPTION])
            ->create();
        $variant = $product->variants->first();
        $order = $this->orderFactory->withAddresses()->create([
            'customer_id' => $customer->id,
            'type'        => Status::ORDER_TYPE_SUBSCRIPTION,
        ]);

        $this->itemFactory->create($order->id, [
            'post_id'      => $product->ID,
            'object_id'    => $variant->id,
            'payment_type' => Status::ORDER_TYPE_SUBSCRIPTION,
        ]);

        $subscription = $this->subscriptionFactory->create(array_merge([
            'customer_id'     => $customer->id,
            'parent_order_id' => $order->id,
            'product_id'      => $product->ID,
            'variation_id'    => $variant->id,
        ], $subscriptionOverrides));

        return compact('customer', 'product', 'variant', 'order', 'subscription');
    }

    // Paid today, so a date rebuilt from payments would land a month ahead.
    private function makeExpiredCanceledSubscription(): int
    {
        ['subscription' => $subscription, 'order' => $order] = $this->makeSubscriptionSetup([
            'collection_method' => 'manual',
            'status'            => Status::SUBSCRIPTION_CANCELED,
            'next_billing_date' => gmdate('Y-m-d H:i:s', time() - HOUR_IN_SECONDS),
        ]);
        Order::query()->where('id', $order->id)->update(['payment_status' => Status::PAYMENT_PAID]);

        $this->assertSame(1, RenewalService::expireCanceledSubscriptions(20)['expired']);

        return (int) $subscription->id;
    }

    private function hasRenewalInvoice(int $parentOrderId): bool
    {
        return Order::query()
            ->where('parent_id', $parentOrderId)
            ->where('type', Status::ORDER_TYPE_RENEWAL)
            ->exists();
    }
}
