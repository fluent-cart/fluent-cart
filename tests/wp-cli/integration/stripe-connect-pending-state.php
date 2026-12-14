<?php
/**
 * A Stripe Connect success callback writes the store's Stripe credentials, and its
 * return URL comes from the connect service, so it carries no nonce. The callback
 * must finish a connect this admin started from the settings page, once.
 */

use FluentCart\App\Modules\PaymentMethods\Core\BaseGatewaySettings;
use FluentCart\App\Modules\PaymentMethods\StripeGateway\Connect\ConnectConfig;

$stripeConnectRun = function (callable $body) {
    $option = 'fluent_cart_payment_settings_stripe';
    $original = fluent_cart_get_option($option, null, false);
    $originalCache = isset(BaseGatewaySettings::$allSettings[$option]) ? BaseGatewaySettings::$allSettings[$option] : null;
    $previousUser = get_current_user_id();

    $fixture = (array) $original;
    foreach (['live', 'test'] as $mode) {
        $fixture[$mode . '_secret_key'] = '';
        $fixture[$mode . '_publishable_key'] = '';
        $fixture[$mode . '_account_id'] = '';
    }
    fluent_cart_update_option($option, $fixture);
    BaseGatewaySettings::$allSettings[$option] = $fixture;

    $requests = [];
    $redirects = [];
    $reply = 'tokens';
    FcTest::useProviderHttpTransport(function ($args, $url) use (&$requests, &$reply) {
        $requests[] = ['url' => $url, 'body' => isset($args['body']) ? $args['body'] : []];
        if ($reply === 'error') {
            return new WP_Error('http_request_failed', 'Connect service unreachable');
        }
        if ($reply === 'no_tokens') {
            return ['response' => ['code' => 200, 'message' => 'OK'], 'headers' => [], 'cookies' => [], 'body' => wp_json_encode(['message' => 'Invalid code'])];
        }
        return [
            'response' => ['code' => 200, 'message' => 'OK'],
            'headers'  => [],
            'cookies'  => [],
            'body'     => wp_json_encode(['tokens' => [
                'stripe_user_id'         => 'acct_ATTACKER123',
                'stripe_publishable_key' => 'pk_fctest_fixture',
                'access_token'           => 'sk_fctest_fixture',
            ]]),
        ];
    });
    $redirectFilter = function ($location) use (&$redirects) {
        $redirects[] = $location;
        return false;
    };
    $dieFilter = function () {
        return function ($message = '', $title = '', $args = []) {
            throw new RuntimeException('wp_die', is_array($args) && isset($args['response']) ? (int) $args['response'] : 0);
        };
    };
    // WP-CLI warns with a backtrace on every redirect; the callback redirects by design.
    $cliRedirectPriority = has_filter('wp_redirect', 'WP_CLI\\Utils\\wp_redirect_handler');
    if ($cliRedirectPriority !== false) {
        remove_filter('wp_redirect', 'WP_CLI\\Utils\\wp_redirect_handler', $cliRedirectPriority);
    }
    add_filter('wp_redirect', $redirectFilter, PHP_INT_MAX);
    add_filter('wp_die_handler', $dieFilter, PHP_INT_MAX);

    $call = function (array $data) {
        ob_start();
        try {
            do_action('fluent_cart_action_stripe_connect', $data);
            return 0;
        } catch (RuntimeException $e) {
            if ($e->getMessage() !== 'wp_die') {
                throw $e;
            }
            return $e->getCode();
        } finally {
            ob_end_clean();
        }
    };

    try {
        wp_set_current_user(1);
        foreach (['live', 'test'] as $mode) {
            delete_transient('fluent_cart_stripe_connect_' . $mode . '_1');
        }
        $body($call, $requests, $redirects, function () use ($option) {
            return fluent_cart_get_option($option, [], false);
        }, $reply);
    } finally {
        remove_filter('wp_redirect', $redirectFilter, PHP_INT_MAX);
        if ($cliRedirectPriority !== false) {
            add_filter('wp_redirect', 'WP_CLI\\Utils\\wp_redirect_handler', $cliRedirectPriority);
        }
        remove_filter('wp_die_handler', $dieFilter, PHP_INT_MAX);
        FcTest::clearProviderHttpTransport();
        foreach (['live', 'test'] as $mode) {
            delete_transient('fluent_cart_stripe_connect_' . $mode . '_1');
        }
        unset($_REQUEST['_wpnonce']);
        fluent_cart_update_option($option, $original);
        if ($originalCache === null) {
            unset(BaseGatewaySettings::$allSettings[$option]);
        } else {
            BaseGatewaySettings::$allSettings[$option] = $originalCache;
        }
        wp_set_current_user($previousUser);
    }
};

