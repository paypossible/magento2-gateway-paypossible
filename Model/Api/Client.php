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

use Magento\Framework\HTTP\Client\Curl;
use Magento\Framework\HTTP\Client\CurlFactory;
use PayPossible\PaymentGateway\Helper\Data;

/**
 * Server-side PayPossible v1 API client. The merchant token never leaves this class.
 */
class Client
{
    public const TIMEOUT_SECONDS = 10;

    /**
     * IDs are interpolated into URL paths, so allow only characters that can't change the path.
     */
    private const SAFE_ID_PATTERN = '/^[A-Za-z0-9-]{1,64}$/';

    /**
     * @var CurlFactory
     */
    private $curlFactory;

    /**
     * @var Data
     */
    private $helper;

    /**
     * @param CurlFactory $curlFactory
     * @param Data $helper
     */
    public function __construct(CurlFactory $curlFactory, Data $helper)
    {
        $this->curlFactory = $curlFactory;
        $this->helper = $helper;
    }

    /**
     * Create a cart. Unauthenticated, as in the other PayPossible integrations.
     *
     * @param array<string,mixed> $cart
     * @return array<string,mixed>
     * @throws ApiException
     */
    public function createCart(array $cart): array
    {
        return $this->request('POST', 'carts/', $cart, false);
    }

    /**
     * Create a lead (application) for a cart.
     *
     * @param array<string,mixed> $lead
     * @return array<string,mixed>
     * @throws ApiException
     */
    public function createLead(array $lead): array
    {
        return $this->request('POST', 'leads/', $lead);
    }

    /**
     * Fetch an order as PayPossible sees it.
     *
     * @param string $orderId
     * @return array<string,mixed>
     * @throws \InvalidArgumentException When the id could alter the request path
     * @throws ApiException
     */
    public function getOrder(string $orderId): array
    {
        return $this->request('GET', 'orders/' . $this->assertSafeId($orderId) . '/');
    }

    /**
     * Tell PayPossible the order has shipped.
     *
     * @param string $orderId
     * @param array<string,mixed> $body
     * @return array<string,mixed> The order after the action
     * @throws \InvalidArgumentException When the id could alter the request path
     * @throws ApiException
     */
    public function shipOrder(string $orderId, array $body): array
    {
        return $this->postOrderAction($orderId, 'ship', $body);
    }

    /**
     * Ask PayPossible to cancel the order.
     *
     * @param string $orderId
     * @param array<string,mixed> $body
     * @return array<string,mixed> The order after the action
     * @throws \InvalidArgumentException When the id could alter the request path
     * @throws ApiException
     */
    public function cancelOrder(string $orderId, array $body): array
    {
        return $this->postOrderAction($orderId, 'cancel', $body);
    }

    /**
     * Ask PayPossible to refund the order. PayPossible refunds the order's full total.
     *
     * @param string $orderId
     * @param array<string,mixed> $body
     * @return array<string,mixed> The order after the action
     * @throws \InvalidArgumentException When the id could alter the request path
     * @throws ApiException
     */
    public function refundOrder(string $orderId, array $body): array
    {
        return $this->postOrderAction($orderId, 'refund', $body);
    }

    /**
     * POST an action on an order.
     *
     * @param string $orderId
     * @param string $action
     * @param array<string,mixed> $body
     * @return array<string,mixed>
     * @throws \InvalidArgumentException
     * @throws ApiException
     */
    private function postOrderAction(string $orderId, string $action, array $body): array
    {
        return $this->request('POST', 'orders/' . $this->assertSafeId($orderId) . '/' . $action . '/', $body);
    }

    /**
     * Reject ids that aren't plain tokens before they reach a URL path.
     *
     * @param string $id
     * @return string
     * @throws \InvalidArgumentException
     */
    private function assertSafeId(string $id): string
    {
        if (!preg_match(self::SAFE_ID_PATTERN, $id)) {
            throw new \InvalidArgumentException(sprintf('Refusing unsafe PayPossible id "%s".', $id));
        }
        return $id;
    }

    /**
     * Send a request and decode its JSON object response.
     *
     * @param string $method GET or POST
     * @param string $path Relative to /api/v1/
     * @param array<string,mixed>|null $body
     * @param bool $authenticate
     * @return array<string,mixed>
     * @throws ApiException
     */
    private function request(string $method, string $path, ?array $body = null, bool $authenticate = true): array
    {
        $url = sprintf('https://%s/api/v1/%s', $this->helper->getApiUrl(), $path);

        /** @var Curl $curl */
        $curl = $this->curlFactory->create();
        $curl->setTimeout(self::TIMEOUT_SECONDS);
        $curl->addHeader('Accept', 'application/json');
        $curl->addHeader('Content-Type', 'application/json');
        if ($authenticate) {
            $curl->addHeader('Authorization', 'Token ' . $this->helper->getConfigValue('merchant_token'));
        }

        try {
            if ($method === 'GET') {
                $curl->get($url);
            } else {
                $curl->post($url, json_encode($body));
            }
        } catch (\Exception $e) {
            throw new ApiException(sprintf('%s %s failed: %s', $method, $url, $e->getMessage()), 0, '', $e);
        }

        $status = (int) $curl->getStatus();
        $responseBody = (string) $curl->getBody();
        if ($status < 200 || $status >= 300) {
            throw new ApiException(sprintf('%s %s returned HTTP %d', $method, $url, $status), $status, $responseBody);
        }

        $decoded = json_decode($responseBody, true);
        if (!is_array($decoded)) {
            throw new ApiException(
                sprintf('%s %s returned a body that is not a JSON object', $method, $url),
                $status,
                $responseBody
            );
        }
        return $decoded;
    }
}
