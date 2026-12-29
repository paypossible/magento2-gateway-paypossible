<?php
/**
 * PayPossible PaymentGateway.
 *
 * @category  PayPossible
 * @package   PayPossible_PaymentGateway
 * @author    PayPossible PaymentGateway
 * @copyright PayPossible PaymentGateway
 */

namespace PayPossible\PaymentGateway\Test\Unit\Controller\Payment;

use Magento\Framework\App\Action\Context;
use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\TestFramework\Unit\Helper\ObjectManager;
use PayPossible\PaymentGateway\Controller\Payment\Success;
use Psr\Log\LoggerInterface;
use PayPossible\PaymentGateway\Model\CallbackProcessor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class SuccessTest extends TestCase
{
    /**
     * @var HttpRequest|MockObject
     */
    private $request;

    /**
     * @var CallbackProcessor|MockObject
     */
    private $processor;

    /**
     * @var LoggerInterface|MockObject
     */
    private $logger;

    /**
     * @var array|null
     */
    private $responseData;

    /**
     * @var int|null
     */
    private $responseCode;

    /**
     * @var Json|MockObject
     */
    private $jsonResult;

    /**
     * @var Success
     */
    private $controller;

    protected function setUp(): void
    {
        $objectManager = new ObjectManager($this);
        $this->request = $this->createMock(HttpRequest::class);

        $this->jsonResult = $this->createMock(Json::class);
        $this->jsonResult->method('setData')->willReturnCallback(function ($data) {
            $this->responseData = $data;
            return $this->jsonResult;
        });
        $this->jsonResult->method('setHttpResponseCode')->willReturnCallback(function ($code) {
            $this->responseCode = $code;
            return $this->jsonResult;
        });
        $jsonResultFactory = $this->createMock(JsonFactory::class);
        $jsonResultFactory->method('create')->willReturn($this->jsonResult);

        $this->processor = $this->createMock(CallbackProcessor::class);
        $this->logger = $this->createMock(LoggerInterface::class);

        $this->controller = $objectManager->getObject(Success::class, [
            'context' => $objectManager->getObject(Context::class, ['request' => $this->request]),
            'jsonResultFactory' => $jsonResultFactory,
            'callbackProcessor' => $this->processor,
            'logger' => $this->logger,
        ]);
    }

    /**
     * @return array
     */
    public static function resultProvider(): array
    {
        return [
            [CallbackProcessor::RESULT_PLACED],
            [CallbackProcessor::RESULT_DUPLICATE],
            [CallbackProcessor::RESULT_IGNORED],
            [CallbackProcessor::RESULT_REJECTED],
        ];
    }

    /**
     * @dataProvider resultProvider
     */
    #[DataProvider('resultProvider')]
    public function testEveryProcessedCallbackGetsTheSameAcknowledgement(string $result): void
    {
        $this->request->method('getContent')->willReturn('{"type":"order","id":"abc"}');
        $this->processor->expects($this->once())->method('process')
            ->with(['type' => 'order', 'id' => 'abc'])
            ->willReturn($result);

        $this->assertSame($this->jsonResult, $this->controller->execute());
        $this->assertSame(['received' => true], $this->responseData);
        $this->assertNull($this->responseCode);
    }

    /**
     * @return array
     */
    public static function malformedBodyProvider(): array
    {
        return [
            'empty' => [''],
            'not json' => ['type=order&id=abc'],
            'json list' => ['[1,2]'],
            'json scalar' => ['"order"'],
        ];
    }

    /**
     * @dataProvider malformedBodyProvider
     */
    #[DataProvider('malformedBodyProvider')]
    public function testMalformedBodyIsRejectedWithoutProcessing(string $body): void
    {
        $this->request->method('getContent')->willReturn($body);
        $this->processor->expects($this->never())->method('process');

        $this->controller->execute();

        $this->assertSame(400, $this->responseCode);
    }

    public function testUnexpectedFailureIsLoggedAndReportedAsServerError(): void
    {
        $this->request->method('getContent')->willReturn('{"type":"order","id":"abc"}');
        $this->processor->method('process')->willThrowException(new \RuntimeException('Out of stock'));
        $this->logger->expects($this->once())->method('error');

        $this->controller->execute();

        $this->assertSame(500, $this->responseCode);
        $this->assertSame(['received' => false], $this->responseData);
    }
}
