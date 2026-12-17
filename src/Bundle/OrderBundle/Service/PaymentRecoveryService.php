<?php

namespace App\Bundle\OrderBundle\Service;

use App\Bundle\OrderBundle\Entity\Enum\OrderStatus;
use App\Bundle\OrderBundle\Entity\Enum\OrderStatusTransitions;
use App\Bundle\OrderBundle\Entity\Enum\PaymentStatus;
use App\Bundle\OrderBundle\Entity\Enum\PaymentStatusTransitions;
use App\Bundle\OrderBundle\Entity\Enum\TransactionStatus;
use App\Bundle\OrderBundle\Entity\Payment;
use App\Bundle\OrderBundle\Entity\Transaction;
use App\Bundle\OrderBundle\TransferObject\Tinkoff\CheckOrderResponse;
use App\Bundle\OrderBundle\TransferObject\Tinkoff\GetStateResponse;
use App\Abstraction\StateMachine\StateMachineInterface;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\LockMode;

class PaymentRecoveryService
{
    private const STUCK_AFTER_HOURS = 1;
    private const MAX_ATTEMPTS = 5;

    public function __construct(
        private TinkoffClient $tinkoffClient,
        private EntityManagerInterface $entityManager,
        private StateMachineInterface $stateMachine
    ) {
    }

    public function recoverStuckPayments(): array
    {
        error_log("DEBUG recoverStuckPayments called");

        $results = [];

        // Находим Transaction в статусе init_in_flight с истёкшим lease или init_unknown
        $stuckTransactions = $this->entityManager->getRepository(Transaction::class)->createQueryBuilder('t')
            ->where('t.status IN (:statuses)')
            ->andWhere('t.updatedAt < :cutoff')
            ->setParameter('statuses', [
                TransactionStatus::INIT_IN_FLIGHT->value,
                TransactionStatus::INIT_UNKNOWN->value,
            ])
            ->setParameter('cutoff', new \DateTimeImmutable("-" . self::STUCK_AFTER_HOURS . " hours"))
            ->getQuery()
            ->getResult();

        foreach ($stuckTransactions as $transaction) {
            $payment = $transaction->getPayment();
            $result = $this->recoverTransaction($transaction);
            $results[] = [
                'payment_id' => $payment->getId(),
                'tinkoff_order_id' => $transaction->getTinkoffOrderId(),
                'result' => $result,
            ];
        }

        return $results;
    }

    private function recoverTransaction(Transaction $transaction): string
    {
        // Атомарный claim с fencing
        $conn = $this->entityManager->getConnection();
        $conn->beginTransaction();

        try {
            $transaction = $this->entityManager->find(Transaction::class, $transaction->getId(), LockMode::PESSIMISTIC_WRITE);

            if (!$transaction->canClaim()) {
                $conn->rollBack();

                return 'not_claimable';
            }

            $claimedVersion = $transaction->getVersion();
            $attemptNumber = ($transaction->getAttemptNumber() ?? 0) + 1;

            if ($attemptNumber > self::MAX_ATTEMPTS) {
                $conn->rollBack();

                return 'max_attempts_exceeded';
            }

            $transaction->setAttemptNumber($attemptNumber);
            $transaction->markInFlight();
            $this->entityManager->flush();
            $conn->commit();
        } catch (\Throwable $e) {
            $conn->rollBack();

            return 'claim_failed: ' . $e->getMessage();
        }

        $tinkoffOrderId = $transaction->getTinkoffOrderId();
        error_log("DEBUG tinkoffOrderId=" . var_export($tinkoffOrderId, true));

        if ($tinkoffOrderId === null) {
            return 'no_tinkoff_order_id';
        }

        error_log("DEBUG calling checkOrder");
        $checkOrderResponse = $this->tinkoffClient->checkOrder($tinkoffOrderId);
        error_log("DEBUG checkOrder success=" . var_export($checkOrderResponse->isSuccess(), true));

        if (!$checkOrderResponse->isSuccess()) {
            return 'check_order_failed: ' . $checkOrderResponse->message;
        }

        $payments = $checkOrderResponse->getPayments();
        error_log("DEBUG payments count=" . count($payments));

        if (count($payments) === 0) {
            return 'no_operations_found';
        }

        if (count($payments) > 1) {
            return 'multiple_operations_conflict';
        }

        $tinkoffPaymentId = $payments[0]->getPaymentId();
        error_log("DEBUG tinkoffPaymentId=" . var_export($tinkoffPaymentId, true));

        if ($tinkoffPaymentId === null) {
            return 'no_payment_id';
        }

        error_log("DEBUG calling getState");
        $getStateResponse = $this->tinkoffClient->getState($tinkoffPaymentId);
        error_log("DEBUG getState success=" . var_export($getStateResponse->isSuccess(), true) . " status=" . var_export($getStateResponse->getStatus(), true));

        if (!$getStateResponse->isSuccess()) {
            return 'get_state_failed: ' . $getStateResponse->message;
        }

        error_log("DEBUG about to call updateFromGetState, claimedVersion=$claimedVersion");

        $this->updateFromGetState($transaction, $getStateResponse, $claimedVersion);

        return 'recovered: ' . $getStateResponse->getStatus();
    }

    private function updateFromGetState(Transaction $transaction, GetStateResponse $response, int $claimedVersion): void
    {
        error_log("DEBUG updateFromGetState called, claimedVersion=$claimedVersion, txVersion=" . $transaction->getVersion());

        $conn = $this->entityManager->getConnection();
        $conn->beginTransaction();

        try {
            $transaction = $this->entityManager->find(Transaction::class, $transaction->getId(), LockMode::PESSIMISTIC_WRITE);

            if ($transaction->getVersion() !== $claimedVersion + 1) {
                $conn->rollBack();

                return;
            }

            $payment = $transaction->getPayment();
            $transaction->setExternalId($response->getPaymentId());

            $status = $response->getStatus();

            match ($status) {
                'CONFIRMED' => $this->confirmPayment($transaction, $payment),
                'AUTHORIZED' => $this->authorizePayment($transaction, $payment),
                'REJECTED', 'DEADLINE_EXPIRED', 'CANCELED' => $this->failPayment($transaction, $payment),
                default => null,
            };

            $this->entityManager->flush();
            $conn->commit();
        } catch (\Throwable $e) {
            $conn->rollBack();

            throw $e;
        }
    }

    private function confirmPayment(Transaction $transaction, Payment $payment): void
    {
        error_log("DEBUG confirmPayment called, status=" . $payment->getStatus());

        if ($payment->getStatus() === PaymentStatus::COMPLETED) {
            return;
        }

        $wasFailed = $payment->getStatus() === PaymentStatus::FAILED;

        if ($wasFailed) {
            error_log(sprintf(
                'PAYMENT_ANOMALY: payment=%d order=%d local=FAILED but tinkoff=CONFIRMED',
                $payment->getId(),
                $payment->getOrder()->getId()
            ));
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

    private function authorizePayment(Transaction $transaction, Payment $payment): void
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

    private function failPayment(Transaction $transaction, Payment $payment): void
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
