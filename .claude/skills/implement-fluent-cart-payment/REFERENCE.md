# FluentCart Payment Gateway — Implementation Reference

Full coding reference for implementing payment gateways in FluentCart. Read with `HARDENING.md` (rules from real incidents, wins on conflict) and `AUDIT.md` (reviewing an existing gateway).

---

## 1. Deployment Type Differences

### Core / Pro Gateway

- Lives in `fluent-cart/app/Modules/PaymentMethods/{Gateway}Gateway/` or `fluent-cart-pro/app/Modules/PaymentMethods/{Gateway}Gateway/`
- Namespace: `FluentCart\App\Modules\PaymentMethods\{Gateway}Gateway\` or `FluentCartPro\App\Modules\PaymentMethods\{Gateway}Gateway\`
- Registered in the module bootstrap — no separate plugin file
- Uses `Vite::getAssetUrl()` and `Vite::getEnqueuePath()` for frontend assets
- Text domain: `fluent-cart`
- Settings stored via `fluent_cart_update_option()`

### Separate Addon Plugin

- Separate plugin folder e.g. `{slug}-for-fluent-cart/`
- Namespace root e.g. `SquareFluentCart\` (no vendor prefix required, just consistent)
- Main plugin file defines constants: `PLUGIN_VERSION`, `PLUGIN_FILE`, `PLUGIN_DIR`, `PLUGIN_URL`
- Custom SPL autoloader maps `{Namespace}\Foo\Bar` → `includes/Foo/Bar.php`
- Registers at `fluent_cart/register_payment_methods` **priority 10** (before AddonGatewaysHandler at 20)
- Uses `fluent_cart_api()->registerCustomPaymentMethod('{slug}', new GatewayClass())` in a static `register()` method
- Frontend assets: plain `plugin_dir_url()` paths or Vite if you add a build step
- Text domain: `{slug}-for-fluent-cart`
- `meta()` must include `'is_addon' => true` and `'addon_source'` array

**Addon bootstrap template:**
```php
// {slug}-for-fluent-cart.php
defined('ABSPATH') || exit;

define('{NS}_VERSION', '1.0.0');
define('{NS}_PLUGIN_FILE', __FILE__);
define('{NS}_PLUGIN_DIR', plugin_dir_path(__FILE__));
define('{NS}_PLUGIN_URL', plugin_dir_url(__FILE__));

add_action('plugins_loaded', function () {
    if (!defined('FLUENTCART_VERSION')) {
        add_action('admin_notices', function () { /* require FluentCart notice */ });
        return;
    }
    if (version_compare(FLUENTCART_VERSION, '1.5.3', '<')) {
        add_action('admin_notices', function () { /* version notice */ });
        return;
    }

    spl_autoload_register(function ($class) {
        $prefix = '{Namespace}\\';
        $baseDir = {NS}_PLUGIN_DIR . 'includes/';
        if (strncmp($prefix, $class, strlen($prefix)) !== 0) return;
        $file = $baseDir . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
        if (file_exists($file)) require $file;
    });

    add_action('fluent_cart/register_payment_methods', ['{Namespace}\\{Gateway}Gateway', 'register'], 10);
}, 20);
```

---

## 2. File Structure

### Addon (recommended structure)
```
{slug}-for-fluent-cart/
├── {slug}-for-fluent-cart.php          # Plugin bootstrap
├── assets/
│   ├── {gateway}-checkout.js           # Frontend JS (tokenization + AJAX)
│   └── images/
└── includes/
    ├── {Gateway}Gateway.php            # Main: extends AbstractPaymentGateway
    ├── {Gateway}Helper.php             # Status maps, amount conversion, customer
    ├── API/
    │   └── {Gateway}API.php            # HTTP client wrapper
    ├── Settings/
    │   └── {Gateway}SettingsBase.php   # extends BaseGatewaySettings
    ├── Onetime/
    │   └── {Gateway}Processor.php      # Initiates one-time payment
    ├── Confirmations/
    │   └── {Gateway}Confirmations.php  # AJAX confirm + subscription setup
    ├── Subscription/
    │   ├── {Gateway}Plan.php           # Plan creation & caching (charge-first only)
    │   ├── {Gateway}SubscriptionProcessor.php  # Returns payment intent to JS
    │   └── {Gateway}Subscriptions.php  # extends AbstractSubscriptionModule
    ├── Webhook/
    │   └── {Gateway}Webhook.php        # Signature verify + event dispatch
    └── Refund/
        └── {Gateway}Refund.php         # Remote refund + IPN refund record
```

### Core/Pro (same structure, inside `{Gateway}Gateway/`)
```
{Gateway}Gateway/
├── {Gateway}.php                       # Main gateway class
├── {Gateway}Helper.php
├── {Gateway}SettingsBase.php           # extends BaseGatewaySettings
├── {Gateway}Processor.php
├── Confirmations.php
├── {Gateway}Subscriptions.php
├── API/
│   └── API.php
└── Webhook/
    ├── IPN.php                         # Webhook listener
    └── Webhook.php                     # Event handlers
```

---

## 3. Main Gateway Class

```php
<?php
namespace {Namespace};

use FluentCart\App\Helpers\Helper;
use FluentCart\App\Services\Payments\PaymentInstance;
use FluentCart\App\Modules\PaymentMethods\Core\AbstractPaymentGateway;
use FluentCart\Framework\Support\Arr;
use {Namespace}\Settings\{Gateway}SettingsBase;
use {Namespace}\Subscription\{Gateway}Subscriptions;

class {Gateway}Gateway extends AbstractPaymentGateway
{
    public array $supportedFeatures = [
        'payment',
        'refund',
        'webhook',
        // 'subscriptions',   // added automatically by parent if $subscriptions passed
    ];

    private string $methodSlug = '{slug}';

    public function __construct()
    {
        parent::__construct(
            new {Gateway}SettingsBase(),
            new {Gateway}Subscriptions()   // pass null if no subscriptions
        );
    }

    public function meta(): array
    {
        return [
            'title'              => __('{Gateway}', '{text-domain}'),
            'route'              => $this->methodSlug,
            'slug'               => $this->methodSlug,
            'label'              => '{Gateway}',
            'admin_title'        => '{Gateway}',
            'description'        => __('{Description}', '{text-domain}'),
            'logo'               => {NS}_PLUGIN_URL . 'assets/images/{gateway}-logo.svg',
            'icon'               => {NS}_PLUGIN_URL . 'assets/images/{gateway}-icon.svg',
            'brand_color'        => '#000000',
            'status'             => $this->settings->get('is_active') === 'yes',
            'upcoming'           => false,
            // addon-only fields:
            'is_addon'           => true,
            'tag'                => '',
            'addon_source'       => [
                'type'         => 'cdn',
                'link'         => 'https://addons-cdn.fluentcart.com/{slug}-for-fluent-cart.zip',
                'slug'         => '{slug}-for-fluent-cart',
                'file'         => '{slug}-for-fluent-cart/{slug}-for-fluent-cart.php',
                'is_installed' => true,
            ],
            'supported_features' => $this->supportedFeatures,
        ];
    }

    public function boot(): void
    {
        (new Webhook\{Gateway}Webhook())->init();
        (new Confirmations\{Gateway}Confirmations())->init();
        // The transaction/subscription URL filters are already registered by AbstractPaymentGateway::init().
    }

    public function makePaymentFromPaymentInstance(PaymentInstance $paymentInstance)
    {
        // Store-billed subscriptions (manual/system) are charged as one-time payments; core renews them.
        if ($paymentInstance->subscription && !$this->shouldChargeSubscriptionAsOneTime($paymentInstance)) {
            return (new Subscription\{Gateway}SubscriptionProcessor())->handleSubscription($paymentInstance);
        }
        return (new Onetime\{Gateway}Processor())->handleSinglePayment($paymentInstance);
    }

    public function getOrderInfo(array $data): void
    {
        // Return data needed by frontend JS to initialize the payment UI.
        // For SDK-based gateways: return public key / client token.
        // For hosted-redirect gateways: may return empty (redirect happens in makePaymentFromPaymentInstance).
        wp_send_json([
            'status'       => 'success',
            'payment_args' => [
                'public_key'    => $this->settings->getPublicKey(),
                // ... gateway-specific args ...
            ],
        ], 200);
    }

