<?php

namespace Tests\Support\Doubles;

use FluentCart\App\Modules\PaymentMethods\PayPalGateway\PayPal;

class TestablePayPalGatewayCallback extends PayPal
{
    private array $paypalSubscription = [];
    private array $paypalPayment = [];
    private array $paypalPaymentReread = [];
    private $paypalCapture = null;
    private int $paymentReads = 0;

    public function __construct(array $paypalSubscription = [])
    {
        $this->paypalSubscription = $paypalSubscription;
    }

    public function withPayPalPayment(array $paypalPayment): self
    {
        $this->paypalPayment = $paypalPayment;

        return $this;
    }

    /**
     * @param array|\WP_Error $capture the reply to the server-side capture
     * @param array $reread the order as PayPal returns it on the read after a failed capture
     */
    public function withPayPalCapture($capture, array $reread = []): self
    {
        $this->paypalCapture = $capture;
        $this->paypalPaymentReread = $reread;

        return $this;
    }

    protected function getPayPalSubscription($subscriptionId)
    {
        return $this->paypalSubscription;
    }

    protected function verifyPayPalPayment($payPalReferenceId)
    {
        if (++$this->paymentReads > 1 && $this->paypalPaymentReread) {
            return $this->paypalPaymentReread;
        }

        return $this->paypalPayment;
    }

    protected function capturePayPalPayment($payPalReferenceId)
    {
        if ($this->paypalCapture === null) {
            return parent::capturePayPalPayment($payPalReferenceId);
        }

        return $this->paypalCapture;
    }

    protected function acquirePayPalCaptureLock($chargeId)
    {
        return true;
    }

    protected function releasePayPalCaptureLock($chargeId)
    {
        return null;
    }
}
