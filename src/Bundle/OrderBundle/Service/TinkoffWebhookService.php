<?php

namespace App\Bundle\OrderBundle\Service;

use App\Bundle\OrderBundle\Entity\Enum\OrderStatusTransitions;
use App\Bundle\OrderBundle\Entity\Enum\PaymentStatus;
use App\Bundle\OrderBundle\Entity\Enum\PaymentStatusTransitions;
use App\Bundle\OrderBundle\Entity\Enum\TransactionStatus;
use App\Bundle\OrderBundle\Entity\Payment;
use App\Bundle\OrderBundle\Entity\Transaction;
use App\Bundle\OrderBundle\Entity\WebhookInbox;
use App\Bundle\OrderBundle\Repository\TransactionRepository;
use App\Bundle\OrderBundle\Repository\WebhookInboxRepository;
use App\Bundle\OrderBundle\TransferObject\Tinkoff\WebhookRequest;
use App\Abstraction\StateMachine\StateMachineInterface;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class TinkoffWebhookService
{
    public function __construct(
        private TransactionRepository $transactionRepository,
        private WebhookInboxRepository $webhookInboxRepository,
        private EntityManagerInterface $entityManager,
        private StateMachineInterface $stateMachine,
        private string $merchantPass,
        private string $terminalKey
    ) {
    }

    public function processWebhook(WebhookRequest $webhookRequest, array $rawPayload): void
    {
        $fingerprint = $this->computeFingerprint($rawPayload);

        $inbox = $this->webhookInboxRepository->findOneBy(['fingerprint' => $fingerprint]);

        if ($inbox !== null && $inbox->isProcessed()) {
            return;
        }

        if ($inbox === null) {
            $inbox = new WebhookInbox(
                $rawPayload['OrderId'] ?? null,
                $rawPayload['PaymentId'] ?? null,
                $rawPayload['Status'] ?? null,
                $fingerprint,
                $rawPayload
            );
            $this->entityManager->persist($inbox);
            $this->entityManager->flush();
        }

        $this->verifyToken($rawPayload);

        $inbox = $this->entityManager->find(WebhookInbox::class, $inbox->getId(), LockMode::PESSIMISTIC_WRITE);

        if ($inbox->isProcessed()) {
            return;
        }

        try {
            $this->processPayload($webhookRequest, $inbox);

            $inbox->markProcessed();
            $this->entityManager->persist($inbox);
            $this->entityManager->flush();
        } catch (\Throwable $e) {
            $inbox->markFailed($e->getMessage());
            $this->entityManager->persist($inbox);
            $this->entityManager->flush();

            throw $e;
        }
    }

    private function verifyToken(array $rawPayload): void
    {
        $token = $rawPayload['Token'] ?? null;
        if ($token === null) {
            throw new AccessDeniedHttpException('Missing token');
        }

        $params = [];
        foreach ($rawPayload as $key => $value) {
            if ($key === 'Token' || $key === 'Data' || $key === 'Receipt') {
                continue;
            }
            if ($value === null) {
                continue;
            }
            if (is_bool($value)) {
                $params[$key] = $value ? 'true' : 'false';
            } else {
                $params[$key] = (string) $value;
            }
        }

        $params['Password'] = $this->merchantPass;

        ksort($params);

        $expectedToken = hash('sha256', implode('', array_values($params)));

        if (!hash_equals($expectedToken, $token)) {
            throw new AccessDeniedHttpException('Invalid token');
        }
    }

    private function processPayload(WebhookRequest $webhookRequest, WebhookInbox $inbox): void
    {
        $transaction = $this->transactionRepository->findOneBy([
            'externalId' => $webhookRequest->getPaymentId(),
        ]);

        if (!$transaction) {
            $orderId = $webhookRequest->getOrderId();
            if ($orderId !== null) {
                $transaction = $this->transactionRepository->findOneBy([
                    'tinkoffOrderId' => $orderId,
                ]);
            }
        }

        if (!$transaction) {
            throw new NotFoundHttpException('Transaction not found');
        }

        $payment = $transaction->getPayment();
        $order = $payment->getOrder();
        $status = $webhookRequest->getStatus();

        $webhookOrderId = $webhookRequest->getOrderId();
        $tinkoffOrderId = $transaction->getTinkoffOrderId();
        if ($webhookOrderId !== null && $tinkoffOrderId !== null && $webhookOrderId !== $tinkoffOrderId) {
            throw new \DomainException(sprintf(
                'Tinkoff OrderId mismatch: webhook=%s, transaction=%s',
                $webhookOrderId,
                $tinkoffOrderId
            ));
        }

        if ($webhookRequest->getTerminalKey() !== null && $webhookRequest->getTerminalKey() !== $this->terminalKey) {
            throw new \DomainException('TerminalKey mismatch');
        }

        $webhookAmount = $webhookRequest->getAmount();
        if ($webhookAmount !== null) {
            if ($transaction->getAmount() !== null && $webhookAmount !== $transaction->getAmount()) {
                throw new \DomainException(sprintf(
                    'Amount mismatch: webhook=%s, transaction=%s',
                    $webhookAmount,
                    $transaction->getAmount()
                ));
            }
            if ($payment->getAmount() !== null && $webhookAmount !== $payment->getAmount()) {
                throw new \DomainException(sprintf(
                    'Amount mismatch: webhook=%s, payment=%s',
                    $webhookAmount,
                    $payment->getAmount()
                ));
            }
            if ($webhookAmount !== $order->getTotalAmount()) {
                throw new \DomainException(sprintf(
                    'Amount mismatch: webhook=%s, order=%s',
                    $webhookAmount,
                    $order->getTotalAmount()
                ));
            }
        }

        if ($transaction->getStatus() === TransactionStatus::INIT_SUCCESS &&
            ($payment->getStatus() === PaymentStatus::COMPLETED || $payment->getStatus() === PaymentStatus::FAILED)) {
            return;
        }

        match ($status) {
            'AUTHORIZED' => $this->handleAuthorized($transaction, $payment),
            'CONFIRMED' => $this->handleConfirmed($transaction, $payment),
            'REJECTED', 'DEADLINE_EXPIRED', 'CANCELED' => $this->handleFailed($transaction, $payment),
            default => $this->handleUnknownStatus($transaction, $payment, $status),
        };

        $transaction->setTinkoffStatus($status);
        $this->entityManager->flush();
    }

    private function handleAuthorized(Transaction $transaction, Payment $payment): void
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

    private function handleConfirmed(Transaction $transaction, Payment $payment): void
    {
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

    private function handleFailed(Transaction $transaction, Payment $payment): void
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

    private function handleUnknownStatus(Transaction $transaction, Payment $payment, string $status): void
    {
        // Неизвестный статус не меняем — оставляем для ручной проверки.
    }

    private function computeFingerprint(array $rawPayload): string
    {
        $data = [
            'paymentId' => $rawPayload['PaymentId'] ?? null,
            'orderId' => $rawPayload['OrderId'] ?? null,
            'status' => $rawPayload['Status'] ?? null,
            'amount' => $rawPayload['Amount'] ?? null,
            'terminalKey' => $rawPayload['TerminalKey'] ?? null,
            'success' => $rawPayload['Success'] ?? null,
            'errorCode' => $rawPayload['ErrorCode'] ?? null,
        ];

        ksort($data);

        return hash('sha256', json_encode($data, JSON_THROW_ON_ERROR));
    }
}