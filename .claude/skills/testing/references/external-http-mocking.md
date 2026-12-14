# Mocking External HTTP

Functional tests must never hit real payment gateways or external APIs. WordPress exposes a single filter — `pre_http_request` — that intercepts every outgoing HTTP request made through `wp_remote_*`. Returning a non-`false` value short-circuits the real request.

This is the canonical pattern. It's preferred over hand-rolled mocks because every gateway in FluentCart routes through `wp_remote_post` / `wp_remote_get` eventually, so one filter intercepts them all.

The pure-test-file rule (test files carry test methods, the suite's
lifecycle hooks — `_before`/`_after` here, `setUp()`/`tearDown()` in PHPUnit
suites — and logic-free `@dataProvider` methods only; no properties, no
private helpers) puts the mock builder in a reusable
trait under `tests/codeception/Support/Traits/`; the Cest just `use`s it and calls
install/remove from its lifecycle methods.

## Pattern

The trait — `tests/codeception/Support/Traits/MocksStripeHttp.php`:

```php
<?php

namespace Tests\Support\Traits;

trait MocksStripeHttp
{
    /** @var callable|null */
    private $stripeHttpFilter;

    protected function installStripeHttpMock(): void
    {
        $this->stripeHttpFilter = function ($preempt, $args, $url) {
            if (strpos($url, 'api.stripe.com') === false) {
                return $preempt; // let other hosts through unchanged
            }

            // Route by endpoint
            if (strpos($url, '/v1/payment_intents') !== false) {
                return [
                    'response' => ['code' => 200, 'message' => 'OK'],
                    'body'     => wp_json_encode([
                        'id'             => 'pi_test_123',
                        'client_secret'  => 'pi_test_123_secret',
                        'status'         => 'requires_confirmation',
                        'amount'         => 1234,
                        'currency'       => 'usd',
                    ]),
                    'headers'  => [],
                    'cookies'  => [],
                ];
            }

            if (strpos($url, '/v1/refunds') !== false) {
                return [
                    'response' => ['code' => 200, 'message' => 'OK'],
                    'body'     => wp_json_encode(['id' => 're_test_123', 'status' => 'succeeded']),
                    'headers'  => [],
                    'cookies'  => [],
                ];
            }

            // Unknown Stripe endpoint hit during a test — fail loudly so we add a mock.
            return [
                'response' => ['code' => 599, 'message' => 'UNMOCKED'],
                'body'     => wp_json_encode(['error' => 'unmocked endpoint: ' . $url]),
                'headers'  => [],
                'cookies'  => [],
            ];
        };

        add_filter('pre_http_request', $this->stripeHttpFilter, 10, 3);
    }

    protected function removeStripeHttpMock(): void
    {
        if ($this->stripeHttpFilter) {
            remove_filter('pre_http_request', $this->stripeHttpFilter, 10);
            $this->stripeHttpFilter = null;
        }
    }
}
```

The Cest — pure, lifecycle only:

```php
<?php

namespace Tests\Functional\Frontend\Payment;

use Tests\Support\FunctionalTester;
use Tests\Support\Traits\MocksStripeHttp;

class StripeCheckoutCest
{
    use MocksStripeHttp;

    public function _before(FunctionalTester $I): void
    {
        $I->resetFluentCartTables();
        $this->installStripeHttpMock();
    }

    public function _after(FunctionalTester $I): void
    {
        $this->removeStripeHttpMock();
    }

    // ... test methods only from here down ...
}
```

## Why "fail loudly" on unmocked endpoints

Returning `false` for an unmocked URL would let the real request through. A test that silently hits the live Stripe API on CI is worse than one that fails — it can leak state into the gateway dashboard. Returning a 599 with `UNMOCKED` makes the failure obvious in test output and forces a mock to be added.

## Webhooks

Inbound webhooks from gateways aren't outgoing HTTP — they're inbound REST requests to `/fluent-cart/v2/webhook/<provider>`. Test them by dispatching directly via `$I->post()`, the same way you test any other endpoint:

```php
[$status, $body] = $I->post('/fluent-cart/v2/webhook/stripe', [
    'id'   => 'evt_test_001',
    'type' => 'payment_intent.succeeded',
    'data' => ['object' => ['id' => 'pi_test_123', 'amount' => 1234]],
]);
$I->seeResponseCodeIs(200);
```

For idempotency, dispatch the same payload twice and assert only one `fct_order_transactions` row.

## Signature verification

Webhook endpoints typically verify a signature header. Two options:

1. **Compute the real signature** in the test using the same secret stored in test options. Cleanest, exercises the verifier code path.
2. **Stub the verifier** via a filter the gateway exposes for testability. Use only if option 1 is impractical.

Option 1 is preferred because it catches verifier regressions, which are a frequent source of "webhook dropped silently" bugs in production.

## Other clients

If a gateway uses a non-WordPress HTTP client (Guzzle directly, cURL handles), the `pre_http_request` filter won't catch it. In that case, inject a fake client at the service container level:

```php
\FluentCart\App\App::getInstance()->instance(
    \FluentCart\App\Modules\PaymentMethods\Stripe\StripeClient::class,
    new FakeStripeClient()
);
```

The fake should expose the same public methods as the real client, returning canned responses. Place it in `tests/codeception/Support/Doubles/`.
