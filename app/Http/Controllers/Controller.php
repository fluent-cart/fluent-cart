<?php

namespace FluentCart\App\Http\Controllers;

use FluentCart\App\Helpers\Helper;
use FluentCart\App\Models\User;
use FluentCart\App\Services\RoleManager;
use FluentCart\Framework\Http\Controller as BaseController;

abstract class Controller extends BaseController
{
    /**
     *
     * @param string $permission
     * @return false|string|void
     */
    public function redirectOnUnauthorized(string $permission)
    {
        return true;
    }

    public function getUser()
    {
        return Helper::getCurrentUser();
    }

    public function entityNotFoundError($message, $buttonText = null, $route = '/'): \WP_REST_Response
    {
        return $this->sendError([
            'data' => [
                'message'    => $message,
                'buttonText' => $buttonText ?? __('Back to Dashboard', 'fluent-cart'),
                'route'      => $route,
            ],
            'code' => 'fluent_cart_entity_not_found',
        ], 404);
    }

    /**
     * A REST response that the server writes as raw bytes instead of JSON.
     */
    protected function fileResponse(string $content, string $filename, string $contentType): \WP_REST_Response
    {
        return $this->rawResponse($content, strlen($content), $filename, $contentType, function () use ($content) {
            echo $content; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- binary file body
        });
    }

    /**
     * As fileResponse(), but streamed from disk, so a large file is never read into memory.
     */
    protected function fileStreamResponse(string $path, string $filename, string $contentType): \WP_REST_Response
    {
        // The body is only a marker to match below; the path never goes out.
        return $this->rawResponse(wp_generate_uuid4(), (int) filesize($path), $filename, $contentType, function () use ($path) {
            readfile($path); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- streams the download
        });
    }

    private function rawResponse(string $body, int $length, string $filename, string $contentType, callable $write): \WP_REST_Response
    {
        $response = new \WP_REST_Response($body, 200, [
            'Content-Type'           => $contentType,
            'Content-Disposition'    => 'attachment; filename="' . sanitize_file_name($filename) . '"',
            'Content-Length'         => (string) $length,
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control'          => 'private, no-store',
        ]);

        // Matched by body, not identity: a rest_post_dispatch filter may rebuild the response.
        $serve = function ($served, $result) use ($body, $write, &$serve) {
            if ($served || !$result instanceof \WP_REST_Response || $result->get_data() !== $body) {
                return $served;
            }

            remove_filter('rest_pre_serve_request', $serve, 10);
            $write();

            return true;
        };

        add_filter('rest_pre_serve_request', $serve, 10, 2);

        return $response;
    }
}
