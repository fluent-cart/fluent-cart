<?php

namespace FluentCart\App\Modules\Subscriptions\Services;

use FluentCart\App\App;
use FluentCart\App\Helpers\CartHelper;
use FluentCart\App\Helpers\Status;
use FluentCart\App\Models\Order;
use FluentCart\App\Models\OrderTransaction;
use FluentCart\App\Models\Subscription;
use FluentCart\Framework\Support\Arr;

/**
 * Store-level choice of WHO manages subscription renewals: gateway_managed
 * (default, pre-feature behavior) vs store_managed (manual invoicing, no
 * vendor subscriptions). Stamped into a subscription at checkout, so changing
 * the setting later never mutates existing subscriptions.
 */
class SubscriptionManagementMode
{
    const SETTING_KEY = 'subscription_management_mode';
    const GATEWAY_MANAGED = 'gateway_managed';
    const STORE_MANAGED = 'store_managed';

    /** Store setting: auto-charge renewal invoices under store-managed mode (collection_method `system`)? */
    const SYSTEM_CHARGE_KEY = 'subscription_system_charge';

    /** Store setting: under gateway-managed mode, also admit gateways without native subscription support? */
    const MANUAL_FALLBACK_KEY = 'subscription_manual_fallback';

    /** Config key stamped at checkout — the durable per-subscription record of the mode it was born under. */
    const CONFIG_KEY = 'management_mode';

    /** Transaction meta: this renewal payment saves the method and converts manual → system. */
    const CONVERT_TO_SYSTEM_META = 'convert_to_system';

    /** Transaction meta: this payment starts a gateway subscription; holds the collection method it replaces. */
    const CONVERT_TO_AUTOMATIC_META = 'convert_to_automatic';

    /** Transaction meta: this payment started a gateway subscription; holds the collection method it replaced. */
    const CONVERTED_TO_AUTOMATIC_META = 'converted_to_automatic_from';

    /** Transaction meta: this one-time payment moves an automatic sub to store billing. */
    const CONVERT_TO_STORE_META = 'convert_to_store';

    /** Subscription meta: gateway subscription ids replaced by store billing. */
    const REPLACED_VENDOR_IDS_META = 'replaced_vendor_subscription_ids';

    public static function getMode(): string
    {
        $mode = App::storeSettings()->get(self::SETTING_KEY, self::GATEWAY_MANAGED);

        $mode = apply_filters('fluent_cart/subscription/management_mode', $mode);

        // Whitelist — any unexpected stored/filtered value reads as the safe default.
        return $mode === self::STORE_MANAGED ? self::STORE_MANAGED : self::GATEWAY_MANAGED;
    }

    public static function isStoreManaged(): bool
    {
        return self::getMode() === self::STORE_MANAGED;
    }

    public static function isSystemChargeEnabled(): bool
    {
        if (!self::isStoreManaged()) {
            return false;
        }

        $enabled = App::storeSettings()->get(self::SYSTEM_CHARGE_KEY, 'no') === 'yes';

        return (bool) apply_filters('fluent_cart/subscriptions/system_collection_enabled', $enabled);
    }

    public static function isManualFallbackEnabled(): bool
    {
        if (self::isStoreManaged()) {
            return false;
        }

        return App::storeSettings()->get(self::MANUAL_FALLBACK_KEY, 'no') === 'yes';
    }

    public static function resolveCollectionMethodFor($gateway): string
    {
        if (self::isSystemChargeEnabled() && $gateway && $gateway->has('system_subscription')) {
            return 'system';
        }

        return 'manual';
    }

    /**
     * `system` may only be stored on a gateway that can actually charge it — guards
     * the `fluent_cart/subscription_collection_method_{gateway}` filter's return value.
     */
    public static function sanitizeCollectionMethod($method, $gateway): string
    {
        if (!in_array($method, ['automatic', 'manual', 'system'], true)) {
            return 'manual';
        }

        if ($method === 'system' && !($gateway && $gateway->has('system_subscription'))) {
            return 'manual';
        }

        return $method;
    }

    public static function rememberReplacedVendorId(Subscription $subscription, string $vendorSubscriptionId): void
    {
        if (!$vendorSubscriptionId || self::isReplacedVendorId($subscription, $vendorSubscriptionId)) {
            return;
        }

        $ids = $subscription->getMeta(self::REPLACED_VENDOR_IDS_META, []);
        $ids = is_array($ids) ? $ids : [];
        $ids[] = $vendorSubscriptionId;
        $subscription->updateMeta(self::REPLACED_VENDOR_IDS_META, $ids);
    }

