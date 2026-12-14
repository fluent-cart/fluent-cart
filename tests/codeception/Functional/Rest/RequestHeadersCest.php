<?php

namespace Tests\Functional\Rest;

use PHPUnit\Framework\Assert;
use Tests\Support\FunctionalTester;

/**
 * The REST helper sends the headers a test passes, on every method,
 * so tests of header-authenticated routes can run in-process.
 */
class RequestHeadersCest
{
    public function each_method_sends_the_given_headers(FunctionalTester $I): void
    {
        $seen = [];
        $capture = function ($result, $server, $request) use (&$seen) {
            $seen[] = [$request->get_method(), $request->get_header('X-Test-Key'), $request->get_header('Origin')];
            return new \WP_REST_Response(['captured' => true], 200);
        };
        add_filter('rest_pre_dispatch', $capture, 10, 3);

        $headers = ['X-Test-Key' => 'key-123', 'Origin' => 'https://shop.example.test'];
        try {
            $I->get('/fluent-cart/v2/request-headers-test', [], $headers);
            $I->post('/fluent-cart/v2/request-headers-test', [], $headers);
            $I->put('/fluent-cart/v2/request-headers-test', [], $headers);
            [$status, $body] = $I->patch('/fluent-cart/v2/request-headers-test', [], $headers);
            $I->delete('/fluent-cart/v2/request-headers-test', [], $headers);
        } finally {
            remove_filter('rest_pre_dispatch', $capture, 10);
        }

        Assert::assertSame(200, $status, 'patch() returns the response status.');
        Assert::assertSame(['captured' => true], $body, 'patch() returns the response body.');
        Assert::assertSame([
            ['GET', 'key-123', 'https://shop.example.test'],
            ['POST', 'key-123', 'https://shop.example.test'],
            ['PUT', 'key-123', 'https://shop.example.test'],
            ['PATCH', 'key-123', 'https://shop.example.test'],
            ['DELETE', 'key-123', 'https://shop.example.test'],
        ], $seen, 'Every method sends the given headers.');
    }
}
