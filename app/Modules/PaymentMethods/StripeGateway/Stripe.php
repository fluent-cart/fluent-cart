<?php

namespace FluentCart\App\Modules\PaymentMethods\StripeGateway;

use FluentCart\Api\CurrencySettings;
use FluentCart\Api\Orders;
use FluentCart\Api\StoreSettings;
use FluentCart\App\Helpers\CartCheckoutHelper;
use FluentCart\App\Helpers\CartHelper;
use FluentCart\App\Helpers\Helper;
use FluentCart\App\Helpers\Status;
use FluentCart\App\Hooks\Cart\WebCheckoutHandler;
use FluentCart\App\Models\OrderTransaction;
use FluentCart\App\Models\Subscription;
use FluentCart\App\Modules\Subscriptions\Services\SubscriptionManagementMode;
use FluentCart\App\Modules\PaymentMethods\Core\AbstractPaymentGateway;
use FluentCart\App\Modules\PaymentMethods\Core\BaseGatewaySettings;
use FluentCart\App\Modules\PaymentMethods\StripeGateway\API\API;
use FluentCart\App\Modules\PaymentMethods\StripeGateway\Connect\ConnectConfig;
use FluentCart\App\Modules\PaymentMethods\StripeGateway\Webhook\IPN;
use FluentCart\App\Modules\PaymentMethods\StripeGateway\Webhook\Webhook;
use FluentCart\App\Services\CustomPayment\PaymentIntent;
use FluentCart\App\Services\Money;
use FluentCart\App\Services\Payments\PaymentHelper;
use FluentCart\App\Services\Payments\PaymentInstance;
use FluentCart\App\Vite;
use FluentCart\Framework\Support\Arr;

class Stripe extends AbstractPaymentGateway
{

    private $methodSlug = 'stripe';

    public array $supportedFeatures = ['payment', 'refund', 'webhook', 'custom_payment', 'multi_currency', 'dispute_handler', 'subscriptions', 'zero_recurring', 'system_subscription', 'manual_subscription', 'verify_vendor_ids'];

    public BaseGatewaySettings $settings;

    public function __construct()
    {
        parent::__construct(
            new StripeSettingsBase(),
            new StripeSubscriptions()
        );

        add_action('fluent_cart_action_stripe_connect', function ($data) {
            ConnectConfig::handleConnect($data);
        });

    }

    public function boot()
    {
        (new IPN)->init();
        (new Confirmations)->init();
        add_filter('fluent_cart/payment_methods/stripe_pub_key', [$this, 'getPublicKey'], 10);
        add_filter('fluent_cart/checkout/validate_payment_method_switch', [$this, 'releaseIntentOnMethodSwitch'], 10, 2);
    }

    /**
     * A switch away from Stripe on a reused order cancels the old PaymentIntent first, so it
     * cannot settle against a row the stripe webhook no longer matches. An intent that may
     * still take money blocks the switch.
     */
    public function releaseIntentOnMethodSwitch($validation, $args)
    {
        $order = Arr::get($args, 'order');
        if (is_wp_error($validation) || !$order || Arr::get($args, 'payment_method') === 'stripe') {
            return $validation;
        }

        $transaction = OrderTransaction::query()->where('order_id', $order->id)->first();
        if (!$transaction || !in_array($transaction->payment_method, StripeHelper::PAYMENT_METHODS, true)) {
            return $validation;
        }

        $intentId = (string) $transaction->vendor_charge_id;
        if (strpos($intentId, 'pi_') !== 0) {
            return $validation;
        }

        $mode = $transaction->payment_mode ?: 'current';
        $intent = (new API())->getStripeObject('payment_intents/' . $intentId, [], $mode);
        $status = is_wp_error($intent) ? '' : (string) Arr::get($intent, 'status');

        $releaseNote = '';

        // The store removed the key (often moving buyers off Stripe): blocking would strand the order,
        // so release it and tell the admin the intent may still be paid.
        if (is_wp_error($intent) && $intent->get_error_code() === 'stripe_missing_api_key') {
            $status = 'canceled';
            $releaseNote = sprintf(
                /* translators: %1$s: payment mode (test or live), %2$s: Stripe PaymentIntent ID */
                __('Customer switched payment method. The Stripe secret key for %1$s mode is missing, so the earlier card payment %2$s was not cancelled in Stripe. If it gets paid, refund it in your Stripe dashboard.', 'fluent-cart'),
                $transaction->payment_mode ?: $this->settings->getMode(),
                $intentId
            );
        }

        // The connected account does not have the intent (Stripe account changed): nothing here can
        // verify or cancel it, and blocking would leave the order unpayable.
        if (is_wp_error($intent) && Arr::get((array) $intent->get_error_data(), 'error.code') === 'resource_missing') {
            $status = 'canceled';
            $releaseNote = sprintf(
                /* translators: %1$s: Stripe PaymentIntent ID */
                __('Customer switched payment method. The connected Stripe account does not have the earlier card payment %1$s, so it was not cancelled. If it gets paid in your previous Stripe account, refund it there.', 'fluent-cart'),
                $intentId
            );
        }

        if (in_array($status, ['requires_payment_method', 'requires_confirmation', 'requires_action'], true)) {
            $intent = (new API())->createStripeObject('payment_intents/' . $intentId . '/cancel', [], $mode);
            $status = is_wp_error($intent) ? '' : (string) Arr::get($intent, 'status');
        }

        if ($status === 'canceled') {
            $meta = $transaction->meta ?: [];
            $meta['previous_vendor_charge_id'] = $intentId;
            $transaction->meta = $meta;
            $transaction->vendor_charge_id = '';
            $transaction->save();

            if ($releaseNote) {
                $logTitle = 'Stripe payment intent released without cancel on method switch';
                fluent_cart_warning_log($logTitle, $releaseNote, [
                    'module_name' => 'order',
                    'module_id'   => $order->id,
                    'log_type'    => 'api'
                ]);

                $subscriptions = Subscription::query()
                    ->where('parent_order_id', $order->id)
                    ->orWhere('id', (int) $transaction->subscription_id)
                    ->get();
                foreach ($subscriptions as $subscription) {
                    $subscription->addLog($logTitle, $releaseNote, 'warning');
                }
            }

            return $validation;
        }

        if (in_array($status, ['processing', 'requires_capture', 'succeeded'], true)) {
            return new \WP_Error(
                'stripe_payment_in_flight',
                __('Your previous payment attempt is still being processed. Please wait a moment before trying again — do not resubmit.', 'fluent-cart')
            );
        }

        fluent_cart_warning_log(
            'Stripe payment intent not released on method switch',
            (is_wp_error($intent) ? $intent->get_error_message() : 'Unexpected status ' . $status) . ' (' . $intentId . ')',
            [
                'module_name' => 'order',
                'module_id'   => $order->id,
                'log_type'    => 'api'
            ]
        );

        return new \WP_Error(
            'stripe_payment_intent_cancel_failed',
            __('We could not update your previous payment attempt. Please wait a moment and try again.', 'fluent-cart')
        );
    }

