<?php

namespace Tests\Integration\Services;

use FluentCart\App\App;
use FluentCart\App\Models\Order;
use FluentCart\App\Services\Renderer\Receipt\ThankYouRender;
use lucatume\WPBrowser\TestCase\WPTestCase;
use Tests\Support\Factory\CustomerFactory;
use Tests\Support\Factory\OrderAddressFactory;
use Tests\Support\Factory\OrderFactory;

/**
 * A guest order can join an existing customer by email without proving the inbox,
 * so the receipt and order emails greet with the name typed for this order, never
 * the name already stored on the customer.
 */
class BuyerNameGreetingTest extends WPTestCase
{
    private function makeOrder(?string $billingName): Order
    {
        $customer = (new CustomerFactory())->create(['first_name' => 'Bengt', 'last_name' => 'Bengtsson']);
        $order = (new OrderFactory())->create(['customer_id' => $customer->id]);
        if ($billingName !== null) {
            (new OrderAddressFactory())->create($order->id, ['type' => 'billing', 'name' => $billingName]);
        }

        return Order::query()->with(['customer', 'billing_address'])->find($order->id);
    }

    private function thankYouGreeting(Order $order): string
    {
        ob_start();
        (new ThankYouRender(['order' => $order]))->renderOrderHeader();
        $html = (string) ob_get_clean();
        preg_match('/no-print-title">\s*(.*?)\s*<\/div>/s', $html, $match);

        return trim($match[1] ?? '');
    }

    private function emailGreeting(string $view, Order $order): string
    {
        $html = (string) App::make('view')->make($view, ['order' => $order]);
        preg_match('/Hello [^<]*,/', $html, $match);

        return $match[0] ?? '';
    }

    public function test_thank_you_page_greets_with_the_order_billing_name(): void
    {
        $this->assertSame('Hello Ceasar Test!', $this->thankYouGreeting($this->makeOrder('Ceasar Test')));
    }

    public function test_thank_you_page_falls_back_to_the_customer_name_without_a_billing_name(): void
    {
        $this->assertSame('Hello Bengt Bengtsson!', $this->thankYouGreeting($this->makeOrder(null)));
        $this->assertSame('Hello Bengt Bengtsson!', $this->thankYouGreeting($this->makeOrder('')));
    }

    public function test_ship_to_without_a_shipping_address_shows_the_order_billing_name(): void
    {
        ob_start();
        (new ThankYouRender(['order' => $this->makeOrder('Ceasar Test')]))->renderShipToAddress();
        $html = (string) ob_get_clean();

        $this->assertStringContainsString('Ceasar Test', $html);
        $this->assertStringNotContainsString('Bengt', $html);
    }

    public function orderEmailViews(): array
    {
        return [
            'placed'    => ['emails.order.placed.customer'],
            'paid'      => ['emails.order.paid.customer'],
            'shipped'   => ['emails.order.shipped.customer'],
            'shipment'  => ['emails.order.shipment.customer'],
            'delivered' => ['emails.order.delivered.customer'],
            'refunded'  => ['emails.order.refunded.customer'],
        ];
    }

    /**
     * @dataProvider orderEmailViews
     */
    public function test_order_email_greets_with_the_order_billing_name(string $view): void
    {
        $this->assertSame('Hello Ceasar Test,', $this->emailGreeting($view, $this->makeOrder('Ceasar Test')));
        $this->assertSame('Hello Bengt Bengtsson,', $this->emailGreeting($view, $this->makeOrder(null)));
    }
}
