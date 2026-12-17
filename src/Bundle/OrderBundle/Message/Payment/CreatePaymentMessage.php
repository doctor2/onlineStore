<?php

namespace App\Bundle\OrderBundle\Message\Payment;

use App\Bundle\CoreBundle\Validator\Constraints\EntityExists\EntityExists;
use App\Bundle\OrderBundle\Entity\Enum\PaymentMethod;
use Symfony\Component\Messenger\Attribute\AsMessage;
use Symfony\Component\Validator\Constraints as Assert;

#[AsMessage]
class CreatePaymentMessage
{
    #[Assert\NotBlank()]
    public ?PaymentMethod $paymentMethod;

    #[EntityExists(message: "Заказ не найден!", entityClass: "\App\Bundle\OrderBundle\Entity\Order")]
    private int $orderId;

    private string $paymentIntentId;

    public function __construct(int $orderId, string $paymentIntentId) {
        $this->orderId = $orderId;
        $this->paymentIntentId = $paymentIntentId;
    }

    public function getPaymentMethod(): PaymentMethod
    {
        return $this->paymentMethod;
    }

    public function getOrderId(): int
    {
        return $this->orderId;
    }

    public function getPaymentIntentId(): string
    {
        return $this->paymentIntentId;
    }
}
