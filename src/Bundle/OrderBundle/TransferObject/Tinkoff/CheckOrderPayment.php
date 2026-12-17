<?php

namespace App\Bundle\OrderBundle\TransferObject\Tinkoff;

use Symfony\Component\Serializer\Attribute\SerializedName;

class CheckOrderPayment
{
    #[SerializedName('PaymentId')]
    public ?string $paymentId = null;

    #[SerializedName('OrderId')]
    public ?string $orderId = null;

    #[SerializedName('Status')]
    public ?string $status = null;

    #[SerializedName('Amount')]
    public ?int $amount = null;

    public function getPaymentId(): ?string
    {
        return $this->paymentId;
    }

    public function getStatus(): ?string
    {
        return $this->status;
    }
}