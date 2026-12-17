<?php

namespace App\Bundle\OrderBundle\TransferObject\Tinkoff;

use Symfony\Component\Serializer\Attribute\SerializedName;

readonly class CheckOrderRequest
{
    #[SerializedName('OrderId')]
    public string $orderId;

    public function getOrderId(): string
    {
        return $this->orderId;
    }
}