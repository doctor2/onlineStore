<?php

namespace App\Tests\Unit\Bundle\OrderBundle;

use App\Bundle\CoreBundle\Entity\User;
use App\Bundle\OrderBundle\Entity\Enum\PaymentMethod;
use App\Bundle\OrderBundle\Entity\Enum\PaymentStatus;
use App\Bundle\OrderBundle\Entity\Enum\PaymentStatusTransitions;
use App\Bundle\OrderBundle\Entity\Enum\TransactionStatus;
use App\Bundle\OrderBundle\Entity\Order;
use App\Bundle\OrderBundle\Entity\Payment;
use App\Bundle\OrderBundle\Entity\Transaction;
use App\Bundle\OrderBundle\Message\Payment\CreatePaymentMessage;
use App\Bundle\OrderBundle\Service\TinkoffClient;
use App\Bundle\OrderBundle\TransferObject\Tinkoff\PaymentResponse;
use App\Abstraction\StateMachine\StateMachineInterface;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;

class CreatePaymentHandlerTest extends TestCase
{
    public function testPaymentCreatedWithInitiatedStatus(): void
    {
        $order = $this->createMock(Order::class);
        $order->method('getId')->willReturn(1);
        $order->method('getTotalAmount')->willReturn(1000);
        $order->method('getUser')->willReturn($this->createMock(User::class));

        $payment = new Payment($order, PaymentMethod::BY_CARD, 'intent-123');

        $this->assertSame(PaymentStatus::INITIATED->value, $payment->getStatus());
        $this->assertSame('intent-123', $payment->getPaymentIntentId());
    }

    public function testTransactionReadyToInit(): void
    {
        $payment = new Payment(
            $this->createMock(Order::class),
            PaymentMethod::BY_CARD,
            'intent-123'
        );

        $transaction = new Transaction($payment, 'tinkoff-order-123');

        $this->assertTrue($transaction->canClaim());
        $this->assertSame(TransactionStatus::READY_TO_INIT, $transaction->getStatus());
        $this->assertSame('tinkoff-order-123', $transaction->getTinkoffOrderId());
    }

    public function testCannotClaimAfterInFlight(): void
    {
        $payment = new Payment(
            $this->createMock(Order::class),
            PaymentMethod::BY_CARD,
            'intent-123'
        );

        $transaction = new Transaction($payment, 'tinkoff-order-123');
        $transaction->markInFlight();

        $this->assertFalse($transaction->canClaim());
    }

    public function testPaymentMarkAwaitingResult(): void
    {
        $payment = new Payment(
            $this->createMock(Order::class),
            PaymentMethod::BY_CARD,
            'intent-123'
        );

        $payment->setStatus(PaymentStatus::AWAITING_RESULT->value);

        $this->assertSame(PaymentStatus::AWAITING_RESULT->value, $payment->getStatus());
    }

    public function testPaymentMarkCompleted(): void
    {
        $payment = new Payment(
            $this->createMock(Order::class),
            PaymentMethod::BY_CARD,
            'intent-123'
        );

        $payment->setStatus(PaymentStatus::COMPLETED->value);
        $payment->setPaymentDate(new \DateTimeImmutable());

        $this->assertSame(PaymentStatus::COMPLETED->value, $payment->getStatus());
        $this->assertNotNull($payment->getPaymentDate());
    }

    public function testPaymentMarkFailed(): void
    {
        $payment = new Payment(
            $this->createMock(Order::class),
            PaymentMethod::BY_CARD,
            'intent-123'
        );

        $payment->setStatus(PaymentStatus::FAILED->value);

        $this->assertSame(PaymentStatus::FAILED->value, $payment->getStatus());
    }
}
