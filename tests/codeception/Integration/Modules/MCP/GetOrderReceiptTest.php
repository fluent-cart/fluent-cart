<?php

namespace Tests\Integration\Modules\MCP;

use FluentCart\App\App;
use FluentCart\App\Helpers\Status;
use FluentCart\App\Modules\MCP\Tools\OrderTools;
use Tests\Support\DatabaseTestCase;
use Tests\Support\Factory\CustomerFactory;
use Tests\Support\Factory\OrderFactory;

/**
 * get-order-receipt returns the receipt PDF and page links, the same links the
 * customer gets by email, so a bookkeeping agent can fetch the PDF.
 */
class GetOrderReceiptTest extends DatabaseTestCase
{
    private CustomerFactory $customerFactory;
    private OrderFactory $orderFactory;

    public function setUp(): void
    {
        parent::setUp();
        $this->customerFactory = new CustomerFactory();
        $this->orderFactory    = new OrderFactory();
    }

    public function tearDown(): void
    {
        remove_all_filters('fluent_cart/pdf/can_generate_receipt');
        parent::tearDown();
    }

    private function pdfAvailable(bool $available): void
    {
        add_filter('fluent_cart/pdf/can_generate_receipt', $available ? '__return_true' : '__return_false');
    }

    public function test_paid_order_returns_pdf_and_page_links(): void
    {
        $this->pdfAvailable(true);
        $order = $this->orderFactory->create([
            'customer_id'    => $this->customerFactory->create()->id,
            'payment_status' => Status::PAYMENT_PAID,
            'status'         => Status::ORDER_COMPLETED,
        ]);
        // A paid order gets its invoice number on create.
        $this->assertNotEmpty($order->invoice_no);

        $res = OrderTools::getOrderReceipt(['invoice_no' => $order->invoice_no]);

        $this->assertIsArray($res);
        $data = $res['data'];
        $this->assertSame((int) $order->id, $data['order_id']);
        $this->assertSame($order->invoice_no, $data['number']);
        $this->assertSame($order->getReceiptDownloadUrl(), $data['pdf_url']);
        $this->assertStringContainsString('order_hash=' . $order->uuid, $data['pdf_url']);
        $this->assertStringContainsString('download=1', $data['pdf_url']);
        $this->assertSame($order->getReceiptViewUrl(), $data['receipt_url']);
        $this->assertSame('receipt-' . $order->invoice_no . '.pdf', $data['file_name']);
        $this->assertArrayNotHasKey('warnings', $res['meta']);
    }

    public function test_unpaid_order_warns_that_links_expire(): void
    {
        $this->pdfAvailable(true);
        $order = $this->orderFactory->create([
            'customer_id'    => $this->customerFactory->create()->id,
            'payment_status' => Status::PAYMENT_PENDING,
        ]);

        $res = OrderTools::getOrderReceipt(['order_id' => $order->id]);

        $this->assertIsArray($res);
        $this->assertNotEmpty($res['meta']['warnings']);
        $this->assertStringContainsString('2 hours', $res['meta']['warnings'][0]);
    }

    public function test_refused_when_receipt_pdf_is_not_available(): void
    {
        $this->pdfAvailable(false);
        $order = $this->orderFactory->create([
            'customer_id'    => $this->customerFactory->create()->id,
            'payment_status' => Status::PAYMENT_PAID,
        ]);

        $res = OrderTools::getOrderReceipt(['order_id' => $order->id]);

        $this->assertInstanceOf(\WP_Error::class, $res);
        $this->assertSame(App::isProActive() ? 'not_available' : 'pro_required', $res->get_error_code());
    }

    public function test_unknown_order_is_reported(): void
    {
        $this->pdfAvailable(true);

        $res = OrderTools::getOrderReceipt(['order_id' => 999999999]);

        $this->assertInstanceOf(\WP_Error::class, $res);
        $this->assertSame('order_not_found', $res->get_error_code());
    }
}
