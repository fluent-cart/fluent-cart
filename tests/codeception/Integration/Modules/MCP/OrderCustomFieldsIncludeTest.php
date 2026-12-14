<?php

namespace Tests\Integration\Modules\MCP;

use FluentCart\App\Modules\MCP\Tools\OrderTools;
use Tests\Support\DatabaseTestCase;
use Tests\Support\Factory\CustomerFactory;
use Tests\Support\Factory\OrderFactory;

class OrderCustomFieldsIncludeTest extends DatabaseTestCase
{
    private int $orderId;

    public function setUp(): void
    {
        parent::setUp();
        $customer = (new CustomerFactory())->create();
        $order    = (new OrderFactory())->create(['customer_id' => $customer->id]);
        $order->updateMeta('custom_fields_data', [
            'note'   => ['label' => 'Note', 'type' => 'hidden', 'value' => 'secret'],
            'upload' => ['label' => 'Upload', 'type' => 'file', 'value' => [
                ['name' => 'a.pdf', 'size' => 12, 'path' => '/private/x.pdf', 'file' => 'x.pdf', 'url' => 'https://e.test/x'],
            ]],
        ]);
        $this->orderId = (int) $order->id;
    }

    public function test_custom_fields_only_when_asked(): void
    {
        $result = OrderTools::getOrder(['order_id' => $this->orderId]);
        $this->assertArrayNotHasKey('custom_fields', $result['data']);
        $this->assertArrayNotHasKey('notes', $result['meta']);
    }

    public function test_include_returns_rows_with_hidden_and_a_signed_file_link(): void
    {
        $result = OrderTools::getOrder(['order_id' => $this->orderId, 'include' => ['custom_fields']]);
        $rows   = $result['data']['custom_fields'];
        $this->assertStringContainsString('expires_at', implode(' ', $result['meta']['notes']));

        $this->assertSame('note', $rows[0]['name']);
        $this->assertSame('secret', $rows[0]['value']);
        $file = $rows[1]['value'][0];
        $this->assertSame(['name', 'size', 'download_url', 'expires_at'], array_keys($file));
        $this->assertStringContainsString('fluent-cart=custom-field-file', $file['download_url']);
        $this->assertStringContainsString('_signature=', $file['download_url']);
        $this->assertStringNotContainsString('x.pdf', $file['download_url']);
        $this->assertStringNotContainsString('private', $file['download_url']);
        $this->assertEqualsWithDelta(time() + 7 * DAY_IN_SECONDS, strtotime($file['expires_at']), 5);
        $this->assertStringEndsWith('+00:00', $file['expires_at']);
    }
}
