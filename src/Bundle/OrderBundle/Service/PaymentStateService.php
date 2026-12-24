<?php

namespace App\Bundle\OrderBundle\Service;

use App\Bundle\OrderBundle\Entity\Enum\OrderStatus;
use App\Bundle\OrderBundle\Entity\Enum\OrderStatusTransitions;
use App\Bundle\OrderBundle\Entity\Enum\PaymentStatus;
use App\Bundle\OrderBundle\Entity\Enum\PaymentStatusTransitions;
use App\Bundle\OrderBundle\Entity\Payment;
use App\Bundle\OrderBundle\Entity\Transaction;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use App\Abstraction\StateMachine\StateMachineInterface;

class PaymentStateService
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private StateMachineInterface $stateMachine,
        private LoggerInterface $logger,
    ) {
    }

    public function confirmPayment(Transaction $transaction, Payment $payment): void
    {
        if ($payment->getStatus() === PaymentStatus::COMPLETED) {
            return;
        }

        $wasFailed = $payment->getStatus() === PaymentStatus::FAILED;

        if ($wasFailed) {
            $this->logger->critical('PAYMENT_ANOMALY: local=FAILED but tinkoff=CONFIRMED', [
                'payment_id' => $payment->getId(),
                'order_id' => $payment->getOrder()->getId(),
            ]);
        }

        if (!$this->stateMachine->can($payment, PaymentStatusTransitions::GRAPH, PaymentStatusTransitions::TRANSITION_COMPLETE)) {
            if ($wasFailed) {
                $payment->setStatus(PaymentStatus::COMPLETED->value);
                $payment->setPaymentDate(new \DateTimeImmutable());

                $order = $payment->getOrder();
                if ($order->getStatus() !== OrderStatus::PAID->value) {
                    $order->setStatus(OrderStatus::PAID->value);
                }

                $transaction->markInitSuccess();
                $this->entityManager->flush();

                return;
            }

            throw new \DomainException(sprintf(
                'Payment %d cannot transition to completed (current: %s)',
                $payment->getId(),
                $payment->getStatus()
            ));
        }

        $this->stateMachine->apply($payment, PaymentStatusTransitions::GRAPH, PaymentStatusTransitions::TRANSITION_COMPLETE);
        $payment->setPaymentDate(new \DateTimeImmutable());

        $order = $payment->getOrder();

        if ($order->getStatus() !== OrderStatus::PAID->value) {
            if (!$this->stateMachine->can($order, OrderStatusTransitions::GRAPH, OrderStatusTransitions::TRANSITION_PAY)) {
                throw new \DomainException(sprintf(
                    'Order %d cannot transition to paid (current: %s)',
                    $order->getId(),
                    $order->getStatus()
                ));
            }

            $this->stateMachine->apply($order, OrderStatusTransitions::GRAPH, OrderStatusTransitions::TRANSITION_PAY);
        }

        $transaction->markInitSuccess();
        $this->entityManager->flush();
    }

    public function authorizePayment(Transaction $transaction, Payment $payment): void
    {
        if ($payment->getStatus() === PaymentStatus::COMPLETED || $payment->getStatus() === PaymentStatus::FAILED) {
            return;
        }

        if ($payment->getStatus() === PaymentStatus::AWAITING_RESULT) {
            return;
        }

        if (!$this->stateMachine->can($payment, PaymentStatusTransitions::GRAPH, PaymentStatusTransitions::TRANSITION_INIT)) {
            throw new \DomainException(sprintf(
                'Payment %d cannot transition to awaiting_result (current: %s)',
                $payment->getId(),
                $payment->getStatus()
            ));
        }

        $this->stateMachine->apply($payment, PaymentStatusTransitions::GRAPH, PaymentStatusTransitions::TRANSITION_INIT);
        $this->entityManager->flush();
    }

    public function failPayment(Transaction $transaction, Payment $payment): void
    {
        if ($payment->getStatus() === PaymentStatus::FAILED) {
            return;
        }

        if (!$this->stateMachine->can($payment, PaymentStatusTransitions::GRAPH, PaymentStatusTransitions::TRANSITION_FAIL)) {
            throw new \DomainException(sprintf(
                'Payment %d cannot transition to failed (current: %s)',
                $payment->getId(),
                $payment->getStatus()
            ));
        }

        $this->stateMachine->apply($payment, PaymentStatusTransitions::GRAPH, PaymentStatusTransitions::TRANSITION_FAIL);
        $this->entityManager->flush();
    }
}