    public function meta(): array
    {
        return [
            'title'              => __('Card', 'fluent-cart'),
            'route'              => 'stripe',
            'slug'               => 'stripe',
            'label'              => 'Stripe',
            'admin_title'        => 'Stripe',
            'description'        => __("Stripe's payments platform lets you accept credit cards, debit cards, and popular payment methods around the world all with a single integration.", "fluent-cart"),
            'logo'               => Vite::getAssetUrl('images/payment-methods/card.svg'),
            'admin_logo'         => Vite::getAssetUrl('images/payment-methods/stripe.svg'),
            'icon'               => Vite::getAssetUrl('images/payment-methods/stripe-icon.svg'),
            'status'             => $this->settings->get('is_active') === 'yes',
            'brand_color'        => '#635bff',
            'upcoming'           => false,
            'supported_features' => $this->supportedFeatures
        ];
    }

    public function makePaymentFromPaymentInstance(PaymentInstance $paymentInstance)
    {
        $order = $paymentInstance->order;

        $storeName = (new StoreSettings())->get('store_name');

        $transactionCurrency = $paymentInstance->transaction->currency;
        $chargeAmount = (int)$paymentInstance->transaction->total;

        // *100 storage cannot represent a three-decimal currency's smallest unit
        if (Money::isThreeDecimal($transactionCurrency)) {
            return new \WP_Error('unsupported_currency', sprintf(
                /* translators: %1$s: currency code */
                __('%1$s is a three-decimal currency and is not supported for payment processing.', 'fluent-cart'),
                strtoupper($transactionCurrency)
            ));
        }

        if ($transactionCurrency && StripeHelper::isZeroDecimal($transactionCurrency)) {
            $chargeAmount = (int)round($chargeAmount / 100);
        }

        $paymentArgs = array(
            'client_reference_id' => $order->uuid,
            'amount'              => $chargeAmount,
            'currency'            => strtolower($transactionCurrency),
            'description'         => $storeName . ' #' . $order->invoice_no, // @todo: We will replace with order summary with item names later
            'customer_email'      => $paymentInstance->order->email,
            'success_url'         => $paymentInstance->transaction->getSuccessUrl(),
            'gateway_return_url'  => Processor::getOnsiteGatewayReturnUrl($paymentInstance->transaction),
            'trx_hash'            => $paymentInstance->transaction->uuid,
            'custom_payment_url'  => PaymentHelper::getCustomPaymentLink($paymentInstance->order->uuid)
        );

        if ($paymentInstance->subscription) {
            $subscription = $paymentInstance->subscription;

            $chargesOneTime = $this->shouldChargeSubscriptionAsOneTime($paymentInstance);
            $convertsFrom = !$chargesOneTime && in_array($subscription->collection_method, ['manual', 'system'], true)
                ? $subscription->collection_method
                : '';

            if ($convertsFrom && $subscription->status === Status::SUBSCRIPTION_COMPLETED) {
                return new \WP_Error('subscription_invalid_status', __('Cannot convert completed subscriptions', 'fluent-cart'));
            }

            // A manual/system sub turns automatic only when Stripe confirms the new
            // subscription; until then the renewal engine keeps billing it.
            SubscriptionManagementMode::flagAutomaticConversion($paymentInstance->transaction, $convertsFrom);

            // Store-managed mode: charge the first order / renewal invoice one-time.
            // No Stripe subscription object, no manual→automatic conversion — the
            // invoice engine owns all future renewals.
            if ($chargesOneTime) {
                // System subscriptions save the payment method for off-session
                // auto-charging of future renewal invoices (consent shown at checkout).
                if ($subscription->collection_method === 'system') {
                    // Nothing payable now (free trial): a $0 PaymentIntent is invalid —
                    // save the card via a SetupIntent instead. The trial-end invoice is
                    // then charged off-session like any other system renewal. Hosted mode
                    // never loads Stripe.js/Elements, so it needs a redirect-based
                    // Checkout Session (mode: setup) instead of a client-side SetupIntent.
                    if ((int) $paymentInstance->transaction->total <= 0) {
                        $checkoutMode = $this->settings->get('checkout_mode') ?? 'onsite';
                        if ($checkoutMode === 'hosted') {
                            return (new Processor())->handleHostedSetupOnlyCheckout($paymentInstance, $paymentArgs);
                        }

                        return (new Processor())->handleSetupOnlyPayment($paymentInstance, $paymentArgs);
                    }

                    $paymentArgs['setup_future_usage'] = 'off_session';
                } else if (SubscriptionManagementMode::flagSystemConversion($paymentInstance, $this)) {
                    $paymentArgs['setup_future_usage'] = 'off_session';
                }

                return (new Processor())->handleSinglePayment($paymentInstance, $paymentArgs);
            }

            // Clears a convert_to_system flag left by an earlier one-time attempt on this transaction.
            SubscriptionManagementMode::flagSystemConversion($paymentInstance, $this);

            return (new Processor())->handleSubscription($paymentInstance, $paymentArgs);
        }

        return (new Processor())->handleSinglePayment($paymentInstance, $paymentArgs);
    }

