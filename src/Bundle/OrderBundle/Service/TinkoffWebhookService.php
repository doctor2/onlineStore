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
use App\Bundle\OrderBundle\Service\PaymentStateService;
use App\Bundle\OrderBundle\TransferObject\Tinkoff\WebhookRequest;
use App\Abstraction\StateMachine\StateMachineInterface;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\LockMode;
use Psr\Log\LoggerInterface;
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
        private string $terminalKey,
        private LoggerInterface $logger,
        private PaymentStateService $paymentStateService,
    ) {
    }

    public function processWebhook(WebhookRequest $webhookRequest, array $rawPayload): void
    {
        $fingerprint = $this->computeFingerprint($rawPayload);

        // Проверяем идемпотентность: уже обработанный дубликат — игнорируем.
        $existing = $this->webhookInboxRepository->findOneBy(['fingerprint' => $fingerprint]);
        if ($existing !== null && $existing->isProcessed()) {
            $this->logger->info('Webhook duplicate already processed', [
                'fingerprint' => $fingerprint,
                'inbox_id' => $existing->getId(),
            ]);

            return;
        }

        // P0.2: Token проверяется ДО создания доверенной Inbox.
        $this->verifyToken($rawPayload);

        $conn = $this->entityManager->getConnection();
        $conn->beginTransaction();

        try {
            // Повторная проверка внутри транзакции (concurrency).
            $inbox = $this->webhookInboxRepository->findOneBy(['fingerprint' => $fingerprint]);

            if ($inbox !== null && $inbox->isProcessed()) {
                $conn->rollBack();

                return;
            }

            if ($inbox === null) {
                $inbox = new WebhookInbox(
                    $rawPayload['OrderId'] ?? null,
                    $rawPayload['PaymentId'] ?? null,
                    $rawPayload['Status'] ?? null,
                    $fingerprint,
                    $rawPayload,
                );
                $this->entityManager->persist($inbox);
                $this->entityManager->flush();
            }

            // PESSIMISTIC_WRITE только внутри активной транзакции.
            $inbox = $this->entityManager->find(WebhookInbox::class, $inbox->getId(), LockMode::PESSIMISTIC_WRITE);

            if ($inbox->isProcessed()) {
                $conn->rollBack();

                return;
            }

            try {
                $this->processPayload($webhookRequest, $inbox);

                $inbox->markProcessed();
                $this->entityManager->persist($inbox);
                $this->entityManager->flush();
                $conn->commit();
            } catch (\Throwable $e) {
                $inbox->markFailed($e->getMessage());
                $this->entityManager->persist($inbox);
                $this->entityManager->flush();
                $conn->rollBack();

                throw $e;
            }
        } catch (\Throwable $e) {
            try {
                $conn->rollBack();
            } catch (\Throwable) {
            }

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

        // P0.3: COMPLETED — дубликаты/устаревшие статусы можно игнорировать.
        // FAILED — НЕ игнорируем автоматически verified CONFIRMED; переход
        // FAILED → COMPLETED через exceptional reconciliation в handleConfirmed().
        if ($transaction->getStatus() === TransactionStatus::INIT_SUCCESS &&
            $payment->getStatus() === PaymentStatus::COMPLETED) {
            return;
        }

        match ($status) {
            'AUTHORIZED' => $this->paymentStateService->authorizePayment($transaction, $payment),
            'CONFIRMED' => $this->paymentStateService->confirmPayment($transaction, $payment),
            'REJECTED', 'DEADLINE_EXPIRED', 'CANCELED' => $this->paymentStateService->failPayment($transaction, $payment),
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
        // P0.4: канонизируем полный raw payload. Рекурсивно сортируем ключи объектов,
        // сохраняем порядок массивов, стабильно сериализуем и считаем SHA-256.
        // Token включается в fingerprint: точный дубликат payload (включая Token)
        // должен давать тот же fingerprint; любое изменение — другой.
        $canonical = self::canonicalizePayload($rawPayload);

        return hash('sha256', json_encode($canonical, JSON_THROW_ON_ERROR));
    }

    /**
     * Рекурсивно канонизировать массив: сортировать ключи объектов,
     * сохранять порядок массивов, стабильно представлять скаляры.
     */
    private static function canonicalizePayload(mixed $value): mixed
    {
        if (is_array($value)) {
            // Проверяем, является ли ассоциативным массивом (объектом JSON)
            $isAssociative = [];
            foreach (array_keys($value) as $key) {
                if (!is_int($key)) {
                    $isAssociative[] = $key;
                }
            }

            if (count($isAssociative) === count($value) && count(array_filter(array_keys($value), 'is_string')) === count($value)) {
                // Ассоциативный массив — рекурсивно канонизируем значения и сортируем ключи
                $sorted = [];
                foreach ($isAssociative as $key) {
                    $sorted[$key] = self::canonicalizePayload($value[$key]);
                }
                ksort($sorted);

                return $sorted;
            }

            // Обычный массив — сохраняем порядок, канонизируем значения
            return array_map(self::canonicalizePayload(...), $value);
        }

        return $value;
    }
}