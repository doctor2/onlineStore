<?php

namespace App\Bundle\OrderBundle\TransferObject\Tinkoff;

use Symfony\Component\Serializer\Attribute\SerializedName;

class GetStateResponse
{
    #[SerializedName('Success')]
    public ?bool $success = null;

    #[SerializedName('ErrorCode')]
    public ?int $errorCode = null;

    #[SerializedName('PaymentId')]
    public ?string $paymentId = null;

    #[SerializedName('OrderId')]
    public ?string $orderId = null;

    #[SerializedName('Status')]
    public ?string $status = null;

    #[SerializedName('Amount')]
    public ?int $amount = null;

    #[SerializedName('Message')]
    public ?string $message = null;

    public function getPaymentId(): ?string
    {
        return $this->paymentId;
    }

    public function getStatus(): ?string
    {
        return $this->status;
    }

    public function isSuccess(): ?bool
    {
        return $this->success;
    }
}