<?php

namespace App\Bundle\OrderBundle\Service;

use App\Bundle\OrderBundle\Entity\Order;
use App\Bundle\OrderBundle\TransferObject\Tinkoff\PaidProductData;
use App\Bundle\OrderBundle\TransferObject\Tinkoff\PaymentRequest;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

class PaymentRequestFactory
{
    public const TAX = 'vat10';
    public const TAXATION = 'osn';

    public function __construct(private string $terminalKey, private string $merchantPass, private string $merchantEmail,
                                private string $merchantPhone, private UrlGeneratorInterface $urlGenerator)
    {
    }

    public function createPaymentRequest(Order $order, string $description, string $tinkoffOrderId): PaymentRequest
    {
        $successUrl = $this->urlGenerator->generate('api_order_success', [], UrlGeneratorInterface::ABSOLUTE_URL);
        $failureUrl = $this->urlGenerator->generate('api_order_failure', [], UrlGeneratorInterface::ABSOLUTE_URL);
        $notificationUrl = $this->urlGenerator->generate('tinkoff_webhook', [], UrlGeneratorInterface::ABSOLUTE_URL);

        $paymentRequest = new PaymentRequest($this->terminalKey, $this->merchantPass,
            $order->getTotalAmount(), $tinkoffOrderId, $description, $successUrl, $failureUrl, $notificationUrl
        );

        $paymentRequest->setCustomerData($order->getUser()->getEmail(), null);

        $paymentRequest->setReceiptData($this->merchantEmail, $this->merchantPhone, self::TAXATION, $this->getPaidProductsData($order));

        return $paymentRequest;
    }

    public function getMerchantPass(): string
    {
        return $this->merchantPass;
    }

    public function generateTinkoffOrderId(): string
    {
        $data = random_bytes(16);
        $data[6] = chr(ord($data[6]) & 0x0f | 0x40); // set version to 4
        $data[8] = chr(ord($data[8]) & 0x3f | 0x80); // set bits 6-7 to 10

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
    }

    private function getPaidProductsData(Order $order): array
    {
        $items = [];

        foreach ($order->getOrderItems() as $item) {
            $items[] = new PaidProductData($item, self::TAX);
        }

        return $items;
    }
}
