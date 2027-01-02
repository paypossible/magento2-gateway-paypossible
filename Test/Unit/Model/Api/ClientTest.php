<?php
/**
 * PayPossible PaymentGateway.
 *
 * @category  PayPossible
 * @package   PayPossible_PaymentGateway
 * @author    PayPossible PaymentGateway
 * @copyright PayPossible PaymentGateway
 */

namespace PayPossible\PaymentGateway\Test\Unit\Model\Api;

use Magento\Framework\HTTP\Client\Curl;
use Magento\Framework\HTTP\Client\CurlFactory;
use PayPossible\PaymentGateway\Model\Api\ApiException;
use PayPossible\PaymentGateway\Model\Api\Client;
use PayPossible\PaymentGateway\Model\Config;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class ClientTest extends TestCase
{
    private const ORDER_ID = '1e2d3c4b-5a6f-4e7d-8c9b-0a1f2e3d4c5b';

    /**
     * @var Curl|MockObject
     */
    private $curl;

    /**
     * @var array Headers added to the request, by name.
     */
    private $headers = [];

    /**
     * @var Client
     */
    private $client;

    protected function setUp(): void
    {
        // Every test sets an expectation on the HTTP call it makes (or must not make), so curl is a mock.
        $this->curl = $this->createMock(Curl::class);
        $this->curl->method('addHeader')->willReturnCallback(function ($name, $value) {
            $this->headers[$name] = $value;
        });
        $curlFactory = $this->createStub(CurlFactory::class);
        $curlFactory->method('create')->willReturn($this->curl);

        // The current store (no store id) is in test mode; store 2, another website, is live with its own merchant.
        $config = $this->createStub(Config::class);
        $config->method('getApiHost')->willReturnMap([
            [null, 'app-staging.paypossible.com'],
            [2, 'app.paypossible.com'],
        ]);
        $config->method('getMerchantToken')->willReturnMap([
            [null, 'secret-merchant-token'],
            [2, 'store-two-token'],
        ]);

        $this->client = new Client($curlFactory, $config);
    }

    public function testGetOrderFetchesOrderWithMerchantToken(): void
    {
        $this->givenResponse(200, ['id' => self::ORDER_ID, 'status' => 'approved']);
        $this->curl->expects($this->once())->method('get')
            ->with('https://app-staging.paypossible.com/api/v1/orders/' . self::ORDER_ID . '/');

        $order = $this->client->getOrder(self::ORDER_ID);

        $this->assertSame(['id' => self::ORDER_ID, 'status' => 'approved'], $order);
        $this->assertSame('Token secret-merchant-token', $this->headers['Authorization']);
    }

    public function testGetOrderForAStoreUsesThatStoresHostAndToken(): void
    {
        $this->givenResponse(200, ['id' => self::ORDER_ID]);
        $this->curl->expects($this->once())->method('get')
            ->with('https://app.paypossible.com/api/v1/orders/' . self::ORDER_ID . '/');

        $this->client->getOrder(self::ORDER_ID, 2);

        $this->assertSame('Token store-two-token', $this->headers['Authorization']);
    }

    /**
     * @return array<string,array{string,string}>
     */
    public static function leadAndLoanProvider(): array
    {
        return [
            'lead' => ['getLead', 'leads'],
            'loan' => ['getLoan', 'loans'],
        ];
    }

    /**
     * @dataProvider leadAndLoanProvider
     */
    #[DataProvider('leadAndLoanProvider')]
    public function testLeadAndLoanAreFetchedWithTheStoresHostAndToken(string $method, string $resource): void
    {
        $this->givenResponse(200, ['id' => self::ORDER_ID]);
        $this->curl->expects($this->once())->method('get')
            ->with("https://app.paypossible.com/api/v1/$resource/" . self::ORDER_ID . '/');

        $this->assertSame(['id' => self::ORDER_ID], $this->client->$method(self::ORDER_ID, 2));
        $this->assertSame('Token store-two-token', $this->headers['Authorization']);
    }

    /**
     * Client method names for the lead and loan lookups.
     *
     * @return array<string,array{string}>
     */
    public static function leadAndLoanMethodProvider(): array
    {
        return array_map(static fn (array $row): array => [$row[0]], self::leadAndLoanProvider());
    }

    /**
     * @dataProvider leadAndLoanMethodProvider
     */
    #[DataProvider('leadAndLoanMethodProvider')]
    public function testLeadAndLoanRejectUnsafeIdWithoutCallingApi(string $method): void
    {
        $this->curl->expects($this->never())->method('get');
        $this->expectException(\InvalidArgumentException::class);

        $this->client->$method('x/../../merchants/1');
    }

    /**
     * @return array
     */
    public static function unsafeIdProvider(): array
    {
        return [
            'empty' => [''],
            'path traversal' => ['x/../../merchants/1'],
            'slash' => ['abc/ship'],
            'query string' => ['abc?x=1'],
            'encoded slash' => ['abc%2Fship'],
            'whitespace' => ['abc def'],
        ];
    }

    /**
     * @dataProvider unsafeIdProvider
     */
    #[DataProvider('unsafeIdProvider')]
    public function testGetOrderRejectsUnsafeIdWithoutCallingApi(string $orderId): void
    {
        $this->curl->expects($this->never())->method('get');
        $this->expectException(\InvalidArgumentException::class);

        $this->client->getOrder($orderId);
    }

    public function testNonSuccessStatusThrowsWithStatusAndBody(): void
    {
        $this->givenResponse(404, ['detail' => 'Not found.']);
        $this->curl->expects($this->once())->method('get');

        try {
            $this->client->getOrder(self::ORDER_ID);
            $this->fail('Expected ApiException');
        } catch (ApiException $e) {
            $this->assertSame(404, $e->getHttpStatus());
            $this->assertSame('{"detail":"Not found."}', $e->getResponseBody());
        }
    }

    public function testInvalidJsonThrows(): void
    {
        $this->curl->method('getStatus')->willReturn(200);
        $this->curl->method('getBody')->willReturn('<html>Bad gateway</html>');
        $this->curl->expects($this->once())->method('get');
        $this->expectException(ApiException::class);

        $this->client->getOrder(self::ORDER_ID);
    }

    public function testTransportErrorThrowsApiException(): void
    {
        $this->curl->expects($this->once())->method('get')
            ->willThrowException(new \Exception('Could not resolve host'));
        $this->expectException(ApiException::class);

        $this->client->getOrder(self::ORDER_ID);
    }

    public function testRequestsUseFiniteTimeout(): void
    {
        $this->givenResponse(200, ['id' => self::ORDER_ID]);
        $this->curl->expects($this->once())->method('setTimeout')->with(Client::TIMEOUT_SECONDS);

        $this->client->getOrder(self::ORDER_ID);
    }

    public function testCreateLeadPostsJsonWithMerchantToken(): void
    {
        $this->givenResponse(201, ['id' => 'lead-1']);
        $this->curl->expects($this->once())->method('post')
            ->with('https://app-staging.paypossible.com/api/v1/leads/', '{"agree":true}');

        $this->assertSame(['id' => 'lead-1'], $this->client->createLead(['agree' => true]));
        $this->assertSame('Token secret-merchant-token', $this->headers['Authorization']);
        $this->assertSame('application/json', $this->headers['Content-Type']);
    }

    /**
     * @return array
     */
    public static function orderActionProvider(): array
    {
        return [
            'ship' => ['shipOrder', 'ship'],
            'cancel' => ['cancelOrder', 'cancel'],
            'refund' => ['refundOrder', 'refund'],
        ];
    }

    /**
     * @dataProvider orderActionProvider
     */
    #[DataProvider('orderActionProvider')]
    public function testOrderActionPostsToOrderWithMerchantToken(string $method, string $action): void
    {
        $this->givenResponse(202, ['id' => self::ORDER_ID]);
        $this->curl->expects($this->once())->method('post')
            ->with("https://app-staging.paypossible.com/api/v1/orders/" . self::ORDER_ID . "/$action/", '{"a":1}');

        $this->assertSame(['id' => self::ORDER_ID], $this->client->$method(self::ORDER_ID, ['a' => 1]));
        $this->assertSame('Token secret-merchant-token', $this->headers['Authorization']);
    }

    /**
     * @dataProvider orderActionProvider
     */
    #[DataProvider('orderActionProvider')]
    public function testOrderActionForAStoreUsesThatStoresHostAndToken(string $method, string $action): void
    {
        $this->givenResponse(202, ['id' => self::ORDER_ID]);
        $this->curl->expects($this->once())->method('post')
            ->with("https://app.paypossible.com/api/v1/orders/" . self::ORDER_ID . "/$action/", '{"a":1}');

        $this->client->$method(self::ORDER_ID, ['a' => 1], 2);

        $this->assertSame('Token store-two-token', $this->headers['Authorization']);
    }

    /**
     * Client method names for each order action.
     *
     * @return array
     */
    public static function orderActionMethodProvider(): array
    {
        return array_map(static fn (array $row): array => [$row[0]], self::orderActionProvider());
    }

    /**
     * @dataProvider orderActionMethodProvider
     */
    #[DataProvider('orderActionMethodProvider')]
    public function testOrderActionRejectsUnsafeIdWithoutCallingApi(string $method): void
    {
        $this->curl->expects($this->never())->method('post');
        $this->expectException(\InvalidArgumentException::class);

        $this->client->$method('FAKE/../../merchants/1', []);
    }

    public function testCreateCartPostsJsonWithoutMerchantToken(): void
    {
        $this->givenResponse(201, ['url' => 'https://app-staging.paypossible.com/api/v1/carts/1/']);
        $this->curl->expects($this->once())->method('post')
            ->with('https://app-staging.paypossible.com/api/v1/carts/', '{"items":[]}');

        $this->client->createCart(['items' => []]);

        $this->assertArrayNotHasKey('Authorization', $this->headers);
    }

    /**
     * @param int $status
     * @param array $body
     * @return void
     */
    private function givenResponse(int $status, array $body): void
    {
        $this->curl->method('getStatus')->willReturn($status);
        $this->curl->method('getBody')->willReturn(json_encode($body));
    }
}
