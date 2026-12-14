# Gateway Templates

Short templates that `REFERENCE.md` does not carry. Settings fields, `validateSettings()`,
`beforeSettingsUpdate()` and the addon bootstrap are in `REFERENCE.md` §1–4; do not copy them here.
`HARDENING.md` and `DECISIONS.md` win over anything below.

## 1. Registration by location

| Location | Where | Pattern |
|---|---|---|
| core | `app/Hooks/Handlers/GlobalPaymentHandler.php::init()` | `$gateway->register('{slug}', new {Gateway}());` beside `stripe` / `paypal` |
| pro | `fluent-cart-pro/boot/app.php` (`fluent_cart/register_payment_methods` closure) | add `{Gateway}::register();` beside `Paddle::register();` |
| addon | plugin bootstrap, priority **10** | `add_action('fluent_cart/register_payment_methods', ['{Ns}\\{Gateway}Gateway', 'register'], 10);` |

Pro and addon gateways both use a static `register()` on the gateway class:

```php
public static function register(): void
{
    fluent_cart_api()->registerCustomPaymentMethod('{slug}', new self());
}
```

Priority 10 matters: `PromoGatewaysHandler` and `AddonGatewaysHandler` register their promo
placeholders on the same hook at priority 20 and skip a slug that is already registered.

## 2. Promo placeholders — only for gateways already promised

No promo by default (DECISIONS D-03). A promo exists only for a gateway that already had a
"coming soon" promo in core. A new addon or pro gateway ships with no core PR. bKash is the
precedent. A third-party addon never gets a core promo.

When the user asks for one:

| Location | Promo class | Handler entry |
|---|---|---|
| addon | `app/Modules/PaymentMethods/PromoGateways/Addons/{Gateway}Addon.php` | `'{slug}' => {Gateway}Addon::class,` inside `AddonGatewaysHandler`'s `protected $defaultGateways = [...]` |
| pro | `app/Modules/PaymentMethods/PromoGateways/Pro/{Gateway}Promo.php` | `'{slug}' => {Gateway}Promo::class,` inside `PromoGatewaysHandler`'s `protected $defaultGateways = [...]` |

Copy the nearest existing promo class in the same folder. Both handlers also expose
`addGateway()` / `removeGateway()` and the `fluent_cart/addon_gateways` /
`fluent_cart/promo_gateways` filters.

## 3. Auth header styles

Confirm the style in the gateway's API reference before writing the client. Checked in our code:

| Style | Header | Used by (verified) |
|---|---|---|
| Bearer | `'Authorization' => 'Bearer ' . $secretKey` | Stripe, PayPal (OAuth token), Mollie, Paddle, Square (`SquareAPI.php`), Paystack (`PaystackAPI.php`) |
| Basic | `'Authorization' => 'Basic ' . base64_encode($keyId . ':' . $keySecret)` | Razorpay (`RazorpayAPI.php`) |
| Signed request | `X-Timestamp` + `X-Signature` = `hash_hmac('sha256', $ts . '.' . wp_json_encode($body), $secret)` | gateway-specific; follow its doc for the exact string to sign |

Encode the body the way the gateway's API reference says, and send the matching `Content-Type`:
JSON APIs get `'application/json'` + `wp_json_encode($body)`; form-encoded APIs get
`'application/x-www-form-urlencoded'` + `http_build_query($body)` (Stripe, `StripeGateway/API/API.php`;
PayPal's OAuth token call, `PayPalPartner.php`). Never put a key in a query string.

## 4. Error response shapes

Read the message from the shape the gateway returns, with `Arr::get()`:

| Gateway | Shape | Message path |
|---|---|---|
| Stripe | `{"error": {"message", "type", "code"}}` | `error.message` |
| Razorpay | `{"error": {"code", "description"}}` | `error.description` |
| PayPal | `{"name", "message", "details": [{"field", "issue"}]}` | `details.0.issue` then `message` |
| generic | `{"message", "code"}` | `message` |

Return a `WP_Error` with the gateway's code and message. A 2xx whose body is not JSON, or lacks
the key the code reads, is an error too (HARDENING).

## 5. Webhook signature checks

Verify with the algorithm the gateway documents. Always use the raw body
(`file_get_contents('php://input')`) and read headers from `$_SERVER` (never `getallheaders()`).
For HMAC signatures, compare with `hash_equals()`. For asymmetric or remote verification, call
the gateway's documented check instead. PayPal posts the transmission and certificate headers to
`verify-webhook-signature` (`PayPalGateway\IPN::verifyWebhook()` → `API::verifyWebhookSignature()`).

**Stripe-style `t=…,v1=…` header** (300 s tolerance):

```php
protected function validateSignature($payload, $header, $secret)
{
    $timestamp = '';
    $signatures = [];
    foreach (explode(',', (string) $header) as $part) {
        $pair = explode('=', $part, 2);
        if (count($pair) !== 2) {
            continue;
        }
        if ($pair[0] === 't') {
            $timestamp = $pair[1];
        } elseif ($pair[0] === 'v1') {
            $signatures[] = $pair[1];
        }
    }

    if (!$timestamp || !$signatures || abs(time() - (int) $timestamp) > 300) {
        return false;
    }

    $expected = hash_hmac('sha256', $timestamp . '.' . $payload, $secret);
    foreach ($signatures as $signature) {
        if (hash_equals($expected, $signature)) {
            return true;
        }
    }

    return false;
}
```

**Body HMAC header** (Paystack: `HTTP_X_PAYSTACK_SIGNATURE` = `hash_hmac('sha512', $payload, $secretKey)`,
`PaystackWebhook.php::verifySignature()`).

**No signature — fetch the event back** (`GET events/{id}`, compare ids). The fetch proves only that
the event exists in the account whose key we hold. It still needs, on the fetched result:

1. the vendor id sanitized before it goes into the URL path (`/^[a-zA-Z0-9_-]+$/`);
2. the ownership gate that resolves the entity to a local row;
3. the remote state matching the event type.

See HARDENING §3 (pull fallback, ownership gate, vendor id sanitizing).

## 6. Common webhook events

A starting list only. Confirm every name against the gateway's event reference and record the
verified list in the gateway's `dev-docs/<slug>-api-facts.md`.

| Gateway | Payment | Refund | Subscription |
|---|---|---|---|
| Stripe | `payment_intent.succeeded`, `payment_intent.payment_failed` | `charge.refunded` | `invoice.paid`, `customer.subscription.created`, `customer.subscription.deleted` |
| PayPal | `PAYMENT.CAPTURE.COMPLETED`, `PAYMENT.CAPTURE.DENIED` | `PAYMENT.CAPTURE.REFUNDED` | `BILLING.SUBSCRIPTION.ACTIVATED`, `BILLING.SUBSCRIPTION.CANCELLED` |
| Razorpay | `payment.authorized`, `payment.captured`, `payment.failed` | `refund.processed` | `subscription.activated`, `subscription.cancelled` |
| Paystack | `charge.success` | `refund.processed` | `subscription.create`, `subscription.disable` |
