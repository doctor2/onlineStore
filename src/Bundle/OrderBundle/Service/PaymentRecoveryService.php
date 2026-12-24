<?php

namespace App\Bundle\OrderBundle\Service;

use App\Bundle\OrderBundle\Entity\Enum\OrderStatus;
use App\Bundle\OrderBundle\Entity\Enum\OrderStatusTransitions;
use App\Bundle\OrderBundle\Entity\Enum\PaymentStatus;
use App\Bundle\OrderBundle\Entity\Enum\PaymentStatusTransitions;
use App\Bundle\OrderBundle\Entity\Enum\TransactionStatus;
use App\Bundle\OrderBundle\Entity\Payment;
use App\Bundle\OrderBundle\Entity\Transaction;
use App\Bundle\OrderBundle\Service\PaymentStateService;
use App\Bundle\OrderBundle\TransferObject\Tinkoff\CheckOrderResponse;
use App\Bundle\OrderBundle\TransferObject\Tinkoff\GetStateResponse;
use App\Abstraction\StateMachine\StateMachineInterface;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\LockMode;
use Psr\Log\LoggerInterface;

class PaymentRecoveryService
{
    private const STUCK_AFTER_HOURS = 1;
    private const MAX_ATTEMPTS = 5;

    public function __construct(
        private TinkoffClient $tinkoffClient,
        private EntityManagerInterface $entityManager,
        private StateMachineInterface $stateMachine,
        private LoggerInterface $logger,
        private PaymentStateService $paymentStateService,
    ) {
    }

    public function recoverStuckPayments(): array
    {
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

        if ($tinkoffOrderId === null) {
            return 'no_tinkoff_order_id';
        }

        $checkOrderResponse = $this->tinkoffClient->checkOrder($tinkoffOrderId);

        if (!$checkOrderResponse->isSuccess()) {
            return 'check_order_failed: ' . $checkOrderResponse->message;
        }

        $payments = $checkOrderResponse->getPayments();

        if (count($payments) === 0) {
            return 'no_operations_found';
        }

        if (count($payments) > 1) {
            return 'multiple_operations_conflict';
        }

        $tinkoffPaymentId = $payments[0]->getPaymentId();

        if ($tinkoffPaymentId === null) {
            return 'no_payment_id';
        }

        $getStateResponse = $this->tinkoffClient->getState($tinkoffPaymentId);

        if (!$getStateResponse->isSuccess()) {
            return 'get_state_failed: ' . $getStateResponse->message;
        }

        $this->updateFromGetState($transaction, $getStateResponse, $claimedVersion);

        return 'recovered: ' . $getStateResponse->getStatus();
    }

    private function updateFromGetState(Transaction $transaction, GetStateResponse $response, int $claimedVersion): void
    {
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
                'CONFIRMED' => $this->paymentStateService->confirmPayment($transaction, $payment),
                'AUTHORIZED' => $this->paymentStateService->authorizePayment($transaction, $payment),
                'REJECTED', 'DEADLINE_EXPIRED', 'CANCELED' => $this->paymentStateService->failPayment($transaction, $payment),
                default => null,
            };

            $this->entityManager->flush();
            $conn->commit();
        } catch (\Throwable $e) {
            $conn->rollBack();

            throw $e;
        }
    }
}