    /**
     * Stripe can vault a card without charging — the onsite Elements flow uses a
     * client-side SetupIntent, hosted mode redirects to a Checkout Session in
     * `mode: setup` (Processor::handleHostedSetupOnlyCheckout()).
     */
    public function supportsSetupWithoutCharge(): bool
    {
        return true;
    }

    public function canUpdateSubscriptionPaymentMethod(Subscription $subscription): bool
    {
        return !in_array($subscription->status, [Status::SUBSCRIPTION_CANCELED, Status::SUBSCRIPTION_EXPIRED, Status::SUBSCRIPTION_COMPLETED], true);
    }

    public function canSwitchSubscriptionPaymentMethod(Subscription $subscription, bool $requirePaidDays = true): bool
    {
        return $this->canUpdateSubscriptionPaymentMethod($subscription)
            && (!$requirePaidDays || $subscription->hasPaidDaysLeft());
    }

    public function getSwitchableSubscriptionPaymentMethods(Subscription $subscription): array
    {
        return ['paypal'];
    }

    /**
     * Off-session charge of a system subscription's renewal invoice using the
     * stored token. Success flows through confirmPaymentSuccessByCharge so the
     * normal renewal-paid path (syncOrderStatuses / handleRenewalPaid) runs.
     *
     * @param PaymentInstance $paymentInstance
     * @param array $args ['attempt' => int]
     * @return true|'processing'|\WP_Error true = confirmed; 'processing' = charge
     *                                     accepted, webhook will confirm
     */
    public function chargeRenewal(PaymentInstance $paymentInstance, $args = [])
    {
        $order = $paymentInstance->order;
        $transaction = $paymentInstance->transaction;
        $subscription = $paymentInstance->subscription;

        if (!$order || !$transaction || !$subscription) {
            return new \WP_Error('invalid_instance', __('Renewal invoice is missing its order, transaction, or subscription.', 'fluent-cart'));
        }

        $customerId = $subscription->vendor_customer_id;

        // Token read AT FIRE TIME — never snapshotted. The meta has two shapes in
        // the wild: vendor_method_id (confirmation paths) and
        // details.payment_method_id (card-switch flow) — accept both.
        $paymentMethodMeta = $subscription->getMeta('active_payment_method', []) ?: [];
        $token = Arr::get($paymentMethodMeta, 'vendor_method_id') ?: Arr::get($paymentMethodMeta, 'details.payment_method_id');

        if (!$customerId || !$token) {
            return new \WP_Error('missing_token', __('No saved payment method is available for this subscription.', 'fluent-cart'));
        }

        // The saved customer + payment method were created in the order's Stripe
        // mode; charging them requires that mode's secret key. If it is missing
        // (e.g. a live-mode order on a store configured with test keys only, common
        // on staging clones), fail with a clear message rather than sending an empty
        // Authorization header to Stripe.
        if ($keyError = $this->guardSecretKeyForMode($order->mode)) {
            return $keyError;
        }

        $chargeAmount = (int) $transaction->total;

        if (Money::isThreeDecimal($transaction->currency)) {
            return new \WP_Error('unsupported_currency', sprintf(
                /* translators: %1$s: currency code */
                __('%1$s is a three-decimal currency and is not supported for payment processing.', 'fluent-cart'),
                strtoupper($transaction->currency)
            ));
        }

        if ($transaction->currency && StripeHelper::isZeroDecimal($transaction->currency)) {
            $chargeAmount = (int) round($chargeAmount / 100);
        }

        $intentData = [
            'amount'         => $chargeAmount,
            'currency'       => strtolower($transaction->currency),
            'customer'       => $customerId,
            'payment_method' => $token,
            'off_session'    => 'true',
            'confirm'        => 'true',
            'expand'         => ['latest_charge'],
            'metadata'       => apply_filters('fluent_cart/payments/stripe_metadata_onetime', [
                'fct_ref_id'      => $order->uuid,
                'Name'            => $order->customer ? $order->customer->full_name : '',
                'Email'           => $order->customer ? $order->customer->email : '',
                'order_reference' => 'fct_order_id_' . $order->id,
            ], [
                'order'       => $order,
                'transaction' => $transaction
            ]),
        ];

        $attempt = max(1, (int) Arr::get($args, 'attempt', 1));

        $intent = (new API())->createStripeObject('payment_intents', $intentData, $order->mode, [
            'Idempotency-Key' => 'fct_system_charge_' . $order->uuid . '_' . $attempt,
        ]);

        if (is_wp_error($intent)) {
            return $intent;
        }

        $intentStatus = Arr::get($intent, 'status');

        if ($intentStatus === 'succeeded') {
            $transaction->update(['vendor_charge_id' => Arr::get($intent, 'id')]);

            // A saved-card charge starts no Stripe subscription; drop a failed pay-link attempt's conversion mark.
            SubscriptionManagementMode::flagAutomaticConversion($transaction, '');
            (new Confirmations())->confirmPaymentSuccessByCharge($transaction, [
                'charge'    => Arr::get($intent, 'latest_charge', []),
                'intent_id' => Arr::get($intent, 'id'),
            ]);

            return true;
        }

        if ($intentStatus === 'processing') {
            // Charge accepted but still settling (e.g. bank debits) — the webhook
            // confirms it; keep the invoice scheduled rather than failing it. The
            // distinct return keeps the success contract honest: the service fires
            // system_charge_succeeded only once the payment is actually confirmed.
            $transaction->update(['vendor_charge_id' => Arr::get($intent, 'id')]);
            SubscriptionManagementMode::flagAutomaticConversion($transaction, '');
            return 'processing';
        }

        // requires_action (off-session SCA challenge), declines, and anything else:
        // the customer must pay interactively — surface the gateway's reason.
        $failureMessage = Arr::get($intent, 'last_payment_error.message');
        if (!$failureMessage) {
            $failureMessage = sprintf(
            /* translators: %1$s: Stripe payment intent status */
                __('Automatic charge could not be completed (status: %1$s).', 'fluent-cart'),
                $intentStatus ?: 'unknown'
            );
        }

        return new \WP_Error('charge_failed', $failureMessage);
    }

