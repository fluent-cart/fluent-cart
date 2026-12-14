# App::gateway() Quick Reference Guide

## Overview

FluentCart provides multiple ways to access payment gateways through the `App::gateway()` facade and `GatewayManager`. This guide covers all available patterns and usage examples.

## Access Patterns

### 1. App Facade Methods

```php
// Get gateway manager instance
$manager = App::gateway();

// Get specific gateway directly
$stripe = App::gateway('stripe');
$paypal = App::gateway('paypal');
$razorpay = App::gateway('razorpay');

// Alternative syntax
$manager = App::getInstance('gateway');
$stripe = App::getInstance('gateway')->get('stripe');
```

### 2. GatewayManager Methods

```php
// Traditional approach
$manager = GatewayManager::getInstance();
$stripe = $manager->get('stripe');

// Direct approach (recommended)
$stripe = GatewayManager::getInstance('stripe');

// Static convenience method
$stripe = GatewayManager::gateway('stripe');
```

## Gateway Operations

### Basic Gateway Access

```php
// Check if gateway exists
if (App::gateway('stripe')) {
    echo "Stripe is available";
}

// Check if gateway is enabled
$stripe = App::gateway('stripe');
if ($stripe && $stripe->isEnabled()) {
    echo "Stripe is enabled in settings";
}

// Check gateway features
if ($stripe && $stripe->has('subscriptions')) {
    echo "Stripe supports subscriptions";
}
```

### Gateway Information

```php
// Get gateway metadata
$stripe = App::gateway('stripe');
$meta = $stripe->getMeta();
// Returns: ['title' => 'Credit or Debit Card', 'route' => 'stripe', ...]

// Get specific meta value
$title = $stripe->getMeta('title');
$route = $stripe->getMeta('route');

// Get gateway settings
$settings = $stripe->getSettings();
$isActive = $settings->get('is_active');
$mode = $settings->getMode(); // 'test' or 'live'
```

### Manager Operations

```php
// Get all registered gateways
$allGateways = App::gateway()->all();

// Get only enabled gateways
$enabledGateways = App::gateway()->enabled();

// Get gateway names
$gatewayNames = App::gateway()->names();
// Core registers exactly: ['stripe', 'paypal', 'offline_payment', 'airwallex']
// (note: COD's slug is `offline_payment`, not `cod`.)
// Pro/addons register on `fluent_cart/register_payment_methods`.
// Registering an existing slug replaces it (the Airwallex addon replaces core's placeholder).

// Check if gateway is registered
if (App::gateway()->get('stripe')) {
    echo "Stripe is registered";
}

// Alternative check
if (GatewayManager::has('stripe')) {
    echo "Stripe is registered";
}
```

## Subscription Module Access

### Direct Subscription Access

```php
// Access subscription module directly
$stripeSubscriptions = App::gateway('stripe')->subscriptions;
$paypalSubscriptions = App::gateway('paypal')->subscriptions;

// Check if subscription module exists
if (App::gateway('stripe')->subscriptions) {
    echo "Stripe subscriptions available";
}
```

### Subscription Operations

Use an already authorized subscription model; these calls do not replace controller ownership and permission checks.

```php
// Fetch remote state and backfill missing payments.
$result = $subscription->reSyncFromRemote();
if (is_wp_error($result)) {
    // Report $result->get_error_message() and stop this operation.
    return $result;
}
```

Other operations are separate actions; check each result before reporting success:

| Operation | Entry point |
|---|---|
| Cancel | `$subscription->cancelRemoteSubscription(['reason' => 'Requested by customer'])` |
| Pause | Check `canPause()`, then call `$subscription->pauseSubscription($reason)` |
| Resume | Check `canResume()`, then call `$subscription->resumeSubscription($reason)` |

For cancellation, also inspect the returned `vendor_result` when present; a local lifecycle result and a remote cancellation outcome can differ. See `Subscription::cancelRemoteSubscription()`.

The base module's `fetchSubscription()`, `cancelSubscription()`, `pauseSubscription()` and `resumeSubscription()` throw unless overridden. Stripe inherits all four; PayPal also inherits these methods. Their existence is not evidence of working operations. The remote cancellation primitive implemented by these gateways is `cancel($vendorSubscriptionId, $args)`, and remote fetch uses `reSyncSubscriptionFromRemote($subscription)`.

`has('subscriptions')` means a module is available, not that every base method works. Use model eligibility methods and the concrete implementation. For Stripe card updates, `StripeSubscriptions::cardUpdate()` delegates to `UpdateCustomerPaymentMethod`; PayPal uses its own preparation/confirmation flow.

See [subscription lifecycle](./SUBSCRIPTION-LIFECYCLE.md) for reactivation, gateway switching, card update, and billing effects.

## Payment Processing

### Process Payments