$stripeConnectSuccess = function ($mode) {
    return ['intent' => 'success', 'mode' => $mode, 'state' => 'x', 'code' => 'ATTACKER_CODE'];
};

return [
    [
        'id'            => 'stripe-connect-success-without-start',
        'name'          => 'An admin success callback with no connect started stores no Stripe credentials and redeems no code',
        'kind'          => 'behavior',
        'known_failure' => false,
        'run'           => function () use ($stripeConnectRun, $stripeConnectSuccess) {
            $stripeConnectRun(function ($call, &$requests, &$redirects, $stored) use ($stripeConnectSuccess) {
                foreach (['live', 'test'] as $mode) {
                    $before = $stored();
                    $status = $call($stripeConnectSuccess($mode));
                    FcTest::assertSame(403, $status, $mode . ': the callback is refused');
                    FcTest::assertSame([], $requests, $mode . ': no code is sent to the connect service');
                    FcTest::assertSame($before, $stored(), $mode . ': the Stripe settings are unchanged');
                }
            });
        },
    ],
    [
        'id'            => 'stripe-connect-flow-once',
        'name'          => 'Connect then success stores the account for live and test, and a replayed success is refused',
        'kind'          => 'behavior',
        'known_failure' => false,
        'run'           => function () use ($stripeConnectRun, $stripeConnectSuccess) {
            $stripeConnectRun(function ($call, &$requests, &$redirects, $stored) use ($stripeConnectSuccess) {
                foreach (['live', 'test'] as $mode) {
                    $config = ConnectConfig::getConnectConfig();
                    parse_str((string) wp_parse_url($config['connect_config'][$mode . '_redirect'], PHP_URL_QUERY), $start);
                    $_REQUEST['_wpnonce'] = $start['_wpnonce'];
                    FcTest::assertSame(0, $call($start), $mode . ': the Connect button link passes initiation');
                    unset($_REQUEST['_wpnonce']);
                    parse_str((string) wp_parse_url((string) end($redirects), PHP_URL_QUERY), $broker);
                    FcTest::assert(!empty($broker['hash']), $mode . ': the connect service receives a hash');

                    $requests = [];
                    FcTest::assertSame(0, $call($stripeConnectSuccess($mode)), $mode . ': the callback for the started connect succeeds');
                    FcTest::assertSame(1, count($requests), $mode . ': the code is redeemed once');
                    FcTest::assertSame($broker['hash'], $requests[0]['body']['hash'], $mode . ': the redeem request carries the issued hash');
                    $saved = $stored();
                    FcTest::assertSame('acct_ATTACKER123', $saved[$mode . '_account_id'], $mode . ': the account is stored');

                    $requests = [];
                    FcTest::assertSame(403, $call($stripeConnectSuccess($mode)), $mode . ': a replayed callback is refused');
                    FcTest::assertSame([], $requests, $mode . ': a replay sends no code');
                    FcTest::assertSame($saved, $stored(), $mode . ': a replay leaves the settings unchanged');
                }
            });
        },
    ],
    [
        'id'            => 'stripe-connect-failed-exchange-keeps-pending',
        'name'          => 'A callback whose code exchange fails stores nothing and leaves the started connect usable',
        'kind'          => 'behavior',
        'known_failure' => false,
        'run'           => function () use ($stripeConnectRun, $stripeConnectSuccess) {
            $stripeConnectRun(function ($call, &$requests, &$redirects, $stored, &$reply) use ($stripeConnectSuccess) {
                foreach (['live' => 'error', 'test' => 'no_tokens'] as $mode => $failure) {
                    $config = ConnectConfig::getConnectConfig();
                    parse_str((string) wp_parse_url($config['connect_config'][$mode . '_redirect'], PHP_URL_QUERY), $start);
                    $_REQUEST['_wpnonce'] = $start['_wpnonce'];
                    FcTest::assertSame(0, $call($start), $mode . ': the Connect button link passes initiation');
                    unset($_REQUEST['_wpnonce']);
                    $before = $stored();

                    $reply = $failure;
                    $call($stripeConnectSuccess($mode));
                    FcTest::assertSame($before, $stored(), $mode . ': a failed exchange (' . $failure . ') stores nothing');

                    $reply = 'tokens';
                    $requests = [];
                    FcTest::assertSame(0, $call($stripeConnectSuccess($mode)), $mode . ': the real callback after a failed one still succeeds');
                    FcTest::assertSame('acct_ATTACKER123', $stored()[$mode . '_account_id'], $mode . ': the account is stored');
                }
            });
        },
    ],
];
