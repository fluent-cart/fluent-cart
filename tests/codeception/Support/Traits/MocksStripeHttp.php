<?php

namespace Tests\Support\Traits;

use FluentCart\Framework\Support\Arr;

/**
 * Answers every api.stripe.com call from a script, so tests never reach Stripe.
 * A route answers only its own method and exact path; anything else answers 404,
 * the way Stripe answers an unknown id.
 */
trait MocksStripeHttp
{
    /** @var callable|null */
    private $stripeHttpFilter;

    /** @var array<int, array{method: string, path: string, status: int, body: array, expand: string[]}> */
    private $stripeRoutes = [];

    /** @var array<int, string> every Stripe URL requested, in order */
    private $stripeRequests = [];

    protected function installStripeHttpMock(): void
    {
        $this->stripeRoutes = [];
        $this->stripeRequests = [];

        $this->stripeHttpFilter = function ($preempt, $args, $url) {
            if (strpos($url, 'api.stripe.com') === false) {
                return $preempt;
            }

            $this->stripeRequests[] = $url;

            $method = strtoupper((string) Arr::get($args, 'method', 'GET'));
            $path = (string) parse_url($url, PHP_URL_PATH);
            parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
            $requestedExpand = (array) Arr::get($query, 'expand', []);

            foreach ($this->stripeRoutes as $route) {
                if ($route['method'] !== $method || $path !== '/v1/' . $route['path']) {
                    continue;
                }

                $body = $route['body'];
                // Stripe returns an unexpanded field as its id, so a caller that drops the expand gets a string.
                foreach (array_diff($route['expand'], $requestedExpand) as $field) {
                    if (is_array(Arr::get($body, $field))) {
                        Arr::set($body, $field, (string) Arr::get($body, $field . '.id'));
                    }
                }

                return $this->stripeResponse($route['status'], $body);
            }

            return $this->stripeResponse(404, ['error' => ['message' => 'No such object: ' . $method . ' ' . $url]]);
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

    /**
     * @param string   $path   the path after /v1/, e.g. 'payment_intents/pi_123'
     * @param string[] $expand fields of $body that Stripe sends expanded only when the request asks for them
     */
    protected function scriptStripe(string $method, string $path, int $status, array $body, array $expand = []): void
    {
        $this->stripeRoutes[] = [
            'method' => strtoupper($method),
            'path'   => $path,
            'status' => $status,
            'body'   => $body,
            'expand' => $expand,
        ];
    }

    private function stripeResponse(int $status, array $body): array
    {
        return [
            'headers'  => [],
            'body'     => wp_json_encode($body),
            'response' => ['code' => $status, 'message' => ''],
            'cookies'  => [],
            'filename' => null,
        ];
    }
}