    /**
     * Re-check a processing off-session renewal charge. Recovers missed webhooks:
     * a settled intent is confirmed through confirmPaymentSuccessByCharge.
     *
     * @param PaymentInstance $paymentInstance
     * @return true|'processing'|\WP_Error
     */
    public function reconcileRenewalCharge(PaymentInstance $paymentInstance)
    {
        $order = $paymentInstance->order;
        $transaction = $paymentInstance->transaction;

        if (!$order || !$transaction || !$transaction->vendor_charge_id) {
            return new \WP_Error('missing_intent', __('No payment intent is recorded for this renewal order.', 'fluent-cart'));
        }

        // A missing key is a configuration problem, not a transient API failure —
        // surface it (the transient handling below would otherwise loop forever).
        if ($keyError = $this->guardSecretKeyForMode($order->mode)) {
            return $keyError;
        }

        $intent = (new API())->getStripeObject('payment_intents/' . $transaction->vendor_charge_id, [
            'expand' => ['latest_charge']
        ], $order->mode);

        if (is_wp_error($intent)) {
            // Transient API failure must not fail a possibly-settled payment —
            // report still-processing so the reconciliation loop retries later.
            return 'processing';
        }

        $intentStatus = Arr::get($intent, 'status');

        if ($intentStatus === 'succeeded') {
            SubscriptionManagementMode::flagAutomaticConversion($transaction, '');
            (new Confirmations())->confirmPaymentSuccessByCharge($transaction, [
                'charge'    => Arr::get($intent, 'latest_charge', []),
                'intent_id' => Arr::get($intent, 'id'),
            ]);

            return true;
        }

        if ($intentStatus === 'processing') {
            return 'processing';
        }

        $failureMessage = Arr::get($intent, 'last_payment_error.message');
        if (!$failureMessage) {
            $failureMessage = sprintf(
            /* translators: %1$s: Stripe payment intent status */
                __('The pending payment could not be completed (status: %1$s).', 'fluent-cart'),
                $intentStatus ?: 'unknown'
            );
        }

        return new \WP_Error('charge_failed', $failureMessage);
    }

    public function syncRemoteTransaction(\FluentCart\App\Models\OrderTransaction $transaction)
    {
        return (new Confirmations())->syncRemoteTransaction($transaction);
    }

    /**
     * Ensure the Stripe secret key for the given order mode is configured before an
     * off-session charge / reconcile. Returns a clear WP_Error when it is missing —
     * otherwise Stripe replies with the opaque "You did not provide an API key"
     * message. Null when the key is present.
     *
     * @param string $mode The order's Stripe mode ('test' | 'live').
     * @return \WP_Error|null
     */
    private function guardSecretKeyForMode($mode)
    {
        if ((new StripeSettingsBase())->getApiKey($mode ?: 'current')) {
            return null;
        }

        return new \WP_Error('stripe_missing_api_key', sprintf(
        /* translators: %1$s: Stripe mode (test or live) */
            __('This subscription was created in %1$s mode, but no Stripe %1$s secret key is configured for this store. Add the matching Stripe keys in Payment Settings to charge the saved payment method.', 'fluent-cart'),
            $mode ?: 'current'
        ));
    }

    private function shouldRenderAsSubscriptionMode($hasSubscription): bool
    {
        // One-time-charged subscription payments (store-managed mode, or a renewal of
        // a store-managed-born subscription) go through handleSinglePayment, so
        // Elements must initialize with intent mode `payment`, not `subscription`.
        if (\FluentCart\App\Modules\Subscriptions\Services\SubscriptionManagementMode::currentCheckoutChargesOneTime()) {
            return false;
        }

        return $hasSubscription;
    }

    public function processRefund($transaction, $amount, $args)
    {
        if (!$amount) {
            return new \WP_Error(
                'fluent_cart_stripe_refund_error',
                __('Refund amount is required.', 'fluent-cart')
            );
        }

        return \FluentCart\App\Modules\PaymentMethods\StripeGateway\StripeHelper::processRemoteRefund($transaction, $amount, $args);
    }

    public function webHookPaymentMethodName()
    {
        return $this->getMeta('route');
    }

    public function handleIPN(): void
    {
        (new IPN($this))->verifyAndProcess();
    }

    public function getEnqueueScriptSrc($hasSubscription = 'no'): array
    {
        $checkoutMode = $this->settings->get('checkout_mode') ?? 'onsite';
        
        if ($checkoutMode == 'hosted') {
            return [
                [
                    'handle' => 'fluent-cart-checkout-handler-stripe-hosted',
                    'src'    => Vite::getEnqueuePath('public/payment-methods/stripe-hosted-checkout.js'),
                ]
            ];
        }

        // For embedded/onsite mode, load Stripe SDK and full handler
        return [
            [
                'handle' => 'fluent-cart-checkout-sdk-stripe',
                'src'    => 'https://js.stripe.com/v3/',
            ],
            [
                'handle' => 'fluent-cart-checkout-handler-stripe',
                'src'    => Vite::getEnqueuePath('public/payment-methods/stripe-checkout.js'),
                'deps'   => ['fluent-cart-checkout-sdk-stripe']
            ]
        ];
    }

