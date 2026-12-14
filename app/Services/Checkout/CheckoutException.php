<?php

namespace FluentCart\App\Services\Checkout;

/**
 * A place-order refusal. It carries the exact JSON payload and HTTP status the
 * theme checkout sends, plus a machine code for callers that answer differently.
 */
class CheckoutException extends \Exception
{
    /** @var string */
    private $errorCode;

    /** @var array */
    private $payload;

    /** @var int */
    private $status;

    public function __construct($errorCode, array $payload, $status = 200)
    {
        parent::__construct((string) (isset($payload['message']) ? $payload['message'] : $errorCode));

        $this->errorCode = (string) $errorCode;
        $this->payload = $payload;
        $this->status = (int) $status;
    }

    public function getErrorCode()
    {
        return $this->errorCode;
    }

    public function toPayload()
    {
        return $this->payload;
    }

    public function getStatus()
    {
        return $this->status;
    }

    /**
     * Extra data, such as field errors or the gateway's error data.
     */
    public function getData()
    {
        if (isset($this->payload['errors'])) {
            return $this->payload['errors'];
        }

        return isset($this->payload['data']) ? $this->payload['data'] : null;
    }
}