    // The old gateway subscription still names this row (PayPal custom_id) after the
    // vendor id is cleared; its late webhooks must not adopt the store-billed row.
    public static function isReplacedVendorId(Subscription $subscription, string $vendorSubscriptionId): bool
    {
        $ids = $subscription->getMeta(self::REPLACED_VENDOR_IDS_META, []);

        return $vendorSubscriptionId !== '' && is_array($ids) && in_array($vendorSubscriptionId, $ids, true);
    }

    public static function isSubscriptionStoreManaged($subscription): bool
    {
        if (!$subscription) {
            return false;
        }

        $config = $subscription->config;

        return is_array($config) && Arr::get($config, self::CONFIG_KEY) === self::STORE_MANAGED;
    }

    /**
     * A renewal/reactivation cart resolves via the existing subscription's
     * collection_method; only a new subscription cart reads the store setting.
     */
    public static function currentCheckoutIsSystem($gateway): bool
    {
        $cart = CartHelper::getCart();
        if (!$cart || !$cart->hasSubscription()) {
            return false;
        }

        $subscription = self::resolveRenewalSubscription($cart)
            ?: self::resolveReactivationSubscription($cart);

        if ($subscription) {
            return $subscription->collection_method === 'system';
        }

        return self::isSystemChargeEnabled() && $gateway && $gateway->has('system_subscription');
    }

    /**
     * A manual sub may become `system` when its renewal invoice is paid through a
     * gateway that can charge a saved method, while auto-charge is on.
     */
    public static function canConvertToSystem($subscription, $gateway): bool
    {
        if (!$subscription) {
            return false;
        }

        // An automatic sub reaches a one-time renewal payment only as a store-managed
        // reactivation, which may follow a cancel.
        if ($subscription->collection_method === 'automatic') {
            if (!self::isStoreManaged() || $subscription->status === Status::SUBSCRIPTION_COMPLETED) {
                return false;
            }
        } elseif ($subscription->collection_method !== 'manual'
            || in_array($subscription->status, [Status::SUBSCRIPTION_COMPLETED, Status::SUBSCRIPTION_CANCELED], true)
        ) {
            return false;
        }

        return self::isSystemChargeEnabled() && $gateway && $gateway->has('system_subscription');
    }

    public static function currentCheckoutCanConvertToSystem($gateway): bool
    {
        $cart = CartHelper::getCart();

        return self::canConvertToSystem(
            self::resolveRenewalSubscription($cart) ?: self::resolveReactivationSubscription($cart),
            $gateway
        );
    }

    /**
     * Decided once at payment start and stored on the transaction, so confirmation
     * never re-reads settings that may have changed meanwhile. Cleared otherwise:
     * a retried payment reuses the same transaction.
     *
     * @param \FluentCart\App\Services\Payments\PaymentInstance $paymentInstance
     * @param \FluentCart\App\Modules\PaymentMethods\Core\AbstractPaymentGateway $gateway
     * @return bool true when the payment must save the method for conversion
     */
    public static function flagSystemConversion($paymentInstance, $gateway): bool
    {
        $transaction = $paymentInstance->transaction;
        $order = $paymentInstance->order;

        $convert = $order
            && $order->type === Status::ORDER_TYPE_RENEWAL
            && (int) $transaction->total > 0
            && self::canConvertToSystem($paymentInstance->subscription, $gateway);

        $meta = is_array($transaction->meta) ? $transaction->meta : [];
        $flagged = Arr::get($meta, self::CONVERT_TO_SYSTEM_META) === 'yes';

        if ($convert !== $flagged) {
            if ($convert) {
                $meta[self::CONVERT_TO_SYSTEM_META] = 'yes';
            } else {
                unset($meta[self::CONVERT_TO_SYSTEM_META]);
            }
            $transaction->meta = $meta;
            $transaction->save();
        }

        return $convert;
    }

    public static function transactionConvertsToSystem($transaction): bool
    {
        return $transaction && Arr::get((array) $transaction->meta, self::CONVERT_TO_SYSTEM_META) === 'yes';
    }