    public function getCheckoutSkeleton(): string
    {
        // Payment Element shape: tabs, card number, expiry + CVC, country, a short line.
        return '<span class="fct-payment-skeleton__bar"></span>'
            . '<span class="fct-payment-skeleton__bar"></span>'
            . '<span class="fct-payment-skeleton__row">'
            . '<span class="fct-payment-skeleton__bar"></span>'
            . '<span class="fct-payment-skeleton__bar"></span>'
            . '</span>'
            . '<span class="fct-payment-skeleton__bar"></span>'
            . '<span class="fct-payment-skeleton__bar fct-payment-skeleton__bar--short"></span>';
    }

    private function getStripeLocale(): string
    {
        $parts = explode('_', get_locale());
        $lang = strtolower($parts[0]);
        $region = isset($parts[1]) ? strtoupper($parts[1]) : '';

        if ($region) {
            $full = $lang . '-' . $region;
            if (in_array($full, ['en-GB', 'fr-CA', 'zh-HK', 'zh-TW', 'pt-BR', 'es-419'])) {
                return $full;
            }
        }

        return $lang ?: 'auto';
    }

    public function getLocalizeData(): array
    {        
        return [
            'fct_stripe_data' => [
                'locale'       => $this->getStripeLocale(),
                'translations' => [
                    'Payment module not available to checkout! Please reload again, or contact admin!' => __('Payment module not available to checkout! Please reload again, or contact admin!', 'fluent-cart'),
                    'See Errors' => __('See Errors', 'fluent-cart'),
                    'Pay Now' => __('Pay Now', 'fluent-cart'),
                    'Place Order' => __('Place Order', 'fluent-cart'),
                    'Card details are not valid!' => __('Card details are not valid!', 'fluent-cart'),
                    'Total amount is not valid, please add some items to cart!' => __('Total amount is not valid, please add some items to cart!', 'fluent-cart'),
                    'An error occurred while parsing the response.' => __('An error occurred while parsing the response.', 'fluent-cart'),
                    'An error occurred while loading the payment method.' => __('An error occurred while loading the payment method.', 'fluent-cart'),
                    'Loading Payment Processor...' => __('Loading Payment Processor...', 'fluent-cart'),
                    'redirecting for action' => __('redirecting for action', 'fluent-cart'),
                    'You will be redirected to Stripe to complete your payment securely.' => __('You will be redirected to Stripe to complete your payment securely.', 'fluent-cart'),
                    'Something went wrong' => __('Something went wrong', 'fluent-cart'),
                    'Payment confirmation failed' => __('Payment confirmation failed', 'fluent-cart'),
                    'Payment failed. Please try again.' => __('Payment failed. Please try again.', 'fluent-cart'),
                    'We could not record that failed attempt. Please reload the page before trying again.' => __('We could not record that failed attempt. Please reload the page before trying again.', 'fluent-cart'),
                    'We could not verify your payment status. Please do not pay again. Contact the store to check your order status.' => __('We could not verify your payment status. Please do not pay again. Contact the store to check your order status.', 'fluent-cart'),
                ]
            ]
        ];
    }

    public static function beforeSettingsUpdate($data, $oldSettings): array
    {
        $provider = Arr::get($data, 'provider', 'connect');
        $mode = Arr::get($data, 'payment_mode', 'test');

        if ('connect' == $provider) {
            $currentKey = Arr::get($data, $mode . '_secret_key', '');
            $oldKey = Arr::get($oldSettings, $mode . '_secret_key', '');

            if ($currentKey !== $oldKey) {
                $data[$mode . '_secret_key'] = Helper::encryptKey($currentKey);
            }
        }

        if (Arr::get($data, 'provider') === 'api_keys') {
            $data['test_publishable_key'] = '';
            $data['live_publishable_key'] = '';
            $data['test_secret_key'] = '';
            $data['live_secret_key'] = '';
        }

        return $data;
    }

    public function testConnection(string $mode)
    {
        /** @var StripeSettingsBase $settings */
        $settings = $this->settings;
        $secretKey = $settings->getApiKey($mode);

        if (!$secretKey) {
            return new \WP_Error('missing_credentials', $mode === 'live'
                ? __('No live secret key is saved.', 'fluent-cart')
                : __('No test secret key is saved.', 'fluent-cart'));
        }

        $balance = (new API())->remoteRequest('balance', [], $secretKey, 'GET');

        if (is_wp_error($balance)) {
            return $balance;
        }

        if (!is_bool(Arr::get($balance, 'livemode'))) {
            return new \WP_Error('api_error', __('Stripe returned a response that could not be read.', 'fluent-cart'));
        }

        if ((bool) Arr::get($balance, 'livemode') !== ($mode === 'live')) {
            return new \WP_Error('mode_mismatch', $mode === 'live'
                ? __('The live key field holds a test key. Paste a key that starts with sk_live_.', 'fluent-cart')
                : __('The test key field holds a live key. Paste a key that starts with sk_test_.', 'fluent-cart'));
        }

        return [
            'message' => $mode === 'live'
                ? __('Stripe accepted the live key.', 'fluent-cart')
                : __('Stripe accepted the test key.', 'fluent-cart')
        ];
    }

