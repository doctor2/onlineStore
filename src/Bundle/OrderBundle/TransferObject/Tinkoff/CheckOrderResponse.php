<?php

namespace App\Bundle\OrderBundle\TransferObject\Tinkoff;

use Symfony\Component\Serializer\Attribute\SerializedName;

class CheckOrderResponse
{
    #[SerializedName('Success')]
    public ?bool $success = null;

    #[SerializedName('ErrorCode')]
    public ?int $errorCode = null;

    #[SerializedName('Message')]
    public ?string $message = null;

    /**
     * @var CheckOrderPayment[]
     */
    #[SerializedName('Payments')]
    public array $payments = [];

    public function isSuccess(): ?bool
    {
        return $this->success;
    }

    /**
     * @return CheckOrderPayment[]
     */
    public function getPayments(): array
    {
        return $this->payments;
    }
}