The gateway entry point is `makePaymentFromPaymentInstance(PaymentInstance $paymentInstance)`
(declared in `Core/PaymentGatewayInterface.php:11`). There is no `makePayment()`.

```php
use FluentCart\App\Services\Payments\PaymentInstance;

$gateway = App::gateway($order->payment_method);
if ($gateway && $gateway->isEnabled()) {
    $paymentInstance = new PaymentInstance($order);
    $result = $gateway->makePaymentFromPaymentInstance($paymentInstance);

    if (is_wp_error($result)) {
        // Handle a returned error before treating this request as accepted.
        fluent_cart_error_log('Payment failed', $result->get_error_message());
    }
}
```

Real call site: `api/Checkout/CheckoutApi.php`, `CheckoutApi::finalizeOrder()`. A successful checkout response can mean an intent or redirect was created; it does not prove payment settled. Concrete processors can also throw or terminate the HTTP response with `wp_send_json()` (for example Authorize.Net), so this is not a universal return-only interface.

### Handle Refunds

Refunds run through `app/Services/Payments/Refund.php`, not the gateway directly. The
gateway method is `processRefund($transaction, $amount, $args)`
(`Core/AbstractPaymentGateway.php:456`, default returns a `not_implemented` `WP_Error`).

```php
// Preferred: let the service create the refund transaction and dispatch events.
$result = (new \FluentCart\App\Services\Payments\Refund())
    ->processRefund($transaction, $refundAmountInCents, ['reason' => '']);

// What that service does internally (app/Services/Payments/Refund.php:82-86):
if ($gateway = App::gateway($transaction->payment_method)) {
    if ($gateway->has('refund')) {
        $vendorRefundId = $gateway->processRefund($transaction, $refundAmount, $args);
    }
}
```

Admin entry point: `OrderController::refundOrder()` (`app/Http/Controllers/OrderController.php:337`).

### Handle Webhooks

The webhook entry point is `handleIPN()` (no arguments — the gateway reads the raw
request itself). Declared in `Core/PaymentGatewayInterface.php:12`. There is no
`handleWebhook($payload)`.

```php
// app/Hooks/Handlers/GlobalPaymentHandler.php:49-53 — common gateway dispatcher (simplified)
$paymentMethod = App::request()->getSafe('method', 'sanitize_text_field');
$gateway = GatewayManager::getInstance($paymentMethod);
if (is_object($gateway) && method_exists($gateway, 'handleIPN')) {
    try {
        $gateway->handleIPN();
    } catch (\Throwable $e) {
        fluent_cart_error_log('IPN Handler Error: ' . $paymentMethod, $e->getMessage());
        wp_send_json(['message' => 'IPN processing failed.'], 500);
    }
}
```