    public static function validateSettings($data): array
    {
        $mode = Arr::get($data, 'payment_mode', 'test');
        $provider = Arr::get($data, 'provider', 'connect');

        if ($provider === 'api_keys') {
            if ($mode === 'live') {
                $sk = defined('FCT_STRIPE_LIVE_SECRET_KEY') ? FCT_STRIPE_LIVE_SECRET_KEY : Arr::get($data, 'live_secret_key');
            } else {
                $sk = defined('FCT_STRIPE_TEST_SECRET_KEY') ? FCT_STRIPE_TEST_SECRET_KEY : Arr::get($data, 'test_secret_key');
            }
        } else {
            $sk = $mode === 'live' ? Arr::get($data, 'live_secret_key') : Arr::get($data, 'test_secret_key');
            if (empty($sk)) {
                $errorMessage = $mode === 'live' ? __('Stripe not connected in live mode!', 'fluent-cart') : __('Stripe not connected in test mode!', 'fluent-cart');
                return [
                    'status'  => 'failed',
                    'message' => $errorMessage
                ];
            } else {
                return [
                    'status'  => 'success',
                    'message' => __('Stripe account already verified!', 'fluent-cart')
                ];
            }
        }

        if (empty($sk)) {
            return [
                'status'  => 'failed',
                'message' => __('Please provide a valid secret key!', 'fluent-cart')
            ];
        }

        if ($mode === 'live' && !str_contains($sk, 'sk_live')) {
            return [
                'status'  => 'failed',
                'message' => __('Please provide a valid LIVE secret key!', 'fluent-cart')
            ];
        } else if ($mode === 'test' && !str_contains($sk, 'sk_test')) {
            return [
                'status'  => 'failed',
                'message' => __('Please provide a valid TEST secret key!', 'fluent-cart')
            ];
        }

        $response = (new API)->remoteRequest('account', [], $sk, 'GET');

        if (isset($response['error'])) {
            return [
                'status'  => 'failed',
                'message' => $response['error']['message'] ? $response['error']['message'] : __('Invalid credentials!', 'fluent-cart')
            ];
        }

        if (!isset($response['id'])) {
            return [
                'status'  => 'failed',
                'message' => $response['error']['message'] ? $response['error']['message'] : __('Invalid credentials!', 'fluent-cart')
            ];
        }

        return [
            'status'  => 'success',
            'message' => __('Stripe account verified!', 'fluent-cart')
        ];
    }

    public function fields(): array
    {
        $disabled = false;
        $providerValue = apply_filters('fluent_cart/form_disable_stripe_connect', $disabled, []) ? 'api_keys' : 'connect';

        return array(
            'notice'              => [
                'value' => $this->renderStoreModeNotice(),
                'label' => __('Store Mode notice', 'fluent-cart'),
                'type'  => 'notice'
            ],
            'payment_mode'        => [
                'type'   => 'tabs',
                'schema' => [
                    [
                        'type'   => 'tab',
                        'label'  => __('Live credentials', 'fluent-cart'),
                        'value'  => 'live',
                        'schema' => []
                    ],
                    [
                        'type'   => 'tab',
                        'label'  => __('Test credentials', 'fluent-cart'),
                        'value'  => 'test',
                        'schema' => [],
                    ]
                ]
            ],
            'provider'            => array(
                'value' => $providerValue,
                'label' => __('Provider', 'fluent-cart'),
                'type'  => 'provider'
            ),
            'setup_guide'         => array(
                'value'   => '<h4>' . __('Or Setup keys manually.', 'fluent-cart') . '</h4><hr/>',
                'label'   => __('Or Setup keys manually', 'fluent-cart'),
                'type'    => 'html_attr',
                'visible' => 'no'
            ),
            'checkout_mode'       => array(
                'value'   => 'onsite',
                'label'   => __('Checkout Mode', 'fluent-cart'),
                'type'    => 'radio',
                'options' => [
                    'onsite' => [
                        'label' => __('Embedded checkout (Recommended)', 'fluent-cart'),
                        'text'  => __('Renders inside your checkout page. Supports all standard card payments with a seamless branded experience.', 'fluent-cart'),
                        'icon'  => Vite::getAssetUrl('images/bill-line.svg')
                    ],
                    'hosted' => [
                        'label' => __('Stripe Hosted Checkout', 'fluent-cart'),
                        'text'  => __("Redirects to Stripe's hosted page. Required for Bank Transfers and methods not supported in embedded mode.", 'fluent-cart'),
                        'icon'  => Vite::getAssetUrl('images/external-link-line.svg')
                    ]
                ],
                'tooltip' => __('Choose between Embedded and Hosted checkout modes. Embedded mode is recommended for most use cases. For Bank transfers, use Hosted mode. (checkout.session.completed webhook event will be triggered only for hosted mode)', 'fluent-cart'),
                'description' => __("Embedded checkout is recommended for most use cases. For Bank transfers , or if any payment methods are not showing up on embedded checkout, try Hosted checkout. ('checkout.session.completed' webhook event will be triggered only for hosted checkout)", 'fluent-cart')
            ),
            'submit_type'         => array(
                'value'       => 'auto',
                'label'       => __('Submit Button Label', 'fluent-cart'),
                'type'        => 'select',
                'filterable'  => false,
                'options'     => [
                    ['value' => 'auto', 'label' => __('Automatic (Pay / Subscribe)', 'fluent-cart')],
                    ['value' => 'pay', 'label' => __('Pay', 'fluent-cart')],
                    ['value' => 'book', 'label' => __('Book', 'fluent-cart')],
                    ['value' => 'donate', 'label' => __('Donate', 'fluent-cart')],
                    ['value' => 'subscribe', 'label' => __('Subscribe', 'fluent-cart')],
                ],
                'tooltip'     => __('Stripe customises the submit button and surrounding copy from this. Applies to Stripe Hosted Checkout only.', 'fluent-cart'),
                'description' => __('Applies to Stripe Hosted Checkout only, and is ignored when a card is being saved without a charge. Automatic gives one-time orders the "Buy" button and subscriptions the "Subscribe" button.', 'fluent-cart')
            ),
            'webhook_desc'        => array(
                'value' => Webhook::webhookInstruction(),
                'label' => __('Webhook URL', 'fluent-cart'),
                'type'  => 'html_attr'
            ),
            'test_active_methods' => [
                'value' => (new API())->getActivatedPaymentMethodsConfigs('test'),
                'label' => __('Activated Methods', 'fluent-cart'),
                'type'  => 'active_methods'
            ],
            'live_active_methods' => [
                'value' => (new API())->getActivatedPaymentMethodsConfigs('live'),
                'label' => __('Activated Methods', 'fluent-cart'),
                'type'  => 'active_methods'
            ],
        );

    }

    public function getPublicKey($pre = '')
    {
        return $this->settings->getPublicKey();
    }

