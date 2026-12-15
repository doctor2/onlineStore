<?php

namespace App\Bundle\OrderBundle\Message\Payment;

use App\Bundle\OrderBundle\Entity\Payment;
use Symfony\Component\Messenger\Attribute\AsMessage;

#[AsMessage]
class RetryPaymentMessage
{
    private Payment $payment;

    public function __construct(Payment $payment) {
        $this->payment = $payment;
    }

    public function getPayment(): Payment
    {
        return $this->payment;
    }
}
