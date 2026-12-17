<?php

namespace App\Bundle\OrderBundle\Message\Payment\Handler;

use App\Bundle\OrderBundle\Entity\Enum\OrderStatus;
use App\Bundle\OrderBundle\Entity\Enum\PaymentStatus;
use App\Bundle\OrderBundle\Entity\Enum\PaymentStatusTransitions;
use App\Bundle\OrderBundle\Entity\Enum\TransactionStatus;
use App\Bundle\OrderBundle\Entity\Order;
use App\Bundle\OrderBundle\Entity\Payment;
use App\Bundle\OrderBundle\Entity\Transaction;
use App\Bundle\OrderBundle\Message\Payment\RetryPaymentMessage;
use App\Bundle\OrderBundle\Repository\PaymentRepository;
use App\Bundle\OrderBundle\Service\TinkoffClient;
use App\Bundle\OrderBundle\TransferObject\Tinkoff\PaymentResponse;
use App\Abstraction\StateMachine\StateMachineInterface;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\LockMode;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
class RetryPaymentHandler
{
    public function __construct(
        private TinkoffClient $tinkoffClient,
        private EntityManagerInterface $entityManager,
        private StateMachineInterface $stateMachine,
        private PaymentRepository $paymentRepository
    ) {
    }

    public function __invoke(RetryPaymentMessage $message): PaymentResponse
    {
        /** @var Payment $oldPayment */
        $oldPayment = $message->getPayment();
        $order = $oldPayment->getOrder();

        if ($order->getStatus() !== OrderStatus::PENDING->value) {
            $response = new PaymentResponse();
            $response->success = false;
            $response->errorMessage = 'Order is not pending';

            return $response;
        }

        $conn = $this->entityManager->getConnection();
        $conn->beginTransaction();

        try {
            $lockResult = $conn->executeUpdate('SELECT GET_LOCK(:lock_name, 10)', [
                'lock_name' => 'payment_retry_' . $order->getId(),
            ], ['lock_name' => \PDO::PARAM_STR]);

            if ((int)$lockResult !== 1) {
                $conn->rollBack();

                $response = new PaymentResponse();
                $response->success = false;
                $response->errorMessage = 'Не удалось получить блокировку повторной оплаты';

                return $response;
            }

            $existingPayments = $this->paymentRepository->findBy(['order' => $order]);

            foreach ($existingPayments as $existingPayment) {
                if (!in_array($existingPayment->getStatus(), [PaymentStatus::COMPLETED->value, PaymentStatus::FAILED->value], true)) {
                    $conn->executeUpdate('SELECT RELEASE_LOCK(:lock_name)', [
                        'lock_name' => 'payment_retry_' . $order->getId(),
                    ]);
                    $conn->rollBack();

                    $response = new PaymentResponse();
                    $response->success = false;
                    $response->errorMessage = 'У заказа уже есть активная попытка оплаты';

                    return $response;
                }
            }

            $newPaymentIntentId = uniqid('retry_', true);

            $newPayment = new Payment($order, $oldPayment->getPaymentMethod(), $newPaymentIntentId);
            $this->entityManager->persist($newPayment);
            $this->entityManager->flush();

            $tinkoffOrderId = $this->generateTinkoffOrderId();

            $transaction = new Transaction($newPayment, $tinkoffOrderId);
            $this->entityManager->persist($transaction);
            $this->entityManager->flush();

            $conn->executeUpdate('SELECT RELEASE_LOCK(:lock_name)', [
                'lock_name' => 'payment_retry_' . $order->getId(),
            ]);
            $conn->commit();
        } catch (\Throwable $e) {
            try {
                $conn->executeUpdate('SELECT RELEASE_LOCK(:lock_name)', [
                    'lock_name' => 'payment_retry_' . $order->getId(),
                ]);
            } catch (\Throwable) {
            }
            $conn->rollBack();

            throw $e;
        }

        $conn->beginTransaction();
        try {
            $transaction = $this->entityManager->find(Transaction::class, $transaction->getId(), LockMode::PESSIMISTIC_WRITE);

            if (!$transaction->canClaim()) {
                $conn->rollBack();

                $response = new PaymentResponse();
                $response->success = false;
                $response->status = $transaction->getStatus()->value;
                $response->errorMessage = 'Transaction not claimable';

                return $response;
            }

            $claimedVersion = $transaction->getVersion();
            $transaction->markInFlight();
            $this->entityManager->flush();
            $conn->commit();
        } catch (\Throwable $e) {
            $conn->rollBack();
            throw $e;
        }

        $paymentResponse = $this->tinkoffClient->initPayment(
            $order,
            'Повторная оплата заказа #' . $order->getId(),
            $transaction->getTinkoffOrderId()
        );

        $conn->beginTransaction();
        try {
            $transaction = $this->entityManager->find(Transaction::class, $transaction->getId(), LockMode::PESSIMISTIC_WRITE);

            if ($transaction->getVersion() !== $claimedVersion + 1) {
                $conn->rollBack();

                $response = new PaymentResponse();
                $response->success = false;
                $response->errorMessage = 'Transaction was modified by another handler';

                return $response;
            }

            $newPayment = $transaction->getPayment();

            if ($paymentResponse->isSuccess() === true && $paymentResponse->getPaymentId() !== null) {
                $transaction->setExternalId($paymentResponse->getPaymentId());
                $transaction->markInitSuccess();
                $this->entityManager->flush();

                $this->stateMachine->apply($newPayment, PaymentStatusTransitions::GRAPH, PaymentStatusTransitions::TRANSITION_INIT);
                $this->entityManager->flush();
                $conn->commit();
            } elseif ($paymentResponse->isSuccess() === null) {
                $transaction->markInitUnknown();
                $this->entityManager->flush();
                $conn->commit();
            } else {
                $transaction->markInitFailed();
                $this->entityManager->flush();

                $this->stateMachine->apply($newPayment, PaymentStatusTransitions::GRAPH, PaymentStatusTransitions::TRANSITION_FAIL);
                $this->entityManager->flush();
                $conn->commit();
            }
        } catch (\Throwable $e) {
            $conn->rollBack();
            throw $e;
        }

        return $paymentResponse;
    }

    private function generateTinkoffOrderId(): string
    {
        $data = random_bytes(16);
        $data[6] = chr(ord($data[6]) & 0x0f | 0x40);
        $data[8] = chr(ord($data[8]) & 0x3f | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
    }
}