    public function handleIPN(): void
    {
        (new Webhook\{Gateway}Webhook())->verifyAndProcess();
    }

    public function processRefund($transaction, $amount, $args)
    {
        if (!$amount) {
            return new \WP_Error('{slug}_refund_error', __('Refund amount is required.', '{text-domain}'));
        }
        return (new Refund\{Gateway}Refund())->processRemoteRefund($transaction, $amount, $args);
    }

    public function getEnqueueScriptSrc($hasSubscription = 'no'): array
    {
        return [
            [
                'handle' => '{slug}-sdk',
                'src'    => 'https://cdn.{gateway}.com/sdk.js',  // gateway CDN
            ],
            [
                'handle' => '{slug}-fluent-cart-checkout',
                'src'    => {NS}_PLUGIN_URL . 'assets/{gateway}-checkout.js',
                'deps'   => ['{slug}-sdk'],
                'version' => {NS}_VERSION,
            ],
        ];
    }

    public function getLocalizeData(): array
    {
        return [
            'fct_{slug}_data' => [
                'public_key'   => $this->settings->getPublicKey(),
                'ajax_url'     => esc_url(admin_url('admin-ajax.php')),
                'nonce'        => wp_create_nonce('{slug}_fct_nonce'),
                'translations' => [
                    'processing'  => __('Processing...', '{text-domain}'),
                    'pay_now'     => __('Pay Now', '{text-domain}'),
                    'pay_failed'  => __('Payment failed. Please try again.', '{text-domain}'),
                ],
            ],
        ];
    }

    public function getTransactionUrl($url, $data): string
    {
        // $url arrives as '' — OrderTransaction::getUrlAttribute() seeds this filter with an
        // empty string, not an admin URL. `return $url;` on the no-match path silently ships
        // an empty transaction link (client falls back to a generic /wp-admin?page=fluent-cart
        // URL). NEVER leave the fallback as a passthrough of $url.
        // Link to the dashboard of the transaction's own mode, never the store's current mode.
        // No per-transaction deep link published for this gateway (confirm via docs, never guess a
        // path)? Return the mode's dashboard base URL. Read: Mollie MollieHelper::getTransactionUrl().
        $transaction = Arr::get($data, 'transaction');
        $base = ($transaction && $transaction->payment_mode === 'live')
            ? 'https://dashboard.{gateway}.com/'
            : 'https://sandbox-dashboard.{gateway}.com/';
        if ($transaction && $transaction->vendor_charge_id) {
            return $base . 'payments/' . $transaction->vendor_charge_id;
        }
        return $base;
    }

    public function getSubscriptionUrl($url, $data): string
    {
        // Same $url='' seeding gotcha as getTransactionUrl() above — apply the same rule.
        $sub = Arr::get($data, 'subscription');
        // Subscriptions have no mode column; the parent order's `mode` is the one it was created in.
        $base = ($sub && $sub->order && $sub->order->mode === 'live')
            ? 'https://dashboard.{gateway}.com/'
            : 'https://sandbox-dashboard.{gateway}.com/';
        if ($sub && $sub->vendor_subscription_id) {
            return $base . 'subscriptions/' . $sub->vendor_subscription_id;
        }
        return $base;
    }

    public function fields(): array
    {
        return [
            'notice' => [
                'value' => $this->renderStoreModeNotice(),
                'label' => __('Store Mode notice', '{text-domain}'),
                'type'  => 'notice',
            ],
            'payment_mode' => [
                'type'   => 'tabs',
                'schema' => [
                    ['type' => 'tab', 'label' => __('Test credentials', '{text-domain}'), 'value' => 'test', 'schema' => [
                        'test_secret_key' => ['value' => '', 'label' => __('Test Secret Key', '{text-domain}'), 'type' => 'password'],
                        'test_public_key' => ['value' => '', 'label' => __('Test Public Key', '{text-domain}'), 'type' => 'text'],
                        'test_webhook_secret' => ['value' => '', 'label' => __('Test Webhook Secret', '{text-domain}'), 'type' => 'password'],
                    ]],
                    ['type' => 'tab', 'label' => __('Live credentials', '{text-domain}'), 'value' => 'live', 'schema' => [
                        'live_secret_key' => ['value' => '', 'label' => __('Live Secret Key', '{text-domain}'), 'type' => 'password'],
                        'live_public_key' => ['value' => '', 'label' => __('Live Public Key', '{text-domain}'), 'type' => 'text'],
                        'live_webhook_secret' => ['value' => '', 'label' => __('Live Webhook Secret', '{text-domain}'), 'type' => 'password'],
                    ]],
                ],
            ],
            'webhook_info' => [
                'value' => $this->buildWebhookInstructions(),
                'label' => __('Webhook Configuration', '{text-domain}'),
                'type'  => 'html_attr',
            ],
        ];
    }

    public static function validateSettings($data): array
    {
        $mode = $data['payment_mode'] ?? 'test';
        $key  = $mode === 'live' ? ($data['live_secret_key'] ?? '') : ($data['test_secret_key'] ?? '');
        if (empty($key)) {
            return ['status' => 'failed', 'message' => __('Secret key is required.', '{text-domain}')];
        }
        // Optionally: make a test API call to verify credentials
        return ['status' => 'success', 'message' => __('Credentials saved.', '{text-domain}')];
    }

    public static function beforeSettingsUpdate($data, $oldSettings): array
    {
        foreach (['test_secret_key', 'live_secret_key', 'test_webhook_secret', 'live_webhook_secret'] as $field) {
            if (!empty($data[$field])) {
                $data[$field] = Helper::encryptKey($data[$field]);
            }
        }
        return $data;
    }

    public static function register(): void
    {
        fluent_cart_api()->registerCustomPaymentMethod('{slug}', new self());
    }

    private function buildWebhookInstructions(): string
    {
        $url = site_url('?fluent-cart=fct_payment_listener_ipn&method={slug}');
        return '<p><b>' . __('Webhook URL:', '{text-domain}') . '</b> <code>' . esc_html($url) . '</code></p>';
    }
}
```

---

## 4. Settings Class

```php
<?php
namespace {Namespace}\Settings;

use FluentCart\App\Helpers\Helper;
use FluentCart\App\Modules\PaymentMethods\Core\BaseGatewaySettings;
use FluentCart\Api\StoreSettings;

class {Gateway}SettingsBase extends BaseGatewaySettings
{
    public $methodHandler = 'fluent_cart_payment_settings_{slug}';

    public static function getDefaults()
    {
        return ['is_active' => 'no', 'test_secret_key' => '', 'live_secret_key' => '' /* ... */];
    }

    public function get($key = '')
    {
        return $key ? ($this->settings[$key] ?? null) : $this->settings;
    }

    public function isActive(): bool
    {
        return $this->get('is_active') === 'yes';
    }

    // Store mode for new payments. An existing object uses its own payment_mode (HARDENING §6).
    public function getMode()
    {
        return (new StoreSettings())->get('order_mode') ?? 'test';
    }

    public function getSecretKey($mode = ''): string
    {
        $mode = $mode ?: $this->getMode();
        $key  = $this->get($mode . '_secret_key');
        return $key ? Helper::decryptKey($key) : '';
    }

    public function getPublicKey(): string
    {
        $mode = $this->getMode();
        return $this->get($mode . '_public_key') ?? '';
    }

    // Pass the event's mode: a test webhook must verify against the test secret on a live store.
    public function getWebhookSecret($mode = ''): string
    {
        $mode = $mode ?: $this->getMode();
        $key  = $this->get($mode . '_webhook_secret');
        return $key ? Helper::decryptKey($key) : '';
    }
}
```

**Important:** `BaseGatewaySettings`' constructor bulk-loads every `fluent_cart_payment_settings_%` row from `fct_meta` and merges `static::getDefaults()`. `methodHandler` is the meta key; keep it untyped (the parent property is untyped, so `public string` is a fatal). Pattern: `StripeSettingsBase.php`.

---

## 5. API Client

```php
<?php
namespace {Namespace}\API;

use FluentCart\Framework\Support\Arr;
use {Namespace}\Settings\{Gateway}SettingsBase;

