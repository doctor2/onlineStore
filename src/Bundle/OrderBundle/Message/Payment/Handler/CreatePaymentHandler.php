<?php

namespace App\Bundle\OrderBundle\Message\Payment\Handler;

use App\Bundle\OrderBundle\Entity\Enum\OrderStatus;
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
use Doctrine\ORM\LockMode;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
class CreatePaymentHandler
{
    public function __construct(private TinkoffClient $tinkoffClient, private EntityManagerInterface $entityManager,
                                private StateMachineInterface $stateMachine)
    {
    }

    public function __invoke(CreatePaymentMessage $message): PaymentResponse
    {
        $order = $this->entityManager->getRepository(Order::class)->find($message->getOrderId());

        if (!$order) {
            $response = new PaymentResponse();
            $response->success = false;
            $response->errorMessage = 'Заказ не найден';

            return $response;
        }

        // Запрет создания оплаты для заказа, не в PENDING
        if ($order->getStatus() !== OrderStatus::PENDING->value) {
            $response = new PaymentResponse();
            $response->success = false;
            $response->errorMessage = 'Заказ не в статусе ожидания оплаты';

            return $response;
        }
        $conn = $this->entityManager->getConnection();
        $lockName = 'payment_create_' . $message->getOrderId();

        // P1.3: Надёжное скалярное получение GET_LOCK.
        $conn->beginTransaction();
        $lockAcquired = false;
        try {
            $lockResult = $conn->executeQuery('SELECT GET_LOCK(:lock_name, 10)', [
                'lock_name' => $lockName,
            ], ['lock_name' => \PDO::PARAM_STR])->fetchOne();

            if ((int) $lockResult !== 1) {
                $conn->rollBack();

                $response = new PaymentResponse();
                $response->success = false;
                $response->errorMessage = 'Не удалось получить блокировку создания платежа';

                return $response;
            }

            $lockAcquired = true;

            // После блокировки повторно загружаем Order и проверяем актуальный статус.
            $order = $this->entityManager->getRepository(Order::class)->find($message->getOrderId());
            if ($order->getStatus() !== OrderStatus::PENDING->value) {
                $conn->rollBack();

                $response = new PaymentResponse();
                $response->success = false;
                $response->errorMessage = 'Заказ больше не в статусе ожидания оплаты';

                return $response;
            }

            $existingPayments = $this->entityManager->getRepository(Payment::class)
                ->findBy(['order' => $order]);

            foreach ($existingPayments as $existingPayment) {
                if ($existingPayment->getPaymentIntentId() === $message->getPaymentIntentId()) {
                    // P1.4: Дубликат intent — не возвращаем success без URL.
                    $existingStatus = $existingPayment->getStatus()->value;
                    $conn->rollBack();

                    $response = new PaymentResponse();
                    if ($existingStatus === PaymentStatus::COMPLETED->value) {
                        $response->success = false;
                        $response->errorMessage = 'Оплата уже выполнена';
                    } elseif ($existingStatus === PaymentStatus::FAILED->value) {
                        $response->success = false;
                        $response->errorMessage = 'Предыдущая попытка оплаты завершилась ошибкой';
                    } else {
                        $response->success = false;
                        $response->errorMessage = 'У заказа уже есть активная попытка оплаты';
                    }

                    return $response;
                }

                if (!in_array($existingPayment->getStatus(), [PaymentStatus::COMPLETED->value, PaymentStatus::FAILED->value], true)) {
                    $conn->rollBack();

                    $response = new PaymentResponse();
                    $response->success = false;
                    $response->errorMessage = 'У заказа уже есть активная попытка оплаты';

                    return $response;
                }
            }

            $tinkoffOrderId = $this->generateTinkoffOrderId();

            $payment = new Payment($order, $message->getPaymentMethod(), $message->getPaymentIntentId());
            $this->entityManager->persist($payment);
            $this->entityManager->flush();

            $transaction = new Transaction($payment, $tinkoffOrderId);
            $this->entityManager->persist($transaction);
            $this->entityManager->flush();

            $conn->commit();
        } catch (\Throwable $e) {
            if ($lockAcquired) {
                try {
                    $conn->executeQuery('SELECT RELEASE_LOCK(:lock_name)', [
                        'lock_name' => $lockName,
                    ]);
                } catch (\Throwable) {
                }
            }
            try {
                $conn->rollBack();
            } catch (\Throwable) {
            }

            throw $e;
        }

        // Шаг 2: Атомарный claim Transaction с lease
        $conn->beginTransaction();
        try {
            $transaction = $this->entityManager->find(Transaction::class, $transaction->getId(), LockMode::PESSIMISTIC_WRITE);

            if (!$transaction->canClaim()) {
                $conn->rollBack();

                $response = new PaymentResponse();
                $response->success = false;
                $response->status = $transaction->getStatus()->value;
                $response->errorMessage = 'Transaction already claimed';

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

        // Шаг 3: HTTP-запрос к Tinkoff (без блокировки БД)
        $paymentResponse = $this->tinkoffClient->initPayment(
            $order,
            'Оплата заказа #' . $order->getId(),
            $transaction->getTinkoffOrderId()
        );

        // Шаг 4: Обновление статуса с fencing — проверяем версию после HTTP-запроса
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

            $payment = $transaction->getPayment();

            if ($paymentResponse->isSuccess() === true && $paymentResponse->getPaymentId() !== null) {
                $transaction->setExternalId($paymentResponse->getPaymentId());
                $transaction->markInitSuccess();
                $this->entityManager->flush();

                $this->stateMachine->apply($payment, PaymentStatusTransitions::GRAPH, PaymentStatusTransitions::TRANSITION_INIT);
                $this->entityManager->flush();
                $conn->commit();

                return $paymentResponse;
            } elseif ($paymentResponse->isSuccess() === null) {
                $transaction->markInitUnknown();
                $this->entityManager->flush();
                $conn->commit();

                return $paymentResponse;
            } else {
                $transaction->markInitFailed();
                $this->entityManager->flush();

                $this->stateMachine->apply($payment, PaymentStatusTransitions::GRAPH, PaymentStatusTransitions::TRANSITION_FAIL);
                $this->entityManager->flush();
                $conn->commit();

                return $paymentResponse;
            }
        } catch (\Throwable $e) {
            $conn->rollBack();
            throw $e;
        }
    }

    private function generateTinkoffOrderId(): string
    {
        $data = random_bytes(16);
        $data[6] = chr(ord($data[6]) & 0x0f | 0x40);
        $data[8] = chr(ord($data[8]) & 0x3f | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
    }
}