The listener is fired from the `fluent_cart_action_fct_payment_listener_ipn` action. See [renewal and confirmation paths](./RENEWAL-CONFIRMATION-PATHS.md#ipn-processing-beyond-successful-renewal) for the distinction between browser confirmation, payment IPN, subscription-cycle IPN, verification, and HTTP acknowledgement.

## Practical Examples

### Dynamic Gateway Selection

```php
function processPaymentForGateway($gatewayName, PaymentInstance $paymentInstance) {
    $gateway = App::gateway($gatewayName);
    
    if (!$gateway) {
        throw new \Exception("Gateway '{$gatewayName}' not found");
    }
    
    if (!$gateway->isEnabled()) {
        throw new \Exception("Gateway '{$gatewayName}' is not active");
    }
    
    return $gateway->makePaymentFromPaymentInstance($paymentInstance);
}

// Usage
processPaymentForGateway('stripe', new PaymentInstance($order));
processPaymentForGateway('paypal', new PaymentInstance($order));
```

### Gateway Feature Detection

```php
function getGatewaysWithFeature($feature) {
    $gateways = [];
    
    foreach (App::gateway()->all() as $name => $gateway) {
        if ($gateway->has($feature)) {
            $gateways[$name] = $gateway;
        }
    }
    
    return $gateways;
}

// Get all gateways that support subscriptions
$subscriptionGateways = getGatewaysWithFeature('subscriptions');

// Get all gateways that support refunds
$refundGateways = getGatewaysWithFeature('refund');
```

### Admin Interface Integration

```php
function getGatewayOptionsForAdmin() {
    $options = [];
    
    foreach (App::gateway()->all() as $name => $gateway) {
        $meta = $gateway->getMeta();
        $options[] = [
            'value' => $name,
            'label' => $meta['title'],
            'enabled' => $gateway->isEnabled(),
            'features' => [
                'subscriptions' => $gateway->has('subscriptions'),
                'refunds' => $gateway->has('refund'),
                'webhooks' => $gateway->has('webhook')
            ]
        ];
    }
    
    return $options;
}
```

### Error Handling Patterns

Use this wrapper only for known operations with a return-value contract. `method_exists()` cannot distinguish implemented operations from inherited throwing stubs. A successful return means the operation returned without an error; confirm payment status separately.

```php
function safeGatewayOperation($gatewayName, $operation, ...$args) {
    try {
        $gateway = App::gateway($gatewayName);
        
        if (!$gateway) {
            return ['error' => "Gateway '{$gatewayName}' not found"];
        }
        
        if (!$gateway->isEnabled()) {
            return ['error' => "Gateway '{$gatewayName}' is not active"];
        }
        
        if (!method_exists($gateway, $operation)) {
            return ['error' => "Operation '{$operation}' not supported"];
        }
        
        $result = $gateway->$operation(...$args);
        if (is_wp_error($result)) {
            return ['error' => $result->get_error_message()];
        }
        return ['success' => true, 'data' => $result];
        
    } catch (\Exception $e) {
        return ['error' => $e->getMessage()];
    }
}

// Usage
$result = safeGatewayOperation('stripe', 'makePaymentFromPaymentInstance', $paymentInstance);
if (isset($result['error'])) {
    // Handle error
    echo "Error: " . $result['error'];
} else {
    // Handle success
    echo "Gateway request returned successfully";
}
```

## Registration Patterns

### Register New Gateway

```php
// Simplified registration shape from GlobalPaymentHandler::init().
public function init()
{
    add_action('init', function () {
        $gateway = GatewayManager::getInstance();
        $gateway->register('stripe', new Stripe());
        $gateway->register('paypal', new PayPal());
        $gateway->register('offline_payment', new Cod());
        $gateway->register('airwallex', new Airwallex());

        // The manager is passed to the hook as an array payload.
        do_action('fluent_cart/register_payment_methods', [
            'gatewayManager' => $gateway
        ]);
    });
}
```

### Third-party Registration

```php
// In your plugin
// The hook passes ['gatewayManager' => $manager]; App::gateway() returns the same
// singleton, so either works.
add_action('fluent_cart/register_payment_methods', function ($args) {
    $gateway = \FluentCart\Framework\Support\Arr::get($args, 'gatewayManager') ?: App::gateway();
    $gateway->register('my_gateway', new MyGateway());
});
```

## Best Practices

### 1. Always Check Gateway Existence

```php
// ✅ Good
$gateway = App::gateway('stripe');
if ($gateway && $gateway->isEnabled()) {
    // Use gateway
}

// ❌ Bad
$gateway = App::gateway('stripe');
$gateway->makePaymentFromPaymentInstance($paymentInstance); // Fatals if the gateway is not registered
```

### 2. Use Feature Detection

Use `$gateway->has('refund')`, `has('subscriptions')`, or `has('system_subscription')` for flat capability flags. Use subscription model methods such as `canUpdatePaymentMethod()`, `canSwitchPaymentMethod()`, `switchablePaymentMethods()`, `canPause()`, and `canResume()` for lifecycle eligibility.

`switch_payment_method` is a **keyed configuration entry**, containing `supported_gateways`. `has()` checks array values, so `has('switch_payment_method')` does not read it. Store-billed subscriptions cannot switch gateways through this flow; changing their saved payment method is separate.

### 3. Handle Errors Gracefully

Check returned `WP_Error` values as well as exceptions. The earlier wrapper demonstrates both. Do not report an order paid merely because a gateway returned checkout data. For refunds, inspect both a top-level service error and the nested `vendor_refund_id` error.

### 4. Use Consistent Patterns

```php
// ✅ Consistent pattern for all gateways
function processGatewayPayment($gatewayName, PaymentInstance $paymentInstance) {
    $gateway = App::gateway($gatewayName);
    
    if (!$gateway) {
        throw new \Exception("Gateway not found: {$gatewayName}");
    }
    
    if (!$gateway->isEnabled()) {
        throw new \Exception("Gateway not active: {$gatewayName}");
    }
    
    return $gateway->makePaymentFromPaymentInstance($paymentInstance);
}
```

## Source basis

Updated against local core `e96fb86b7` and Pro `f803c78c` on 2026-09-10. Primary symbols: `App::gateway()`, `GatewayManager`, `AbstractPaymentGateway`, `AbstractSubscriptionModule`, and `PaymentGatewayInterface`. This is a source reference, not a live-payment test. Line references are navigation hints; locate by symbol when they drift.

Gateway behavior is covered by the [free map](./FREE-GATEWAY-MAP.md), [Pro map](./PRO-GATEWAY-MAP.md) and [shared lifecycle](./SUBSCRIPTION-LIFECYCLE.md).

This quick reference covers all the essential patterns for using `App::gateway()` and `GatewayManager` in FluentCart. Use these examples as templates for your payment gateway integrations.