class {Gateway}API
{
    private $baseUrl;
    private $mode;
    private $apiVersion = '2024-01-01'; // or pinned in the URL path (PayPal, Mollie `v2/`)

    // Pass $transaction->payment_mode / $subscription's mode for an existing object (HARDENING §6).
    public function __construct($mode = '')
    {
        $settings = new {Gateway}SettingsBase();
        $mode = $this->mode = $mode ?: $settings->getMode();
        $this->baseUrl = $mode === 'live'
            ? 'https://api.{gateway}.com/v1/'
            : 'https://sandbox.{gateway}.com/v1/';
    }

    /** @return array|\WP_Error */
    public function get(string $endpoint, array $params = [])
    {
        $url = $this->baseUrl . $endpoint;
        if ($params) {
            $url = add_query_arg($params, $url);  // CRITICAL: use add_query_arg for GET params
        }
        return $this->request('GET', $url, []);
    }

    /** @return array|\WP_Error */
    public function post(string $endpoint, array $body, array $headers = [])
    {
        return $this->request('POST', $this->baseUrl . $endpoint, $body, $headers);
    }

    /** @return array|\WP_Error */
    public function delete(string $endpoint)
    {
        return $this->request('DELETE', $this->baseUrl . $endpoint, []);
    }

    /** @return array|\WP_Error */
    private function request(string $method, string $url, array $body, array $headers = [])
    {
        $settings = new {Gateway}SettingsBase();

        $args = [
            'method'  => $method,
            'timeout' => 30,
            'headers' => $headers + [
                'Authorization' => 'Bearer ' . $settings->getSecretKey($this->mode),
                'Content-Type'  => 'application/json', // or form-encoded + http_build_query(), per the gateway's docs
                'Accept'        => 'application/json',
                '{Gateway}-Version' => $this->apiVersion,
            ],
        ];

        if (!empty($body)) {
            $args['body'] = wp_json_encode($body);
        }

        $response = wp_remote_request($url, $args);

        if (is_wp_error($response)) {
            fluent_cart_add_log(
                __('{Gateway} API Error', '{text-domain}'),
                $response->get_error_message(),
                'error',
                ['log_type' => 'payment']
            );
            return $response;
        }

        $code = wp_remote_retrieve_response_code($response);
        $body = json_decode(wp_remote_retrieve_body($response), true);

        if ($code >= 400) {
            $message = Arr::get($body, 'error.message') ?? Arr::get($body, 'message') ?? 'Unknown error';
            fluent_cart_add_log(
                __('{Gateway} API Error', '{text-domain}'),
                'HTTP ' . $code . ': ' . $message,
                'error',
                ['log_type' => 'payment']
            );
            return new \WP_Error('{slug}_api_error', $message, ['status' => $code]);
        }

        // 204 / empty body: success only on endpoints documented to return no content.
        if (trim(wp_remote_retrieve_body($response)) === '') {
            return [];
        }

        // A non-empty 2xx that is not a JSON object is unreadable, never success.
        if (!is_array($body)) {
            return new \WP_Error('{slug}_invalid_response', __('Unreadable response from {Gateway}.', '{text-domain}'), ['status' => $code]);
        }

        return $body;
    }
}
```

---

## 6. One-Time Payment Processor

Sections 6–13 and 15–17 are **contracts, not code**. Each method lists what it receives, the
guards it must hold, what it returns, and the shipped method to read before writing it. Copy
behaviour from the cited method, never from memory. Line numbers rot: locate by the method name,
then confirm the line before citing it in a PR.

Citations: core = `fluent-cart/app/…`, pro = `fluent-cart-pro/app/…`. `Stripe/` means
`app/Modules/PaymentMethods/StripeGateway/`; `Mollie/`, `Paddle/`, `AuthNet/` mean the pro
`MollieGateway/`, `PaddleGateway/`, `AuthorizeDotNetGateway/` folders.

### Routing in `makePaymentFromPaymentInstance()`

1. `if ($paymentInstance->subscription && !$this->shouldChargeSubscriptionAsOneTime($paymentInstance))`
   → subscription path (Section 9). Otherwise → one-time path, **including** store-billed
   subscriptions (collection method `manual` / `system`). Core:
   `Core/AbstractPaymentGateway::shouldChargeSubscriptionAsOneTime()`. Read: `Stripe/Stripe.php::makePaymentFromPaymentInstance()`.
2. Return the checkout response shape core's JS reads (`resources/public/checkout/FluentCartCheckoutHandler.js::handleSuccessfulResponse()`):

   | Flow | Response |
   |---|---|
   | hosted redirect | `['status' => 'success', 'actionName' => 'redirect', 'payment_args' => ['checkout_url' => $url]]` |
   | SDK / on-page | `['status' => 'success', 'actionName' => 'custom', 'nextAction' => '{slug}', 'payment_args' => [...]]` → JS event `fluent_cart_payment_next_action_{slug}` |
   | finished server-side | `['status' => 'success', 'redirect_to' => $transaction->getSuccessUrl()]` |
   | failure | `WP_Error` (core `api/Checkout/CheckoutApi.php` marks the transaction failed and answers the shopper) |

   `getSuccessUrl()` lives on `OrderTransaction` (`app/Models/OrderTransaction.php::getSuccessUrl()`)
   and on the gateway (`AbstractPaymentGateway::getSuccessUrl($transaction, $args)`). Never call a
   helper the class does not define or inherit.

### `handleSinglePayment(PaymentInstance $paymentInstance)` — contract

- **Inputs:** `$paymentInstance->order`, `->transaction` (pending row core created), `->getIdempotencySeed()`.
- **Amount:** `$transaction->total` in cents, currency `$transaction->currency` (falls back to the
  order currency). Convert to the gateway's wire unit with its documented decimals (D-22). Read:
  `Stripe/Processor.php::handleSinglePayment()` (zero-decimal branch), `Mollie/MollieHelper::formatAmountForMollie()`.
- **Mode:** the transaction's `payment_mode`, never the store's current mode.
- **Idempotency key:** seed + a fingerprint of the charged material (amount, currency, payer).
  Read: `Stripe/Processor.php::handleSinglePayment()` (fingerprint built after the intent-args
  filter), `Mollie/MollieHelper::buildIdempotencyKey()`. Rules: HARDENING §2.
- **Existing remote object:** before creating, re-use or refuse the one already stamped on the
  transaction. Read: `Stripe/Processor.php::guardExistingPaymentIntent()`, `Mollie/MollieHelper::guardExistingMolliePayment()`.
- **Stamp what you sent:** persist the vendor id and the expected amount/currency on the
  transaction before returning, so confirmation can compare. Read: `Paddle/Processor.php::persistExpectedTransaction()`.
- **Returns:** a row of the table above.

### Idempotency — preventing duplicate vendor charge sessions

Distinct from the atomic confirmation guard in Section 7, which prevents double-finalizing a
race between confirmation and webhook. This is an earlier concern: preventing
`handleSinglePayment()` itself from minting a SECOND live payment session on the vendor's side
when Create-Payment is called twice for the same attempt (double click, network retry, browser
back+resubmit). See `IDEMPOTENCY.md`.

Check which case applies before writing the processor:

1. **Gateway has a native idempotency mechanism** (Stripe `Idempotency-Key` header, PayPal
   `PayPal-Request-Id`, Mollie/Square idempotency fields): send the key built above and let the
   gateway dedupe. Check the gateway's Create-Payment API docs for this before assuming it
   doesn't exist.
2. **No native mechanism** (e.g. bKash Tokenized Checkout): store the key, the vendor session id
   and a creation time on `$transaction->meta` when the session is first created, and look it up
   on a later call with the same key. This only stops a second create **after a response was
   recorded**; a create whose response was lost cannot be recovered this way. Say so in the PR.
   Expire the reuse well under the vendor's own session expiry.

Both cases matter for EVERY gateway. Section 7's atomic guard protects a different failure mode.

The seed's attempt counter advances only when core marks the transaction failed
(`app/Helpers/CheckoutProcessor.php`, existing transaction with `Status::PAYMENT_FAILED`). An
on-page decline that the gateway answers in the browser never reaches that path: the AJAX
confirmation (Section 7) must mark the transaction failed so the next submit gets a new key.

---

## 7. Confirmations Handler

One class per gateway. Every confirmation path (AJAX, return URL, webhook, resync) funnels into
one finalize method guarded as in Section 14 "Atomic guard".

### `confirmPayment(OrderTransaction $transaction, array $remote)` — contract

- **Lookup:** the transaction by our uuid stamped on the remote object, scoped to
  `payment_method = '{slug}'`. Never by vendor id alone.
- **Verify before writing:** remote status is a paid status for that object; remote amount and
  currency equal what was stamped in Section 6. A mismatch is a failure, not a success
  (HARDENING §1). Read: `Paddle/PaddleHelper::isExpectedCheckoutTransaction()`,
  `Mollie/Confirmations::chargeMatchesTransaction()`.
- **Malformed reply:** a 2xx with no status / id key is an error, never "succeeded".
- **Finalize:** under the per-transaction lock, re-read the row, update with the atomic guard,
  then run side effects (order sync, subscription activation, events) from the re-read row.
  A redelivery that finds the row already paid but the side effects unfinished must finish them.
  Read: `Stripe/Confirmations::confirmPaymentSuccessByCharge()` (re-read at the top, guarded
  update, side effects decided from the re-read row).
- **Authorized → captured:** if the gateway authorizes first, `authorized` is not terminal; the
  capture confirmation must be able to move it to `succeeded`. Read:
  `Mollie/Confirmations::authorizePaymentByCharge()`.
- **Decline:** mark the transaction failed (so the seed advances) and return the gateway message.
- **Returns:** `true`/the transaction, or `WP_Error`.

### SDK / AJAX pattern

Register the AJAX action in `boot()` (`fluent_cart_action_…` hooks are how core gateways do it;
read `Stripe/Confirmations::init()`). The handler verifies the transaction hash belongs to the
current checkout, re-fetches the payment from the gateway by id (never trusts the browser's
status), and calls `confirmPayment()`. Read: `Stripe/Confirmations::confirmStripePayment()`.

### Hosted-redirect confirmation (return URL pattern)

For gateways that redirect the customer's browser back after payment (PayPal, some Klarna
flows, bKash Tokenized Checkout). Before writing this, answer one question from the gateway's
own docs — it decides the whole architecture:

**Does the gateway ALSO send a true signed server-to-server webhook, independent of the
browser redirect?**

- **Yes (webhook exists)** — the webhook (Section 8) is the primary/authoritative confirmation
  path. The return-URL handler is a UX nicety only (land the customer on the receipt page) and
  MAY optionally also confirm for a snappier redirect, through the same guarded finalize so it
  can never race the webhook. Read: `Stripe/Confirmations::handleHostedReturn()`,
  `Mollie/Confirmations::handleHostedReturn()`.
- **No (redirect-back is the ONLY notification channel)** — there is no dashboard webhook to
  configure. Do NOT build a dedicated non-page IPN listener as the primary path; the browser
  redirect IS the notification. Point the vendor's callback/return URL AT THE RECEIPT PAGE
  itself and confirm from the `fluent_cart/before_render_redirect_page` hook (payload:
  `order_hash`, `trx_hash`, `method`, `is_receipt`). This is the bKash pattern.
  Keep a dedicated IPN/query-string listener route registered as a documented fallback entry
  point (some gateways let the callback URL be reconfigured later), but write the actual
  Execute/Query + finalize logic ONCE as shared `public static` methods so both the page-hook
  path and the listener route funnel through identical, atomically-guarded finalize logic.
- **Settings UI**: when there is no real webhook to configure, say so explicitly in the
  `webhook_info` field instead of showing a URL the merchant would paste into a dashboard field
  that doesn't exist for this gateway.

---

## 8. Webhook Handler

Entry: core calls `$gateway->handleIPN()` for `?fluent-cart=fct_payment_listener_ipn&method={slug}`
(`app/Hooks/Handlers/GlobalPaymentHandler::initIpnListener()`). Read:
`Stripe/Webhook/IPN.php::verifyAndProcess()`, `Paddle/Webhook/IPN.php::verifyAndProcess()`,
`Mollie/Webhook/MollieIPN.php::verifyAndProcess()`.

### `verifyAndProcess()` — contract, in order

1. **Raw body** `file_get_contents('php://input')`; headers from `$_SERVER`.
2. **Secret for the event's mode.** Pick the secret by the mode the event says it belongs to
   (livemode flag, or try test and live). An empty secret ⇒ reject (non-2xx, logged); never
   HMAC with `''`. Verification per TEMPLATES §5. No signature scheme ⇒ fetch the event back
   (HARDENING §3).
3. **Ownership gate:** resolve the entity to a local row by our uuid, else a stored vendor id,
   scoped to this gateway (`payment_method` on orders/transactions, `current_payment_method` on
   subscriptions). A subscription lookup with an empty vendor id is a
   miss, never a match. Read: `Paddle/PaddleHelper::getOrderFromWebhookData()`.
4. **Local row not there yet** (webhook beat the checkout response, or the sub row is not
   created) ⇒ non-2xx so the gateway retries. Never consume it with a 200 (Section 14).
5. **Claim** the event id atomically after verification (Section 14 "Webhook deduplication").
6. **Dispatch** by event type to handlers that exist in this class. Register only handlers you
   define. Typical set:

   | Event kind | Handler does | Read |
   |---|---|---|
   | payment paid | `confirmPayment()` (Section 7) | `Stripe/Webhook/IPN.php::handleChargeSucceeded()`, `Mollie/Webhook/MollieIPN.php::handlePaymentPaid()` |
   | payment failed | mark transaction failed via the guarded update | `Mollie/Webhook/MollieIPN.php::handlePaymentFailed()` |
   | refund | `Refund::createOrRecordRefund()` (Section 12) | `Stripe/Webhook/IPN.php::handleChargeRefunded()`, `Paddle/Webhook/IPN.php::handleAdjustmentCreated()` |
   | first subscription invoice | activation only, not a renewal | `Stripe/Webhook/Webhook.php::processAndInsertOrderByEvent()` (`billing_reason`) |
   | renewal invoice paid | `SubscriptionService::recordRenewalPayment()` | `Stripe/Webhook/Webhook.php::processSubscriptionRenewal()` |
   | renewal failed | `SubscriptionRenewalFailed` once per invoice | `Stripe/Webhook/IPN.php::handleInvoicePaymentFailed()`, `Mollie/Webhook/MollieIPN.php::handleSubscriptionPaymentFailed()` |
   | subscription updated / canceled | re-fetch the subscription, then `syncSubscriptionStates()` | `Stripe/Webhook/IPN.php::handleSubscriptionUpdated()`, `Paddle/Webhook/IPN.php::handleSubscriptionCanceled()` |

7. **Amounts in** are converted from the gateway's wire unit to cents with the currency's
   decimals (`Stripe/StripeHelper::toInternalAmount()`).
8. **Response codes** per Section 14.

---

## 9. Subscription Approach Decision Matrix

### When to use Native (Stripe / PayPal style)

Use **native** if the gateway:
- Has a first-class subscription/recurring API with its own ID
- Can accept a trial duration parameter
- Can accept a total billing cycles limit
- Fires invoice/charge webhook events for each renewal
- Manages the schedule server-side (no manual re-charge needed)

Native flow:
1. `makePaymentFromPaymentInstance` creates the gateway subscription object (includes trial/cycle params). Read: `Stripe/Processor.php::handleSubscription()`, `Paddle/Processor.php::handleSubscriptionPayment()`.
2. Gateway charges the customer on schedule, fires webhook per invoice
3. The **first** invoice activates the subscription; every later paid invoice → `SubscriptionService::recordRenewalPayment()`
4. `reSyncSubscriptionFromRemote()` pulls this subscription's invoices to fill gaps (Section 10)

### When to use Charge-First (Square / AuthNet / Mollie style)

Use **charge-first** if the gateway:
- Does NOT support trial days or total cycle limits in its subscription API
- Requires a separately stored card (card-on-file) for future charges
- Or: the native subscription object can't represent FluentCart's flexible pricing
- Or: the gateway is primarily a one-time payment gateway being extended

Charge-first flow:
1. JS tokenizes card → AJAX to Confirmations
2. If `transaction->total > 0`: charge immediately (first payment = signup fee + trial period price or normal first bill)
3. Create/get a reusable card token
4. Create subscription object (starting at next billing date)
5. If subscription creation fails → keep the payment, mark the order paid, write a retry marker; cron retries search-then-create (DECISIONS D-05–D-07). Never refund.
6. `vendor_subscription_id` written last, only after the remote create returned, under a lock (D-08)
7. Gateway fires invoice webhook per renewal cycle → `SubscriptionService::recordRenewalPayment()`

Read: `Mollie/MollieProcessor::handleSubscription()`, `Mollie/Confirmations::handleSubscriptionCreation()`,
`AuthNet/AuthorizeDotNetProcessor.php` (sync, then dispatch `SubscriptionActivated`).

### Charge-first: `handleSubscription()` — contract

- Runs only when `shouldChargeSubscriptionAsOneTime()` is false (Section 6).
- No remote call when the flow is SDK-driven: return the `actionName: custom` response (Section 6)
  with the transaction hash; the charge and the subscription create happen in Confirmations.
- The create in Confirmations follows D-05–D-08 and the last-installment guard: after the
  first charge, when `bill_times > 0`, remaining = `bill_times - calculateBillCount()`; remaining 0 ⇒
  create no remote subscription (`bill_times = 0` is unlimited, always create) (`Mollie/Confirmations::recordReactivationOnce()` / bill_times branch).

### Plan / product objects — contract

- Look up a stored plan id first (product meta via `$variation->product->getProductMeta()`;
  `ProductVariation` has no meta methods), keyed by mode + currency + amount + interval.
- Treat only the gateway's documented "not found" response as deletion. Any other read error is
  a failure: return it, never create a replacement.
- Creating a plan uses a key that changes when the plan's inputs change, never a permanent one.
- Read: `Stripe/Plan.php::getStripePricing()`, `Paddle/Product.php::createOrGetPaddleProduct()`.

---

## 10. AbstractSubscriptionModule Implementation

Class extends `Core/AbstractSubscriptionModule`. Read: `Stripe/StripeSubscriptions.php`,
`Mollie/MollieSubscriptions.php`, `Paddle/PaddleSubscriptions.php`.

### `reSyncSubscriptionFromRemote(Subscription $subscription)` — contract

- Bail with `WP_Error` unless `current_payment_method === '{slug}'` and a vendor id exists.
- **Mode** from the subscription's order (`$subscription->order->mode`), never the store mode.
- Fetch the subscription, then its invoices/payments **filtered by this subscription id** on the
  gateway side (`add_query_arg`), never all invoices.
- For each paid invoice: skip the one that is the initial transaction (native only; for charge-first
  every remote payment is a renewal, `Mollie/MollieSubscriptions.php`); match an existing local row by vendor
  charge id, including **pending** rows (a renewal placeholder), and pay it only when its amount
  and currency match; otherwise record a new renewal with `recordRenewalPayment()`. A record
  call that returns `WP_Error` makes the resync return that error.
- Finish with `syncSubscriptionStates()` using the mapped remote status and next billing date.
- Read: `Stripe/StripeSubscriptions.php::reSyncSubscriptionFromRemote()`, `Mollie/MollieSubscriptions.php::reSyncSubscriptionFromRemote()`.

### `cancel($vendorSubscriptionId, $args)` — contract

- Mode from `$args['mode']` (core passes the order's mode, `app/Models/Subscription.php::cancelRemoteSubscription()`).
- Honour `$args['effective_from']` (`immediately` vs period end) when the gateway supports both.
- Already canceled remotely ⇒ success. Returns local update fields (`status` mapped,
  `canceled_at` as GMT `Y-m-d H:i:s`) or `WP_Error`; core saves the array as is
  (`Subscription::cancelRemoteSubscription()`).
- Read: `Stripe/StripeSubscriptions.php::cancel()`, `Paddle/PaddleSubscriptions.php::cancel()`.

### Payment-method update / switch

Per-gateway capability methods default to `false` on `AbstractPaymentGateway`
(`canUpdateSubscriptionPaymentMethod`, `canSwitchSubscriptionPaymentMethod`,
`getSwitchableSubscriptionPaymentMethods`). Override only what the gateway supports. Read:
`Stripe/Stripe.php::canUpdateSubscriptionPaymentMethod()` and `::canSwitchSubscriptionPaymentMethod()`.

---

## 11. Helper Class

Static helpers only; no state, no remote calls from eligibility methods (HARDENING).

| Helper | Contract | Read |
|---|---|---|
| customer | Re-use a stored vendor customer id only after fetching it and confirming it can bill (not deleted, same mode); otherwise create. D-35. | `Stripe/StripeHelper::createOrGetStripeCustomer()`, `::getUsableStripeCustomer()` |
| subscription status | Explicit map of every documented status (Section 17); an unknown status maps to pending and is logged, never to active. Takes a subscription object, never an invoice. | `Stripe/StripeHelper::transformSubscriptionStatus()`, `Paddle/PaddleHelper::transformSubscriptionStatus()` |
| transaction status | Explicit map; unknown ⇒ pending. | `Mollie/MollieHelper::getCorrectTransactionStatus()`, `Paddle/PaddleHelper::transformTransactionStatus()` |
| update data | Subscription fields from the remote object (status, next billing date, vendor ids). | `Stripe/StripeHelper::getSubscriptionUpdateData()`, `Mollie/MollieHelper::getSubscriptionUpdateData()` |
| amounts | Cents ↔ wire unit by the currency's decimals. | `Stripe/StripeHelper::toInternalAmount()`, `Mollie/MollieHelper::formatAmountForMollie()` |
| dashboard links | Link built for the object's own mode (transaction `payment_mode`, subscription's order `mode`); no vendor id ⇒ the mode's dashboard base, never core's empty `$url`. | `Mollie/MollieHelper::getTransactionUrl()`, `::getSubscriptionUrl()` |

---

## 12. Refund Handler

Contract (same for every gateway, see `HARDENING.md` §4): `processRemoteRefund` only calls the
provider and returns the vendor refund id, or `WP_Error`. Core owns refund rows. Webhook
refunds go through `Refund::createOrRecordRefund()`. A refund that fails after it was
recorded is logged on the order, not reversed. Idempotency key per `HARDENING.md` §2: core's
`$args['idempotency_key']` when sent, else parent uuid + refunded total + amount + a claimed
attempt number, so two equal partial refunds get two keys and a retry after an unknown outcome
reuses its key. Known gap until core sends a key: an equal refund right after a timeout is
treated as that retry. Say so in the PR.

### `processRemoteRefund($transaction, $amount, $args)` — contract

- Mode from `$transaction->payment_mode`; amount converted to the wire unit by the transaction's
  currency.
- Return the vendor refund id **only** when the response has one and its status is not
  failed/rejected. A 2xx without an id, or a failed status, is `WP_Error`
  (core `app/Services/Payments/Refund.php` treats any non-error return as recorded).
- Read: `Stripe/StripeHelper::processRemoteRefund()`, `Mollie/MollieHelper::processRemoteRefund()`,
  `Paddle/PaddleHelper::processRemoteRefund()`.

### Refund webhook — contract

- Map the remote refund status (pending / succeeded / failed) to the transaction status and pass
  it to `Refund::createOrRecordRefund()`; never hardcode `refunded`. A later webhook moving a
  pending refund to failed goes through the same call, which core resolves.
- Read: `Paddle/Webhook/IPN.php::handleAdjustmentCreated()` and `::transformAdjustmentStatus()`,
  `Mollie/Webhook/MollieIPN.php::handlePaymentRefunded()`.

---

## 13. Frontend JS Pattern

Core renders the checkout form with `data-fluent-cart-checkout-page-checkout-form`
(`app/Services/Renderer/CheckoutRenderer.php`); never select it by an id. A gateway script hooks
two window events:

| Event | When | Read |
|---|---|---|
| `fluent_cart_load_payments_{slug}` | the method is selected; mount fields into the container in `e.detail`, use `e.detail.paymentLoader` to enable/disable the button | `resources/public/payment-methods/stripe-checkout.js`, `cod-checkout.js` |
| `fluent_cart_payment_next_action_{slug}` | server returned `actionName: custom`; `e.detail.response` carries `payment_args` | `FluentCartCheckoutHandler.js::handleSuccessfulResponse()` |

The script confirms with the SDK, then posts the result to the AJAX confirmation (Section 7) and
follows its `redirect_to`. A decline goes to the same AJAX endpoint so the server marks the
transaction failed. Strings through `window.fluentcart_checkout_vars` / `$t()`; no hardcoded copy.

---

## 14. Critical Rules — Never Violate

### Amounts
- FluentCart stores ALL amounts in **cents** (BIGINT). Convert for gateway, convert back when recording.
- Use `Helper::toCent()` for user-facing → DB. Use `Helper::toDecimal()` for display.
- Rounding reads `Money::getDecimals()`; the wire format uses `CurrenciesHelper::isZeroDecimal()` or the gateway's documented list (D-22). Never a hardcoded list.

### Subscription amounts
- ALWAYS use `$subscription->recurring_total` for plan price — NOT `$transaction->total`.
- `$transaction->total` is the first-payment amount (may include signup fee / trial pricing).
- These are different numbers.

### Order type
- `$order->type === Status::ORDER_TYPE_RENEWAL` means this is a renewal order (not initial).
- For renewals: find subscription by `$transaction->subscription_id`.
- For initial: find subscription by `Subscription::where('parent_order_id', $order->id)`.

### bill_count
- Use core `Subscription::calculateBillCount()` (counts succeeded charges, honours offset/deduction metas). Never `+1` by hand.
- $0 trial-start payments do not count.

### Atomic guard
- Every confirmation (AJAX handler, webhook handler) guards the update itself, under the per-transaction lock:
  ```php
  OrderTransaction::query()
      ->where('id', $transaction->id)
      ->whereNotIn('status', [
          Status::TRANSACTION_SUCCEEDED,
          Status::TRANSACTION_REFUNDED,
          Status::TRANSACTION_DISPUTE_LOST,
      ])
      ->update($data);
  ```
- Exclude every status a confirmation must not overwrite: succeeded, refunded, dispute_lost. Never
  `authorized`: the capture confirmation must move authorized → succeeded
  (Stripe `Confirmations::confirmPaymentSuccessByCharge()`, Mollie `Confirmations::authorizePaymentByCharge()`). Stripe's replay-safe update excludes only
  refunded and dispute_lost (`postPaymentStatuses()`) and decides side effects from the re-read row.

### Webhook deduplication
- Claim the event atomically: `add_option($key, '1', '', false)` (constant value). Never a
  transient — `get_transient`/`set_transient` is check-then-write and both concurrent
  deliveries pass.
- No TTL: an expiring guard lets every old event replay once per window.
- Claim after re-fetching the event from the provider, and release the claim
  (`delete_option`) if the guarded work throws. Details: `HARDENING.md` §3.

### Invoice filtering
- In `reSyncSubscriptionFromRemote()`, ALWAYS pass `subscription_id` (or equivalent) when querying invoices.
- Never pull all invoices and filter locally — you'll pollute other subscriptions' records.

### Subscription create fails after the charge (charge-first)
- Keep the money. The transaction succeeded, so the order is paid (D-05).
- Log code, detail, payment id and "attempt N of 5"; write a retry marker.
- Retry from `fluent_cart/scheduler/five_minutes_tasks`; each retry searches the gateway and adopts before creating. After the last attempt, one search-only check, then a terminal marker and an admin log (D-06).
- A failed search retries later; it never creates or refunds (D-07).
- Never auto-refund. Reference: Square `SquareSubscriptionSetup`.

### Secrets
- Keep an explicit map of the secret fields (secret keys, webhook secrets) and encrypt those with `Helper::encryptKey()` in `beforeSettingsUpdate()`.
- Decrypt only those fields with `Helper::decryptKey()`; it returns `false` on a plaintext value that is valid base64 (HARDENING §7).
- NEVER store raw secrets.

### Logging
- Call `fluent_cart_add_log()` at: payment creation, payment confirmation, subscription creation, webhook receipt, refund, any error.
- Use `['module_name' => 'order'|'subscription', 'module_id' => $id]` context.
- Error logs: `'error'` status. Info: `'info'`. Debug: `'debug'`.

### $0 trial auth token marked as failed
- Some gateways charge $0 and immediately refund it as a card verification step.
- This arrives as status `refunded` — which maps to `TRANSACTION_REFUNDED` (looks like failure).
- Guard: `if ($gatewayStatus === 'refunded' && $transaction->total <= 0) → treat as SUCCEEDED, amount = 0`

### SubscriptionActivated event on renewals
- `SubscriptionActivated` must only fire on initial activation, never on renewal.
- Guard: `if ($order->type === Status::ORDER_TYPE_RENEWAL) { // don't dispatch }`
- Also guard against duplicate dispatch: only fire when status actually transitions to active/trialing.

### GET request query params
- Build GET URLs with `add_query_arg($params, $url)`, not hand-concatenated `?` + `http_build_query()`.
- Critical for invoice filtering: if params are dropped, you get ALL invoices not filtered by subscription.

### API version lock
- Pin the gateway API version the way the gateway does: a version header (Stripe-style) or the URL path (PayPal, Mollie `v2/`).

### Webhook response codes
- Return 200 for events this store will never process (wrong payment method, unsupported
  event type, another store's entity). Log the skip reason.
- Return non-2xx when the local subscription or order is not found *yet*: a renewal can land
  before the sub row exists or inside an uncommitted transaction. A 200 there loses the
  renewal, since the gateway never retries.
- Duplicate or already-claimed event ⇒ 200. Reserve a non-2xx only for "could not confirm
  this event at all" (signature and re-fetch both failed) or a thrown handler whose claim
  was released, so the redelivery can do the work.

---

## 15. Native Subscription — Trial, Addon & Cycle Patterns

Understand your gateway's model before writing trial/addon logic. Never guess.

### Dates and anchors — contract

- **Anchor every date on a stable point**, not `time()`: the charge transaction's `created_at`.
  A retried create must send a byte-identical body, or a gateway that checks idempotency-key
  parameters rejects it. Read: `Stripe/Processor.php::handleSubscription()` (`trial_end` anchored
  on `$paymentInstance->transaction->created_at`, falling back to now only when the anchor is past).
- **Intervals are calendar intervals**, never `PaymentHelper::getIntervalDays() * DAY_IN_SECONDS`
  (a "month" of 30 days drifts). Use `app/Services/Payments/SubscriptionHelper::addBillingInterval()`.

### Pattern A: Separate trial parameter (Stripe-style)

Gateway accepts a trial on the subscription object (`trial_period_days` / `trial_end`). Send it from
`$subscription->trial_days` with the anchor above.

### Pattern B: Delayed start + one-time addon (Razorpay / similar)

Gateway has no trial parameter; the trial is a delayed `start_at`, and a different first amount
(signup fee, coupon) is a one-time addon charge.

| Case | `start_at` | Addon | `total_count` |
|---|---|---|---|
| no trial, first = recurring | gateway default | none | `bill_times` |
| trial, `transaction->total` = 0 | anchor + trial (calendar) | none | `bill_times` |
| real trial with a charge (signup fee) | anchor + trial | the signup fee | `bill_times` — the fee is **not** a cycle |
| no trial, first ≠ recurring (coupon, first-period price) | anchor + one interval | first amount | `bill_times - 1` — the addon **is** the first cycle |

Core's cycle counting decides the "is it a cycle" question: a real trial with a charge sets
`billed_cycles_deduction` (`app/Helpers/CheckoutProcessor.php::syncInitialCycleCounting()`), and
`app/Models/Subscription.php::calculateBillCount()` subtracts it. The remote `total_count` must
agree with that, or the gateway bills one cycle short.

### Unlimited subscriptions — cycle count table

Gateways that require `total_count` (can't pass 0 = unlimited) need a large ceiling value (~10 years):

| Interval | Ceiling |
|---|---|
| daily | 3650 |
| weekly | 520 |
| monthly | 120 |
| quarterly | 40 |
| half_yearly | 20 |
| yearly | 10 |

Use `bill_times > 0 ? bill_times : ceiling`.

For **renewals / reactivations** use `$subscription->getRequiredBillTimes()` — remaining cycles after
the billed count. `0` = unlimited. `-1` = already completed: bail out, create nothing.

---

## 16. Renewal Subscription — Tracking & Old IDs

When a canceled/expired subscription is **reactivated**, a new remote subscription object replaces
the old one. Before overwriting `vendor_subscription_id`, append the old id to the
`old_subscriptions` subscription meta (entries carry the old vendor id and when/why it was
replaced). Read: `Stripe/SubscriptionsManager::addOldSubscriptionMeta()`; pro PayPal and Paddle
`SubscriptionsManager` write the same key. Write the new vendor id last, under the subscription's
lock (DECISIONS D-08).

---

## 17. Extended Subscription Status Map

Map every status the gateway documents for its **subscription** object (not its payment or invoice
object) to a `Status::SUBSCRIPTION_*` constant (`app/Helpers/Status.php`):

| Gateway meaning | FluentCart |
|---|---|
| active | `SUBSCRIPTION_ACTIVE` |
| trialing / trial | `SUBSCRIPTION_TRIALING` |
| created / pending / awaiting first charge | `SUBSCRIPTION_PENDING` (or `SUBSCRIPTION_AUTHENTICATED` / `SUBSCRIPTION_CREATED` where they fit) |
| incomplete (first payment not done) | `SUBSCRIPTION_INTENDED` |
| past_due / halted / retrying | `SUBSCRIPTION_PAST_DUE` or `SUBSCRIPTION_FAILING` per the gateway's dunning |
| paused | `SUBSCRIPTION_PAUSED` |
| canceled / cancelled | `SUBSCRIPTION_CANCELED` |
| completed (all cycles billed) | `SUBSCRIPTION_COMPLETED` |
| expired / unpaid after dunning | `SUBSCRIPTION_EXPIRED` |

An unmapped status is never active: map it to `SUBSCRIPTION_PENDING` and log it. "Card verified,
not yet charged" is not active either. Read: `Paddle/PaddleHelper::transformSubscriptionStatus()`,
`Stripe/StripeHelper::transformSubscriptionStatus()`.

### Next billing date

Read the gateway's documented next-billing field for that object; convert a Unix timestamp or ISO
string to GMT `Y-m-d H:i:s`. Without one, compute it with
`app/Services/Payments/SubscriptionHelper::getNextBillingDate()`. Never copy a field the docs do not
define for the subscription's state (a failed renewal may leave it stale; rules/validation-traceability).

---

## 18. Core APIs — Reuse, Don't Rebuild

Check this table before writing any helper (DECISIONS D-02). Locate by symbol; line numbers rot.

| Need | Core API |
|---|---|
| Per-attempt idempotency seed | `PaymentInstance::getIdempotencySeed()` (1.5.3; the Section 1 bootstrap gate) |
| Bill count (offset/deduction metas) | `Subscription::calculateBillCount()`; metas written by `CheckoutProcessor::syncInitialCycleCounting()` (1.5.3) |
| Status sync + lifecycle events | `SubscriptionService::syncSubscriptionStates()` (never dispatches `SubscriptionActivated`) |
| Webhook renewal, deduped under `GET_LOCK` | `SubscriptionService::recordRenewalPayment()` (1.3.0) |
| Renewal paid (idempotent, store-managed) | `RenewalService::handleRenewalPaid` (1.6.0) |
| Pending → paid order sync | `StatusHelper::syncOrderStatuses` (1.3.0) |
| Remote cancel at end of term | `SubscriptionEOT::beforeDispatch()` → `Subscription::cancelRemoteSubscription` |
| Calendar-month intervals | `SubscriptionHelper::addBillingInterval` (gate: 1.6.2, `method_exists`) |
| Simulated trial days | `Helper::calculateAdjustedTrialDaysForInterval` (1.3.6) |
| Trial loophole guard | `SubscriptionHelper::checkTrailDaysLoopHole` (1.3.0) |
| Collection method at checkout | `SubscriptionManagementMode::resolveCollectionMethodFor` (1.6.0) |
| Retry / repair sweep | hook `fluent_cart/scheduler/five_minutes_tasks` |
| Switch / update gates | `Subscription::usesRenewalEngine` (1.6.0); `hasPaidDaysLeft`, `paymentMethodChangeTrialDays`, `lockPaymentMethodSwitch` (develop, unreleased) |
| Gateway capability | `AbstractPaymentGateway::has()`; `canUpdateSubscriptionPaymentMethod`, `canSwitchSubscriptionPaymentMethod`, `getSwitchableSubscriptionPaymentMethods` (develop, unreleased) |
| Old-sub cancel after switch | `Subscription::cancelReplacedVendorSubscription` (develop, unreleased) |
| System card swap | Stripe `UpdateCustomerPaymentMethod::updateSystemPaymentMethod` (private, pattern only), `SystemChargeService::clearFailureState` (1.6.0) |
| Webhook refund recording | `Refund::createOrRecordRefund` (1.3.0; matches, adopts or creates) |
| Pending refund reservation | `OrderTransaction::pendingRefundTotal` (develop, unreleased), `getMaxRefundableAmount` (1.3.0) |
| Due / refund totals | `Order::netAmount()` (1.6.4; refund/captured comparisons only), `OrderItem::chargedTotal` (2.3.0) |
| Amounts | `Helper::toCent` / `toDecimal`, `roundCent` (1.6.1), `Money::getDecimals` / `roundIfZeroDecimal` (2.0.0), `CurrenciesHelper::isZeroDecimal` (wire) |
| Renewal address meta | `AddressHelper::copyOrderAddressMeta` (1.6.2) |
| Secrets | `Helper::encryptKey` / `decryptKey` (only fields you encrypted) |
| Data backfill | `database/DataBackfills.php` (`runKeysetChunks` 2.0.0, `markCompleted` 1.5.3; core only) |
| Renewal-failed event | `SubscriptionRenewalFailed` (1.6.1, `class_exists`) |

Versions are the first release tag that ships the method. Addon minimum core is 1.5.3 (Section 1 bootstrap gate, the seed's first release): `method_exists` (or raise the addon's minimum) before calling anything newer. "develop, unreleased" means no shipped core has it: an addon must gate it and keep a fallback. Core 1.5.3–1.6.4 wipes
transaction meta on resubmit; 1.6.5 keeps it. On the older range a vendor id stamped in meta is gone after a resubmit, so the
existing-remote-object guard (Section 6) cannot see it: the gateway's idempotency key is the only protection there.

## 19. Gateway facts from shipped gateways

Facts gathered while building Square, the Stripe/PayPal switch and the importers. Source tags
in brackets. Where this disagrees with DECISIONS or HARDENING, those win.

**Square (charge-first)**
- Checkout init (`SquareSubscriptionProcessor::handleInitialSubscription`) makes no API call.
  The charge runs in AJAX `processSquarePayment` / `SquareConfirmations::processSubscription`
  via `chargeFromNonce`. A $0 trial only stores the card [B1].
- No PaymentIntent: CreatePayment needs a `source_id` token, delayed capture (7 days) still
  needs it, Checkout API is a hosted redirect [B1].
- Sub API limits: no signup fee, no one-time line, no first-only discount, no shipping;
  `price_override_money` static only; phases immutable; trial = 100%-discount phase; tax is a
  flat `tax_percentage`. Only a plain sub and a fee-less trial work sub-first [B1].
- Create retry: MAX 5, DELAYS [600, 3600, 14400, 43200, 3600] (≈17h), then one search-only
  final check that adopts, never creates; bump attempts to MAX+1 first. `stop()` writes a
  terminal marker; `finalize()` returns created|adopted|retry|stopped|busy|not_due|skipped.
  Runs on `fluent_cart/scheduler/five_minutes_tasks` as a marker sweep [PR #33].
- Retry search: `subscriptions/search` by customer + location, match card_id;
  ACTIVE/PENDING/PAUSED adopt, CANCELED/DEACTIVATED/COMPLETED stop with
  `square_subscription_ended`. A search error is never a create failure [PR #33].
- Sandbox idempotency (2026-11-04): same key + same body returns the original (declines
  cached); different body = IDEMPOTENCY_KEY_REUSED; decline + new token = KEY_REUSED; a 404
  bogus token binds the key, a currency 400 does not; key max 45 chars; nonces
  `cnon:card-nonce-ok` / `declined` / `rejected-cvv`; sandbox USD only [B2].
- Keys: sub `sq_sub_`+md5(subUuid_card_plan_startDate); recovery md5(uuid_cardId); card save
  `sq_card_pay_`+md5(txnUuid_paymentId); charge `fct_sq_chg_` via `createOncePerAttempt` [A, B1].
- Calendar months (31 Jan → 28 Feb): `SubscriptionHelper::addBillingInterval` [PR #38].
- Validate gateway replies with `withObject` [PR #30]. `inv:` ids contain a colon.

**Other charge-first precedents**
- Mollie: `maybeRecoverMissingSubscription()` on every already-succeeded hit, guarded by empty
  vendor sub id, `collection_method === 'automatic'`, mandate id, DB mutex; no scheduler; own
  bill-count query (counts PENDING); `MollieSubscriptions::cancel()` fails after reactivation.
- Authorize.Net: `authorize_arb_retry` marker on the same 5-min hook (<=20 markers, 90s first
  wait), 12 tries, then "Manual Action Required" and marker deleted; transient lock is
  check-then-write. Dispatches `SubscriptionActivated` before `syncOrderStatuses`
  (`AuthorizeDotNetProcessor.php:499-522`). Start date uses flat `getIntervalDays()` while ARB
  uses months: drifts 1-2 days.
- Airwallex: `recoverSubscriptionSetup`, `airwallex_setup_pending` marker before remote calls,
  per-sub lock, webhook 500 on failure.
- First-payment math: `initialAmount = signup_fee + addon + order.fee_total`;
  `convertToSubscriptionFormat` (CheckoutProcessor) turns a discounted first cycle into a
  simulated trial; first-order coupon splits pro rata; recurring discount only when
  `conditions.is_recurring == 'yes'` [C].
- Simulated trial: `trial_days` = real trial + one period in flat days
  (`Helper::calculateAdjustedTrialDaysForInterval`, `is_trial_days_simulated`). Real trial
  starts after the trial, simulated after one period. Not fixed in Square or Authorize.Net.

**QR checkout (WeChat Pay)**
- Processor returns `nextAction: 'wechat_pay'`; modal polls the addon status endpoint every
  3s; endpoint reads local status and queries the gateway at most once per 5s per txn; reuse
  stored `code_url` until expiry, then close the remote order and issue a new one.
- CNY only, live only, no sandbox; notify URL cannot carry query params. Refunds through
  `Refund::createOrRecordRefund()` with the vendor refund id; `REFUND.SUCCESS` finalizes,
  `ABNORMAL/CLOSED` = note only. Uses `manual_subscription`.

**Stripe**
- `plan` is documented contract for API 2025-02-24.acacia. Subscriptions API has no
  `trial_end` minimum (Checkout's 48h does not apply).
- Switch = one request (SetupIntent, then `default_incomplete` + `trial_end`). Webhook books
  only when `current_payment_method === 'stripe'`. Never saves a pending refund (`charge.refunded`
  hard-codes refunded).
- Gaps from code, not reproduced: stale `recurring_tax_total`; dashboard coupon makes
  `plan.amount` pre-discount; `always_invoice` proration counted as a renewal; multi-item subs
  get no `plan`.

**PayPal**
- Sub statuses: APPROVAL_PENDING, APPROVED, ACTIVE, SUSPENDED, CANCELLED, EXPIRED. APPROVED =
  confirmed: map APPROVED → ACTIVE before `getCorrectSubscriptionStatus`.
- Saved as `trialing` (Processor.php:806); a failed payment never changes that status.
- Update = cancel + create. Switch = two steps (plan, approve, confirm). Day-count trial, cap 365.
- `canReactivate()` must accept active or trialing; widening it on renewal day can race
  PayPal's own charge (open).

**Importers (Fluent Forms → FluentCart)**
- FF installments end at Stripe via `cancel_at`, so imported installment subs need no remote
  cancel. Gateway account is source of truth: adopt by `vendor_subscription_id`.
- Imported refund row: type refund, status refunded, `meta.parent_id` = charge txn id,
  `vendor_charge_id` '' so a webhook can adopt it; item `refund_total` capped at
  `OrderItem::chargedTotal` (tax included).
- `Customer::primary_shipping_address` needs `is_primary = 1`; resolve customer by `user_id`
  then email. Signup fee = `signup_fee` child line linked by `line_meta.parent_item_id`.

**Refunds**
- Core flow: `Refund::processRefund` → `validateRefundAmount` → `netPaidAmount` →
  `refundOnGateway`; 2.3.0 added `insertOrAdoptRefundRow`, `refundIdAlreadyRecordedError`,
  `withOrderRefundLock`.
- Only Mollie and Mercado Pago read the remote remaining amount. Stripe, PayPal and
  Authorize.Net never save a pending refund; pending rows come from webhooks.
- Pending refund reserves against the charge at once (`OrderTransaction::pendingRefundTotal()`,
  `getMaxRefundableAmount`); overflow flagged `exceeds_charge` + order-log warning [PR #3471].
- Core `insertReportedRefund` counts a refund only when status REFUNDED.

**Bill count and collection method**
- `Subscription::calculateBillCount()` = SUCCEEDED txns with total > 0 + (count-1) per
  `early_payment_history` + `billed_cycles_offset` - `billed_cycles_deduction`. Needs
  `OrderTransaction.subscription_id`. Never hand-add +1. Every resync/renewal overwrites
  `bill_count`; imported counts live in the two metas.
- `CheckoutProcessor::syncInitialCycleCounting()` writes deduction=1 for a real trial with
  fee, offset=1 for a $0 simulated trial, only when `bill_times > 0`. Unlimited plans with
  trial + fee count the fee as a cycle (policy, left).
- Survey: Stripe, PayPal, Authorize.Net, Paddle, Airwallex use core; Mollie and Flutterwave run
  own queries; Paystack, Razorpay, Mercado Pago do not write it until the first renewal sync.
- Collection method: store-managed → `system` with `system_subscription`, else `manual`;
  gateway-managed → `automatic` with `subscriptions`, else `manual`
  (`SubscriptionManagementMode::resolveCollectionMethodFor`, filter
  `fluent_cart/subscription_collection_method_{gateway}`). Store-billed
  (`isStoreBilled` / `shouldChargeSubscriptionAsOneTime`, 1.6.0) skips the vendor sub.
- Action matrix via `usesRenewalEngine()`: pause store-only; resume store local, gateway only
  PayPal/Paddle; admin reactivate store-only; edit details / renew now / skip store-only.
- Dead gateway methods: PayPal `SubscriptionManager::pauseSubscription/resumeSubscription`,
  `AbstractSubscriptionModule::pause/resume/reactivateSubscription`, Paddle pause/reactivate,
  AuthNet reactivate. Live path is `$gateway->subscriptions->pause()/resume()`.
- Cancel at period end before re-subscribing through FC; a mid-period cancel double-charges.
- Card update on a system sub whose `vendor_subscription_id` is a Woo id fails "No such
  subscription" (core `isSystem()` first recommended; undecided).
- Renewals copy company/VAT/reg id since 1.6.2 (`AddressHelper::copyOrderAddressMeta`);
  gateway-webhook renewals copy only `tax_id`.

**Testing**
- GET_LOCK is connection-scoped and re-entrant: tests need a second mysqli connection.
- Integration run: `FCT_TEST_DB_ALLOW="localhost:fct_test_DB" node tests/codeception/bin/run-suite.mjs Integration Modules/PaymentMethods/<File>.php`.
- PayPal webhook tests: filter `fluent_cart/payments/paypal/verify_webhook` false +
  `(new IPN())->init()` (handler fires twice).
- A changed route/controller line ⇒ re-pin `tests/wp-cli/inventories/public.php` with `@@`
  placeholders.
- Square SDK init timeout causes: sandbox app/location mismatch, CSP (needs squarecdn /
  pci-connect), ad blocker, slow network. SCA `verification_token` is never read by PHP.
- Method names `count()` / `fail()` clash with PHPUnit.
