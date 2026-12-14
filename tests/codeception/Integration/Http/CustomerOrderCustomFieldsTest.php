<?php

namespace Tests\Integration\Http;

use FluentCart\Api\Resource\CustomerResource;
use FluentCart\App\Http\Controllers\FrontendControllers\CustomerOrderController;
use FluentCart\App\Models\Order;
use FluentCart\App\Services\CheckoutCustomFieldService;
use FluentCart\App\Services\DateTime\DateFormatter;
use FluentCart\App\Services\Renderer\Receipt\ReceiptRenderer;
use FluentCart\App\Services\Renderer\Receipt\ThankYouRender;
use Tests\Support\DatabaseTestCase;
use Tests\Support\Factory\CustomerFactory;
use Tests\Support\Factory\OrderFactory;

/**
 * The customer portal order page, the thank-you page and the receipt show the
 * checkout custom field answers, but never a hidden field's answer.
 */
class CustomerOrderCustomFieldsTest extends DatabaseTestCase
{
    public function setUp(): void
    {
        parent::setUp();
        CustomerResource::resetCurrentCustomerRuntimeCache();
    }

    private function makeOrder(?array $answers = null): Order
    {
        $customer = (new CustomerFactory())->createWithUser();
        wp_set_current_user((int) $customer->user_id);
        $order = (new OrderFactory())->create(['customer_id' => $customer->id]);

        if ($answers !== null) {
            $order->updateMeta('custom_fields_data', $answers);
        }

        return Order::query()->with('customer')->find($order->id);
    }

    private function answers(): array
    {
        return [
            'company' => ['label' => 'Company', 'type' => 'text', 'value' => '<script>alert(1)</script>'],
            'toppings' => ['label' => 'Toppings', 'type' => 'checkbox-group', 'value' => ['Cheese', 'Olives']],
            'visit'   => ['label' => 'Visit', 'type' => 'date', 'value' => '2026-12-05'],
            'note'    => ['label' => 'Note', 'type' => 'textarea', 'value' => "Line one\nLine two"],
            'phone'   => ['label' => 'Phone', 'type' => 'phone', 'value' => ''],
            'source'  => ['label' => 'Source', 'type' => 'hidden', 'value' => 'secret-ads'],
        ];
    }

    public function test_portal_order_details_send_public_answers_only(): void
    {
        $order = $this->makeOrder($this->answers());

        $data = (new CustomerOrderController())->orderDetails($order->uuid)->get_data();

        $date = wp_date(DateFormatter::dateFormat(), strtotime('2026-12-05 00:00:00 UTC'), new \DateTimeZone('UTC'));
        $this->assertSame([
            ['label' => 'Company', 'type' => 'text', 'value' => '<script>alert(1)</script>'],
            ['label' => 'Toppings', 'type' => 'checkbox-group', 'value' => 'Cheese, Olives'],
            ['label' => 'Visit', 'type' => 'date', 'value' => $date],
            ['label' => 'Note', 'type' => 'textarea', 'value' => "Line one\nLine two"],
            ['label' => 'Phone', 'type' => 'phone', 'value' => '—'],
        ], $data['order']['custom_fields']);
    }

    public function test_a_date_answer_keeps_its_day_on_a_store_west_of_utc(): void
    {
        $settings = get_option('fluent_cart_store_settings', []);
        $settings = is_array($settings) ? $settings : [];
        update_option('fluent_cart_store_settings', array_merge($settings, ['timezone_source' => 'wordpress']));
        update_option('timezone_string', 'America/New_York');
        \FluentCart\Api\StoreSettings::clearCache();

        try {
            $answers = CheckoutCustomFieldService::getCustomerAnswers([
                'visit' => ['label' => 'Visit', 'type' => 'date', 'value' => '2026-12-05'],
            ]);
        } finally {
            update_option('fluent_cart_store_settings', $settings);
            update_option('timezone_string', '');
            \FluentCart\Api\StoreSettings::clearCache();
        }

        // A calendar date has no time, so New York must not turn it into Dec 4.
        $expected = wp_date(DateFormatter::dateFormat(), strtotime('2026-12-05 00:00:00 UTC'), new \DateTimeZone('UTC'));
        $this->assertSame($expected, $answers[0]['value']);
    }

    public function test_portal_order_without_answers_sends_an_empty_list(): void
    {
        $order = $this->makeOrder();

        $data = (new CustomerOrderController())->orderDetails($order->uuid)->get_data();

        $this->assertSame([], $data['order']['custom_fields']);
    }

    public function test_thank_you_page_shows_escaped_public_answers(): void
    {
        $order = $this->makeOrder($this->answers());

        ob_start();
        (new ThankYouRender(['order' => $order]))->renderBody();
        $html = (string) ob_get_clean();

        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
        $this->assertStringNotContainsString('<script>alert(1)', $html);
        $this->assertStringContainsString('Cheese, Olives', $html);
        $this->assertStringContainsString('Line one<br />', $html);
        $this->assertStringNotContainsString('secret-ads', $html);
    }

    public function test_receipt_shows_escaped_public_answers(): void
    {
        $order = $this->makeOrder($this->answers());

        ob_start();
        (new ReceiptRenderer(['order' => $order]))->render(true);
        $html = (string) ob_get_clean();

        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
        $this->assertStringNotContainsString('<script>alert(1)', $html);
        $this->assertStringContainsString('Cheese, Olives', $html);
        $this->assertStringNotContainsString('secret-ads', $html);
    }

    public function test_receipt_without_answers_has_no_section(): void
    {
        $order = $this->makeOrder();

        ob_start();
        (new ThankYouRender(['order' => $order]))->renderBody();
        (new ReceiptRenderer(['order' => $order]))->render(true);
        $html = (string) ob_get_clean();

        $this->assertStringNotContainsString('fct-order-custom-fields', $html);
    }
}
