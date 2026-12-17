<?php

declare(strict_types=1);

namespace App\Tests\Unit\Bundle\OrderBundle\Service;

use App\Bundle\OrderBundle\Entity\Order;
use App\Bundle\OrderBundle\Service\PaymentRequestFactory;
use App\Bundle\OrderBundle\Service\TinkoffClient;
use App\Bundle\OrderBundle\TransferObject\Tinkoff\CheckOrderResponse;
use App\Bundle\OrderBundle\TransferObject\Tinkoff\GetStateResponse;
use App\Bundle\OrderBundle\TransferObject\Tinkoff\PaymentResponse;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\Serializer\SerializerInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

class TinkoffClientTest extends TestCase
{
    private TinkoffClient $tinkoffClient;
    private HttpClientInterface $httpClient;
    private SerializerInterface $serializer;
    private PaymentRequestFactory $paymentRequestFactory;

    protected function setUp(): void
    {
        $this->httpClient = $this->createMock(HttpClientInterface::class);
        $this->serializer = $this->createMock(SerializerInterface::class);
        $this->paymentRequestFactory = $this->createMock(PaymentRequestFactory::class);

        $this->tinkoffClient = new TinkoffClient(
            'https://secure.tinkoff.ru/v2/',
            $this->paymentRequestFactory,
            $this->serializer,
            $this->httpClient
        );
    }

    public function testInitSuccess(): void
    {
        $order = $this->createMock(Order::class);
        $order->method('getId')->willReturn(1);
        $order->method('getTotalAmount')->willReturn(1000);
        $order->method('getUser')->willReturn(null);

        $paymentRequest = $this->createMock(\App\Bundle\OrderBundle\TransferObject\Tinkoff\PaymentRequest::class);
        $paymentRequest->method('toArray')->willReturn(['test' => 'data']);

        $this->paymentRequestFactory->method('createPaymentRequest')->willReturn($paymentRequest);

        $response = new PaymentResponse();
        $response->success = true;
        $response->paymentId = 'PAY-123';
        $response->paymentURL = 'https://tinkoff.ru/pay/PAY-123';
        $response->status = 'NEW';

        $httpResponse = $this->createMock(ResponseInterface::class);
        $httpResponse->method('getContent')->willReturn(json_encode($response));

        $this->httpClient->method('request')->willReturn($httpResponse);
        $this->serializer->method('deserialize')->willReturn($response);

        $result = $this->tinkoffClient->initPayment($order, 'Оплата заказа #1', 'order-uuid-123');

        $this->assertTrue($result->isSuccess());
        $this->assertEquals('PAY-123', $result->getPaymentId());
    }

    public function testInitExplicitFailure(): void
    {
        $order = $this->createMock(Order::class);
        $order->method('getId')->willReturn(1);
        $order->method('getTotalAmount')->willReturn(1000);
        $order->method('getUser')->willReturn(null);

        $paymentRequest = $this->createMock(\App\Bundle\OrderBundle\TransferObject\Tinkoff\PaymentRequest::class);
        $paymentRequest->method('toArray')->willReturn(['test' => 'data']);

        $this->paymentRequestFactory->method('createPaymentRequest')->willReturn($paymentRequest);

        $response = new PaymentResponse();
        $response->success = false;
        $response->errorCode = 4001;
        $response->status = 'REJECTED';
        $response->errorMessage = 'Invalid order';

        $httpResponse = $this->createMock(ResponseInterface::class);
        $httpResponse->method('getContent')->willReturn(json_encode($response));

        $this->httpClient->method('request')->willReturn($httpResponse);
        $this->serializer->method('deserialize')->willReturn($response);

        $result = $this->tinkoffClient->initPayment($order, 'Оплата заказа #1', 'order-uuid-123');

        $this->assertFalse($result->isSuccess());
        $this->assertEquals(4001, $result->getErrorCode());
    }

    public function testInitTimeout(): void
    {
        $order = $this->createMock(Order::class);
        $order->method('getId')->willReturn(1);
        $order->method('getTotalAmount')->willReturn(1000);
        $order->method('getUser')->willReturn(null);

        $paymentRequest = $this->createMock(\App\Bundle\OrderBundle\TransferObject\Tinkoff\PaymentRequest::class);
        $paymentRequest->method('toArray')->willReturn(['test' => 'data']);

        $this->paymentRequestFactory->method('createPaymentRequest')->willReturn($paymentRequest);

        $this->httpClient->method('request')->willThrowException(
            new TransportException('Connection timed out')
        );

        $result = $this->tinkoffClient->initPayment($order, 'Оплата заказа #1', 'order-uuid-123');

        $this->assertNull($result->isSuccess());
        $this->assertStringContainsString('Таймаут или ошибка сети', $result->getErrorMessage());
    }

    public function testGetStateSuccess(): void
    {
        $response = new GetStateResponse();
        $response->success = true;
        $response->paymentId = 'PAY-123';
        $response->status = 'CONFIRMED';
        $response->orderId = 'order-uuid-123';
        $response->amount = 1000;

        $httpResponse = $this->createMock(ResponseInterface::class);
        $httpResponse->method('getContent')->willReturn(json_encode($response));

        $this->httpClient->method('request')->willReturn($httpResponse);
        $this->serializer->method('deserialize')->willReturn($response);

        $result = $this->tinkoffClient->getState('PAY-123');

        $this->assertTrue($result->isSuccess());
        $this->assertEquals('CONFIRMED', $result->getStatus());
        $this->assertEquals('PAY-123', $result->getPaymentId());
    }

    public function testGetStateFailure(): void
    {
        $this->httpClient->method('request')->willThrowException(
            new TransportException('Connection timed out')
        );

        $result = $this->tinkoffClient->getState('PAY-123');

        $this->assertFalse($result->isSuccess());
    }

    public function testCheckOrderSuccess(): void
    {
        $response = new CheckOrderResponse();
        $response->success = true;

        $payment = new \App\Bundle\OrderBundle\TransferObject\Tinkoff\CheckOrderPayment();
        // Using reflection to set private/readonly properties
        $reflection = new \ReflectionClass($payment);
        $reflection->getProperty('paymentId')->setValue($payment, 'PAY-123');
        $reflection->getProperty('status')->setValue($payment, 'CONFIRMED');
        $response->payments = [$payment];

        $httpResponse = $this->createMock(ResponseInterface::class);
        $httpResponse->method('getContent')->willReturn(json_encode($response));

        $this->httpClient->method('request')->willReturn($httpResponse);
        $this->serializer->method('deserialize')->willReturn($response);

        $result = $this->tinkoffClient->checkOrder('order-uuid-123');

        $this->assertTrue($result->isSuccess());
        $this->assertCount(1, $result->getPayments());
        $this->assertEquals('PAY-123', $result->getPayments()[0]->getPaymentId());
    }

    public function testCheckOrderNoOperations(): void
    {
        $response = new CheckOrderResponse();
        $response->success = true;
        $response->payments = [];

        $httpResponse = $this->createMock(ResponseInterface::class);
        $httpResponse->method('getContent')->willReturn(json_encode($response));

        $this->httpClient->method('request')->willReturn($httpResponse);
        $this->serializer->method('deserialize')->willReturn($response);

        $result = $this->tinkoffClient->checkOrder('order-uuid-123');

        $this->assertTrue($result->isSuccess());
        $this->assertCount(0, $result->getPayments());
    }
}
