<?php

namespace App\Tests\Unit\Bundle\OrderBundle;

use App\Bundle\OrderBundle\Entity\Order;
use App\Bundle\OrderBundle\Service\TinkoffClient;
use App\Bundle\OrderBundle\TransferObject\Tinkoff\CheckOrderResponse;
use App\Bundle\OrderBundle\TransferObject\Tinkoff\GetStateResponse;
use App\Bundle\OrderBundle\TransferObject\Tinkoff\PaymentResponse;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\Serializer\SerializerInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

class TinkoffClientTest extends TestCase
{
    public function testInitSuccess(): void
    {
        $client = $this->createMock(HttpClientInterface::class);
        $serializer = $this->createMock(SerializerInterface::class);
        $factory = $this->createMock(\App\Bundle\OrderBundle\Service\PaymentRequestFactory::class);

        $response = $this->createMock(ResponseInterface::class);
        $response->method('getContent')->willReturn(json_encode([
            'Success' => true,
            'PaymentId' => 'PAY-123',
            'PaymentURL' => 'https://secure.tinkoff.ru/pay/abc',
            'Status' => 'NEW',
        ]));

        $client->method('request')->willReturn($response);
        $serializer->method('deserialize')->willReturnCallback(function ($content, $class, $format) {
            if ($class === PaymentResponse::class) {
                $r = new PaymentResponse();
                $r->success = true;
                $r->paymentId = 'PAY-123';
                $r->paymentURL = 'https://secure.tinkoff.ru/pay/abc';
                $r->status = 'NEW';
                return $r;
            }
            return null;
        });

        $client = new TinkoffClient('https://secure.tinkoff.ru/v2/', $factory, $serializer, $client);
        $order = $this->createMock(Order::class);
        $order->method('getId')->willReturn(1);
        $order->method('getTotalAmount')->willReturn(1000);
        $order->method('getUser')->willReturn(null);
        $result = $client->initPayment($order, 'Test', 'ORDER-123');

        $this->assertTrue($result->isSuccess());
        $this->assertSame('PAY-123', $result->getPaymentId());
    }

    public function testInitTimeout(): void
    {
        $client = $this->createMock(HttpClientInterface::class);
        $serializer = $this->createMock(SerializerInterface::class);
        $factory = $this->createMock(\App\Bundle\OrderBundle\Service\PaymentRequestFactory::class);

        $client->method('request')->willThrowException(new TransportException('Timeout'));

        $client = new TinkoffClient('https://secure.tinkoff.ru/v2/', $factory, $serializer, $client);
        $order = $this->createMock(Order::class);
        $order->method('getId')->willReturn(1);
        $order->method('getTotalAmount')->willReturn(1000);
        $order->method('getUser')->willReturn(null);
        $result = $client->initPayment($order, 'Test', 'ORDER-123');

        $this->assertNull($result->isSuccess());
        $this->assertTrue($result->isInitUnknown());
    }

    public function testInitExplicitFailure(): void
    {
        $client = $this->createMock(HttpClientInterface::class);
        $serializer = $this->createMock(SerializerInterface::class);
        $factory = $this->createMock(\App\Bundle\OrderBundle\Service\PaymentRequestFactory::class);

        $response = $this->createMock(ResponseInterface::class);
        $response->method('getContent')->willReturn(json_encode([
            'Success' => false,
            'ErrorCode' => 100,
            'Message' => 'Invalid terminal',
        ]));

        $client->method('request')->willReturn($response);
        $serializer->method('deserialize')->willReturnCallback(function ($content, $class, $format) {
            if ($class === PaymentResponse::class) {
                $r = new PaymentResponse();
                $r->success = false;
                $r->errorCode = 100;
                $r->errorMessage = 'Invalid terminal';
                return $r;
            }
            return null;
        });

        $client = new TinkoffClient('https://secure.tinkoff.ru/v2/', $factory, $serializer, $client);
        $order = $this->createMock(Order::class);
        $order->method('getId')->willReturn(1);
        $order->method('getTotalAmount')->willReturn(1000);
        $order->method('getUser')->willReturn(null);
        $result = $client->initPayment($order, 'Test', 'ORDER-123');

        $this->assertFalse($result->isSuccess());
        $this->assertFalse($result->isInitUnknown());
    }
}