    /**
     * Set at payment start for every gateway, cleared otherwise: a retried payment
     * reuses the transaction.
     *
     * @param \FluentCart\App\Services\Payments\PaymentInstance $paymentInstance
     */
    public static function flagStoreConversion($paymentInstance): void
    {
        $transaction = $paymentInstance->transaction;
        $subscription = $paymentInstance->subscription;
        $order = $paymentInstance->order;

        if (!$transaction) {
            return;
        }

        $convert = $subscription
            && $subscription->collection_method === 'automatic'
            && $order
            && $order->type === Status::ORDER_TYPE_RENEWAL
            && self::isStoreManaged();

        $meta = is_array($transaction->meta) ? $transaction->meta : [];

        if ($convert === (Arr::get($meta, self::CONVERT_TO_STORE_META) === 'yes')) {
            return;
        }

        if ($convert) {
            $meta[self::CONVERT_TO_STORE_META] = 'yes';
        } else {
            unset($meta[self::CONVERT_TO_STORE_META]);
        }

        $transaction->meta = $meta;
        $transaction->save();
    }

    public static function transactionConvertsToStore($transaction): bool
    {
        return $transaction && Arr::get((array) $transaction->meta, self::CONVERT_TO_STORE_META) === 'yes';
    }

    /**
     * automatic → manual once a flagged payment is paid. Must run before the renewal is
     * booked: handleRenewalPaid() only advances manual/system subs. Clearing the vendor
     * id stops the old gateway subscription's webhooks from matching this sub, and lets
     * Pro's reactivation handler cancel it. A saved card then promotes it to system.
     *
     * @param \FluentCart\App\Models\OrderTransaction $transaction
     * @param Subscription|null $subscription updated in memory when given
     */
    public static function completeStoreConversion($transaction, $subscription = null): bool
    {
        if (!self::transactionConvertsToStore($transaction)) {
            return false;
        }

        if (!$subscription) {
            $subscription = Subscription::query()->find($transaction->subscription_id);
        }

        if (!$subscription || $subscription->collection_method !== 'automatic') {
            return false;
        }

        $oldVendorId = (string) $subscription->vendor_subscription_id;
        $config = is_array($subscription->config) ? $subscription->config : [];
        $config[self::CONFIG_KEY] = self::STORE_MANAGED;

        $changes = [
            'collection_method'      => 'manual',
            'vendor_subscription_id' => null,
        ];

        // Before the id is cleared, so a crash cannot leave late PayPal webhooks unguarded.
        // Whatever beats the update below has already replaced or cancelled this id.
        self::rememberReplacedVendorId($subscription, $oldVendorId);

        // Return URL and webhook may confirm at once; only one converts. Same config
        // encoding as Subscription::setConfigAttribute(); the builder skips the mutator.
        $converted = (bool) Subscription::query()
            ->where('id', $subscription->id)
            ->where('collection_method', 'automatic')
            ->update($changes + [
                'config' => json_encode($config, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
            ]);

        if (!$converted) {
            $fresh = Subscription::query()->find($subscription->id);
            if ($fresh) {
                $subscription->setRawAttributes($fresh->getAttributes(), true);
            }
            return false;
        }

        $subscription->fill($changes);
        $subscription->setAttribute('config', $config);
        $subscription->syncOriginalAttributes(array_merge(array_keys($changes), ['config']));

        $subscription->addLog(
            'Converted to store billing',
            sprintf('Reactivation paid as a one-time charge. FluentCart now bills the renewals; gateway subscription %s is replaced.', $oldVendorId ?: '-'),
            'info'
        );

        return true;
    }

    /**
     * Set when a manual/system sub starts a gateway subscription, cleared otherwise:
     * a retried payment reuses the transaction.
     *
     * @param string $fromMethod the collection method being replaced, '' to clear
     */
    public static function flagAutomaticConversion($transaction, string $fromMethod): void
    {
        $meta = is_array($transaction->meta) ? $transaction->meta : [];

        if ((string) Arr::get($meta, self::CONVERT_TO_AUTOMATIC_META, '') === $fromMethod) {
            return;
        }

        if ($fromMethod) {
            $meta[self::CONVERT_TO_AUTOMATIC_META] = $fromMethod;
        } else {
            unset($meta[self::CONVERT_TO_AUTOMATIC_META]);
        }

        $transaction->meta = $meta;
        $transaction->save();
    }

    public static function transactionConvertsToAutomatic($transaction): bool
    {
        return $transaction && in_array(Arr::get((array) $transaction->meta, self::CONVERT_TO_AUTOMATIC_META), ['manual', 'system'], true);
    }

    public static function orderConvertedToAutomatic(Order $order): bool
    {
        $transactions = OrderTransaction::query()
            ->where('order_id', $order->id)
            ->where('status', Status::TRANSACTION_SUCCEEDED)
            ->get();

        foreach ($transactions as $transaction) {
            if (in_array(Arr::get((array) $transaction->meta, self::CONVERTED_TO_AUTOMATIC_META), ['manual', 'system'], true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Called by every confirmation entry once the gateway subscription is live; a
     * no-op on an unflagged transaction. Until then the sub stays store-billed, so a
     * declined or abandoned payment keeps its renewal charges.
     *
     * @param \FluentCart\App\Models\OrderTransaction $transaction
     * @param Subscription|null $subscription updated in memory when given
     */
    public static function completeAutomaticConversion($transaction, string $gateway, string $gatewayTitle, $subscription = null): bool
    {
        if (!self::transactionConvertsToAutomatic($transaction)) {
            return false;
        }

        $fromMethod = Arr::get((array) $transaction->meta, self::CONVERT_TO_AUTOMATIC_META);

        if (!$subscription) {
            $subscription = Subscription::query()->find($transaction->subscription_id);
        }

        if (!$subscription || !in_array($subscription->collection_method, ['manual', 'system'], true)) {
            return false;
        }

        // Saved before the sub flips: a racer that reads the sub as automatic and fires
        // renewal_paid must find it in RenewalService::handleRenewalPaid().
        $meta = (array) $transaction->meta;
        $meta[self::CONVERTED_TO_AUTOMATIC_META] = $fromMethod;
        $transaction->meta = $meta;
        $transaction->save();

        // Conditional update: the return URL and the webhook may confirm at once; only one logs.
        $converted = (bool) Subscription::query()
            ->where('id', $subscription->id)
            ->whereIn('collection_method', ['manual', 'system'])
            ->update(['collection_method' => 'automatic', 'current_payment_method' => $gateway]);

        $subscription->collection_method = 'automatic';
        $subscription->current_payment_method = $gateway;

        if ($converted) {
            $subscription->addLog(
                'Converted to automatic billing',
                sprintf('Subscription converted from %s to automatic billing via %s', $fromMethod, $gatewayTitle),
                'info'
            );

            do_action('fluent_cart/subscription_converted_to_automatic', [
                'subscription'   => $subscription,
                'payment_method' => $gateway,
            ]);
        }

        // Cleared last: a crash before the flip leaves the flag, so a retry converts.
        unset($meta[self::CONVERT_TO_AUTOMATIC_META]);
        $transaction->meta = $meta;
        $transaction->save();

        return $converted;
    }

    /**
     * Mirrors AbstractPaymentGateway::shouldChargeSubscriptionAsOneTime() so the
     * client payment UI matches what makePaymentFromPaymentInstance will do.
     */
    public static function currentCheckoutChargesOneTime(): bool
    {
        $cart = CartHelper::getCart();

        $subscription = self::resolveRenewalSubscription($cart)
            ?: self::resolveReactivationSubscription($cart);

        if (self::isStoreManaged()) {
            return true;
        }

        return $subscription
            && in_array($subscription->collection_method, ['manual', 'system'], true)
            && self::isSubscriptionStoreManaged($subscription);
    }

    public static function resolveRenewalSubscription($cart)
    {
        if (!$cart || !$cart->order_id || !Arr::get((array) $cart->checkout_data, 'renewal_order')) {
            return null;
        }

        $order = Order::query()->find($cart->order_id);
        if (!$order || !$order->parent_id) {
            return null;
        }

        return Subscription::query()->where('parent_order_id', $order->parent_id)->first();
    }

    /** Reads `renew_data.subscription_hash`, set by fluent-cart-pro's instant-cart builder. */
    public static function resolveReactivationSubscription($cart)
    {
        if (!$cart) {
            return null;
        }

        $hash = Arr::get((array) $cart->checkout_data, 'renew_data.subscription_hash');
        if (!$hash) {
            return null;
        }

        return Subscription::query()->where('uuid', $hash)->first();
    }
}
