<?php
/**
 * PayPossible PaymentGateway.
 *
 * @category  PayPossible
 * @package   PayPossible_PaymentGateway
 * @author    PayPossible PaymentGateway
 * @copyright PayPossible PaymentGateway
 */

namespace PayPossible\PaymentGateway\Model\Api;

/**
 * A PayPossible API call failed: transport error, non-2xx status, or a body that isn't a JSON object.
 */
class ApiException extends \RuntimeException
{
    /**
     * @var int
     */
    private $httpStatus;

    /**
     * @var string
     */
    private $responseBody;

    /**
     * @param string $message
     * @param int $httpStatus 0 when no response was received
     * @param string $responseBody
     * @param \Throwable|null $previous
     */
    public function __construct(
        string $message,
        int $httpStatus = 0,
        string $responseBody = '',
        ?\Throwable $previous = null
    ) {
        parent::__construct($message, 0, $previous);
        $this->httpStatus = $httpStatus;
        $this->responseBody = $responseBody;
    }

    /**
     * Get the HTTP status, or 0 when no response was received.
     *
     * @return int
     */
    public function getHttpStatus(): int
    {
        return $this->httpStatus;
    }

    /**
     * Get the raw response body, for logging.
     *
     * @return string
     */
    public function getResponseBody(): string
    {
        return $this->responseBody;
    }

    /**
     * Get the API's human-readable error ("detail"), when the body has one.
     *
     * @return string|null
     */
    public function getDetail(): ?string
    {
        $decoded = json_decode($this->responseBody, true);
        return is_array($decoded) && is_string($decoded['detail'] ?? null) ? $decoded['detail'] : null;
    }
}
