<?php

namespace App\Bundle\OrderBundle\Service;

use App\Bundle\OrderBundle\TransferObject\Tinkoff\CheckOrderRequest;
use App\Bundle\OrderBundle\TransferObject\Tinkoff\CheckOrderResponse;
use App\Bundle\OrderBundle\TransferObject\Tinkoff\GetStateRequest;
use App\Bundle\OrderBundle\TransferObject\Tinkoff\GetStateResponse;
use App\Bundle\OrderBundle\TransferObject\Tinkoff\PaymentRequest;
use App\Bundle\OrderBundle\TransferObject\Tinkoff\PaymentResponse;
use App\Bundle\OrderBundle\Entity\Order;
use Symfony\Component\Serializer\SerializerInterface;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;

class TinkoffClient
{
    private const HTTP_TIMEOUT = 30;

    public function __construct(private string $apiUrl, private PaymentRequestFactory $paymentRequestFactory,
                                private SerializerInterface $serializer, private HttpClientInterface $client)
    {
    }

    public function initPayment(Order $order, string $description, string $tinkoffOrderId): PaymentResponse
    {
        return $this->sendPaymentRequest($this->paymentRequestFactory->createPaymentRequest($order, $description, $tinkoffOrderId));
    }

    public function getState(string $paymentId): GetStateResponse
    {
        try {
            $response = $this->client->request('POST', $this->apiUrl . 'GetState', [
                'json' => [
                    'PaymentId' => $paymentId,
                    'Token' => $this->getStateToken($paymentId),
                ],
                'timeout' => self::HTTP_TIMEOUT,
            ]);

            return $this->serializer->deserialize($response->getContent(), GetStateResponse::class, 'json');
        } catch (ExceptionInterface $e) {
            $response = new GetStateResponse();
            $response->success = false;
            $response->message = 'Ошибка при запросе GetState: ' . $e->getMessage();

            return $response;
        }
    }

    public function checkOrder(string $orderId): CheckOrderResponse
    {
        try {
            $response = $this->client->request('POST', $this->apiUrl . 'CheckOrder', [
                'json' => [
                    'OrderId' => $orderId,
                    'Token' => $this->getCheckOrderToken($orderId),
                ],
                'timeout' => self::HTTP_TIMEOUT,
            ]);

            return $this->serializer->deserialize($response->getContent(), CheckOrderResponse::class, 'json');
        } catch (ExceptionInterface $e) {
            $response = new CheckOrderResponse();
            $response->success = false;
            $response->message = 'Ошибка при запросе CheckOrder: ' . $e->getMessage();

            return $response;
        }
    }

    private function sendPaymentRequest(PaymentRequest $paymentRequest): PaymentResponse
    {
        try {
            $response = $this->client->request('POST', $this->apiUrl . 'Init', [
                'json' => $paymentRequest->toArray(),
                'timeout' => self::HTTP_TIMEOUT,
            ]);

            return $this->handlePaymentResponse($response);
        } catch (TransportExceptionInterface $e) {
            return $this->handlePaymentException($e, isTransport: true);
        } catch (ExceptionInterface $e) {
            return $this->handlePaymentException($e, isTransport: false);
        }
    }

    private function getStateToken(string $paymentId): string
    {
        $params = [
            'PaymentId' => $paymentId,
            'Password' => $this->paymentRequestFactory->getMerchantPass(),
        ];

        ksort($params);

        return hash('sha256', implode('', array_values($params)));
    }

    private function getCheckOrderToken(string $orderId): string
    {
        $params = [
            'OrderId' => $orderId,
            'Password' => $this->paymentRequestFactory->getMerchantPass(),
        ];

        ksort($params);

        return hash('sha256', implode('', array_values($params)));
    }

    private function handlePaymentResponse($response): PaymentResponse
    {
        $statusCode = $response->getStatusCode();

        // HTTP 5xx — серверная ошибка Tinkoff, результат Init неопределён.
        if ($statusCode >= 500) {
            return $this->createPaymentResponse(
                success: null,
                message: sprintf('Tinkoff вернул HTTP %d — результат Init неопределён', $statusCode)
            );
        }

        $paymentResponse = $this->serializer->deserialize($response->getContent(), PaymentResponse::class, 'json');

        if ($paymentResponse->isSuccess() === null) {
            return $this->createPaymentResponse(
                success: false,
                message: 'Неопределённый результат Init'
            );
        }

        return $paymentResponse;
    }

    private function handlePaymentException(ExceptionInterface $e, bool $isTransport): PaymentResponse
    {
        if ($isTransport) {
            return $this->createPaymentResponse(
                success: null,
                message: 'Таймаут или ошибка сети при обращении к Tinkoff: ' . $e->getMessage()
            );
        }

        return $this->createPaymentResponse(
            success: false,
            message: 'Ошибка при отправке запроса: ' . $e->getMessage()
        );
    }

    private function createPaymentResponse(?bool $success, string $message): PaymentResponse
    {
        $paymentResponse = new PaymentResponse();
        $paymentResponse->success = $success;
        $paymentResponse->errorMessage = $message;

        return $paymentResponse;
    }
}
