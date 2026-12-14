<?php

namespace Tests\Functional\Rest\Orders;

use FluentCart\App\Models\Order;
use FluentCart\App\Services\CheckoutCustomFieldService as Service;
use PHPUnit\Framework\Assert;
use Tests\Support\Factory\CustomerFactory;
use Tests\Support\Factory\OrderFactory;
use Tests\Support\FunctionalTester;

/**
 * GET /orders/{id}/custom-field-file serves a checkout upload to users who may view orders, always as a download.
 */
class CustomFieldFileDownloadCest
{
    private const PDF = "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n";

    private $path = '';

    public function _after(FunctionalTester $I): void
    {
        if ($this->path) {
            wp_delete_file($this->path);
            rmdir(dirname($this->path));
            rmdir(dirname($this->path, 2));
        }
    }

    private function orderWithFile(): Order
    {
        $file = 'fct-test-' . wp_generate_password(8, false, false) . '/brief/' . wp_generate_password(32, false, false) . '-' . wp_generate_password(32, false, false) . '-brief.pdf';
        $this->path = Service::getUploadDir()['path'] . $file;
        wp_mkdir_p(dirname($this->path));
        file_put_contents($this->path, self::PDF);

        $order = (new OrderFactory())->create(['customer_id' => (new CustomerFactory())->create()->id]);
        $order->updateMeta('custom_fields_data', [
            'brief' => ['label' => 'Brief', 'type' => 'file', 'value' => [['file' => $file, 'name' => 'brief.pdf']]],
        ]);

        return $order;
    }

    private function route(int $orderId): string
    {
        return '/fluent-cart/v2/orders/' . $orderId . '/custom-field-file';
    }

    public function anAdminDownloadsTheFile(FunctionalTester $I): void
    {
        $I->loginAsSuperAdmin();
        $order = $this->orderWithFile();

        [$status, , $response] = $I->get($this->route($order->id), ['field' => 'brief', 'index' => 0]);

        Assert::assertSame(200, $status);
        $headers = $response->get_headers();
        Assert::assertSame('application/octet-stream', $headers['Content-Type'] ?? '');
        Assert::assertSame('attachment; filename="brief.pdf"', $headers['Content-Disposition'] ?? '');
        Assert::assertSame('nosniff', $headers['X-Content-Type-Options'] ?? '');
        Assert::assertSame((string) strlen(self::PDF), $headers['Content-Length'] ?? '');
        // The file is written from disk when WordPress serves the response, never held in it.
        Assert::assertNotSame(self::PDF, $response->get_data());
        ob_start();
        $served = apply_filters('rest_pre_serve_request', false, $response, new \WP_REST_Request('GET', $this->route($order->id)), rest_get_server());
        Assert::assertTrue($served);
        Assert::assertSame(self::PDF, ob_get_clean());

        [$missing] = $I->get($this->route($order->id), ['field' => 'brief', 'index' => 1]);
        Assert::assertSame(404, $missing, 'no file at that index');
        [$unknown] = $I->get($this->route(999999), ['field' => 'brief', 'index' => 0]);
        Assert::assertSame(404, $unknown, 'an unknown order is a 404');
    }

    public function theFileNeedsOrdersView(FunctionalTester $I): void
    {
        $order = $this->orderWithFile();

        $I->logout();
        [$guest] = $I->get($this->route($order->id), ['field' => 'brief', 'index' => 0]);
        Assert::assertSame(401, $guest, 'a guest is unauthenticated');

        wp_set_current_user(wp_insert_user([
            'user_login' => 'cf_file_subscriber_' . wp_generate_password(6, false),
            'user_pass'  => wp_generate_password(),
            'user_email' => 'cf-file-sub-' . wp_generate_password(6, false) . '@example.test',
            'role'       => 'subscriber',
        ]));
        [$plain] = $I->get($this->route($order->id), ['field' => 'brief', 'index' => 0]);
        Assert::assertSame(403, $plain, 'a user without orders/view is forbidden');

        $I->loginAsAccountant();
        [$viewer] = $I->get($this->route($order->id), ['field' => 'brief', 'index' => 0]);
        Assert::assertSame(200, $viewer, 'orders/view is enough');
    }
}
