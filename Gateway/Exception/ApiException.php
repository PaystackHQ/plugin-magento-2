<?php

namespace Pstk\Paystack\Gateway\Exception;

class ApiException extends \Exception
{
    /** @var string|null */
    private $paystackCode;

    /**
     * @param string          $message
     * @param int             $code         HTTP status, 0 without an answer
     * @param \Throwable|null $previous
     * @param string|null     $paystackCode The `code` field of Paystack's response body
     */
    public function __construct(
        string $message = '',
        int $code = 0,
        ?\Throwable $previous = null,
        ?string $paystackCode = null
    ) {
        parent::__construct($message, $code, $previous);
        $this->paystackCode = $paystackCode;
    }

    public function getPaystackCode(): ?string
    {
        return $this->paystackCode;
    }

    /**
     * Whether Paystack refused the store's key, or what it may do, rather than this request.
     * Something between the store and Paystack that blocks a request can answer the same way.
     */
    public function isKeyRefused(): bool
    {
        return in_array($this->getCode(), [401, 403], true);
    }
}