    public function getTransactionUrl($url, $data): string
    {
        $transaction = Arr::get($data, 'transaction', null);
        if (!$transaction) {
            return $url;
        }

        if ($transaction->transaction_type === 'refund') {
            return 'https://dashboard.stripe.com/refunds/' . $transaction->vendor_charge_id;
        }

        return 'https://dashboard.stripe.com/payments/' . $transaction->vendor_charge_id;
    }

    public function getSubscriptionUrl($url, $data): string
    {
        return 'https://dashboard.stripe.com/subscriptions/' . Arr::get($data, 'vendor_subscription_id');
    }

    public function getOrderInfo($data)
    {
        // For hosted mode, we don't need to return intent data as checkout session is created on order placement
        
        /*
         * Filter the Stripe Elements appearance configuration
         * 
         * This filter allows developers to customize the appearance of Stripe Elements.
         * For example:
         * 
         * function stripe_appearance($appearance) {
         *     return array(
         *         'theme'  => 'night',
         *         'labels' => 'floating',
         *         'variables' => array(
         *             'colorPrimary' => '#0570de',
         *             'colorBackground' => '#ffffff',
         *             'colorText' => '#30313d',
         *             'colorDanger' => '#df1b41',
         *             'fontFamily' => 'Ideal Sans, system-ui, sans-serif',
         *             'spacingUnit' => '2px',
         *             'borderRadius' => '4px',
         *         )
         *     );
         * }
         * add_filter('fluent_cart/stripe_appearance', 'stripe_appearance', 10, 1);
         * 
         * @see https://docs.stripe.com/elements/appearance-api for all available options
         * @param array $appearance The appearance configuration
         * @return array The modified appearance configuration
         */
        if (($this->settings->get('checkout_mode') ?? 'onsite') == 'hosted') {
            // Same off-session consent contract as onsite checkout — the hosted
            // Checkout Session vaults the card via setup_future_usage too, so the
            // customer must see the same authorization copy before redirecting.
            $hasSubscription = $this->validateSubscriptions($this->getCheckoutItems());
            $systemConsent = '';
            if (!$this->shouldRenderAsSubscriptionMode($hasSubscription)
                && \FluentCart\App\Modules\Subscriptions\Services\SubscriptionManagementMode::currentCheckoutIsSystem($this)
            ) {
                $systemConsent = __('Your payment method will be saved securely and charged automatically on each renewal date. You can update or replace it any time from your account.', 'fluent-cart');
            } elseif (!$this->shouldRenderAsSubscriptionMode($hasSubscription)
                && \FluentCart\App\Modules\Subscriptions\Services\SubscriptionManagementMode::currentCheckoutCanConvertToSystem($this)
            ) {
                $systemConsent = __('Your payment method will be saved securely and charged automatically on each renewal date. You can update or replace it any time from your account.', 'fluent-cart');
            }

            wp_send_json(
                [
                    'status'       => 'success',
                    'message'      => __('Order info retrieved!', 'fluent-cart'),
                    'data'         => [],
                    'payment_args' => [
                        'checkout_mode' => 'hosted'
                    ],
                    'system_consent'    => $systemConsent,
                    'consent_required'  => false,
                ],
                200
            );
        }

        $cart = CartHelper::getCart();
        $checkOutHelper = CartCheckoutHelper::make();
        $shippingChargeData = (new WebCheckoutHandler())->getShippingChargeData($cart);
        $shippingCharge = Arr::get($shippingChargeData, 'charge');
        $totalPrice = $checkOutHelper->getItemsAmountTotal(false) + $shippingCharge;

        $tax = $checkOutHelper->getCart()->checkout_data['tax_data'] ?? [];
        $taxBehavior = (int) Arr::get($tax, 'tax_behavior', 0);
        $storeTaxBehavior = (int) Arr::get($tax, 'store_tax_behavior', $taxBehavior);

        if ($taxBehavior === 1 && $storeTaxBehavior !== 2) {
            // Pure exclusive — add all tax including fee tax (tax_total contains both).
            $totalPrice = $totalPrice + (int) Arr::get($tax, 'tax_total', 0)
                                         + (int) Arr::get($tax, 'shipping_tax', 0);
        } elseif (in_array($taxBehavior, [1, 2, 3], true)) {
            // An inclusive store keeps fee and shipping tax inside even when every item excludes it.
            // Mixed or all-inclusive — add only exclusive product tax + fee/shipping if store is exclusive.
            $totalPrice = $totalPrice + (int) Arr::get($tax, 'exclusive_tax_total', 0);
            if ($storeTaxBehavior === 1) {
                $totalPrice = $totalPrice + (int) Arr::get($tax, 'fee_tax', 0)
                                     + (int) Arr::get($tax, 'shipping_tax', 0);
            }
        }

        // Plan upgrade: prorate credit and upgrade discount are post-tax adjustments,
        // same as Cart::getEstimatedTotal(). Without this, Elements (and wallets like
        // Google Pay / Apple Pay / Link) show the full new-plan price.
        $totalPrice = max(0, $totalPrice
            - $checkOutHelper->getProrateCreditAmount()
            - (int) Arr::get($cart->checkout_data ?? [], 'upgrade_discount.amount', 0));

        $items = $this->getCheckoutItems();

        $hasSubscription = $this->validateSubscriptions($items);

        $stripeSettings = new StripeSettingsBase();
        $publicKey = $stripeSettings->getPublicKey();

        if (empty($publicKey)) {
            fluent_cart_add_log(
                'Stripe Credential Validation',
                sprintf('Stripe %s keys are missing or invalid.', $stripeSettings->getMode()),
                'error',
                ['log_type' => 'payment']
            );
            wp_send_json([
                'status'  => 'failed',
                'message' => __('No valid public key found! Please contact the site administrator.', 'fluent-cart')
            ], 422);
        }

        $paymentArgs['public_key'] = $publicKey;
        $appearance = $this->getElementsAppearance();
        $fonts = $this->getElementsFonts();

        $storeCurrency = CurrencySettings::get('currency');
        $intentAmount = (int)$totalPrice;

        if (Money::isThreeDecimal($storeCurrency)) {
            wp_send_json([
                'status'  => 'failed',
                'message' => sprintf(
                    /* translators: %1$s: currency code */
                    __('%1$s is a three-decimal currency and is not supported for payment processing.', 'fluent-cart'),
                    strtoupper($storeCurrency)
                )
            ], 422);
        }

        if ($storeCurrency && StripeHelper::isZeroDecimal($storeCurrency)) {
            $intentAmount = (int)($intentAmount / 100);
        }

        $intentData = [
            'mode'               => 'payment',
            'amount'             => $intentAmount,
            'currency'           => strtolower($storeCurrency),
            'automatic_payment_methods' => ['enabled' => true]
        ];

        // Determine if we should render as subscription mode
        // This considers global mode, auto-convert, and fallback settings
        $renderAsSubscription = $this->shouldRenderAsSubscriptionMode($hasSubscription);

        // System (auto-charged, store-billed) checkout: one-time payment intent that
        // also stores an off-session mandate, plus the save-and-auto-charge consent
        // notice rendered under the payment element.
        $systemConsent = '';
        if (!$renderAsSubscription && \FluentCart\App\Modules\Subscriptions\Services\SubscriptionManagementMode::currentCheckoutIsSystem($this)) {
            $intentData['setup_future_usage'] = 'off_session';
            $systemConsent = __('Your payment method will be saved securely and charged automatically on each renewal date. You can update or replace it any time from your account.', 'fluent-cart');

            // Nothing payable now (free trial): Elements must initialize in SETUP
            // mode — a zero-amount payment mode is invalid.
            $payableNow = \FluentCart\App\Services\OrderService::getItemsAmountTotal($cart->cart_data ?? [], false, false);
            if ($payableNow <= 0) {
                // Match the SetupIntent usage even when the optional save-card flag is set.
                $intentData = [
                    'mode'               => 'setup',
                    'currency'           => strtolower($storeCurrency),
                    'setup_future_usage' => 'off_session',
                ];
            }
        } elseif (!$renderAsSubscription
            && \FluentCart\App\Modules\Subscriptions\Services\SubscriptionManagementMode::currentCheckoutCanConvertToSystem($this)
            && \FluentCart\App\Services\OrderService::getItemsAmountTotal($cart->cart_data ?? [], false, false) > 0
        ) {
            // Manual sub paying its renewal invoice converts to auto-charge, same
            // notice as a new system sub. Must match makePaymentFromPaymentInstance's flag.
            $intentData['setup_future_usage'] = 'off_session';
            $systemConsent = __('Your payment method will be saved securely and charged automatically on each renewal date. You can update or replace it any time from your account.', 'fluent-cart');
        }

        if ($renderAsSubscription) {
            $intentData['mode'] = 'subscription';
            $intentData['setup_future_usage'] = 'off_session';
        } elseif (empty($intentData['setup_future_usage']) && Arr::get($data, 'save_payment_method') === 'yes') {
            $intentData['setup_future_usage'] = 'on_session';
        }

        // a one-time payment may be changed here.
        if ($intentData['mode'] === 'payment') {
            $setupFutureUsage = apply_filters(
                'fluent_cart/stripe/client_setup_future_usage',
                Arr::get($intentData, 'setup_future_usage'),
                ['data' => $data, 'has_subscription' => $hasSubscription]
            );
            if ($setupFutureUsage) {
                $intentData['setup_future_usage'] = $setupFutureUsage;
            } else {
                unset($intentData['setup_future_usage']);
            }
        }

        wp_send_json(
            [
                'status'         => 'success',
                'message'        => __('Order info retrieved!', 'fluent-cart'),
                'data'           => [],
                'payment_args'   => $paymentArgs,
                'intent'         => $intentData,
                'appearance'     => $appearance,
                'fonts'          => $fonts,
                'system_consent' => $systemConsent,
                'consent_required' => false,
            ],
            200
        );
    }

    public function getElementsAppearance(): array
    {
        $appearance = ['theme' => 'stripe'];

        return (array) apply_filters('fluent_cart/stripe_appearance', $appearance);
    }

    public function getElementsFonts(): array
    {
        $fonts = (array) apply_filters('fluent_cart/stripe_elements_fonts', []);

        return array_values(array_filter($fonts, 'is_array'));
    }

    public function getConnectInfo(): array
    {
        return ConnectConfig::getConnectConfig();
    }

    public function disconnect($mode): bool
    {
        return ConnectConfig::disconnect($mode);
    }

    public function getCounterDisputeUrl($transaction)
    {
        if (!$transaction->meta['dispute_id']) {
            return '';
        }

        return 'https://dashboard.stripe.com/disputes/' . $transaction->meta['dispute_id'];
    }

    public function acceptRemoteDispute($transaction, $args = [])
    {
        $disputeId = Arr::get($transaction->meta, 'dispute_id');
        if (!$disputeId) {
            $charge = (new API())->getStripeObject('payment_intents/' . $transaction->vendor_charge_id, ['expand' => ['latest_charge']], $transaction->payment_mode);

            if (is_wp_error($charge) || empty($charge['dispute'])) {
                new \WP_Error('No dispute ID found!', __('Please check stripe if the dispute is already accepted or not!', 'fluent-cart'));
            }

            $disputeId = Arr::get($charge, 'dispute', '');
        }

        $closeDispute = (new API())->createStripeObject('disputes/' . $disputeId . '/close', [], $transaction->payment_mode);

        if (is_wp_error($closeDispute)) {
            return $closeDispute;
        }

        return $closeDispute;
    }

    public function isCurrencySupported(): bool
    {
       // stripe support all listed currencies except for IRR (Iranian Rial)
       return strtoupper(CurrencySettings::get('currency')) !== 'IRR';
    }

}
