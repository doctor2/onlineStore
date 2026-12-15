<?php

namespace App\Bundle\OrderBundle\Message\Payment\Handler;

use App\Bundle\OrderBundle\Entity\Enum\PaymentMethod;
use App\Bundle\OrderBundle\Entity\Enum\PaymentStatusTransitions;
use App\Bundle\OrderBundle\Entity\Order;
use App\Bundle\OrderBundle\Entity\Payment;
use App\Bundle\OrderBundle\Message\Payment\CreatePaymentMessage;
use App\Bundle\OrderBundle\Service\TinkoffClient;
use App\Bundle\OrderBundle\Service\TransactionService;
use App\Bundle\OrderBundle\TransferObject\Tinkoff\PaymentResponse;
use App\Abstraction\StateMachine\StateMachineInterface;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
class CreatePaymentHandler
{
    public function __construct(private TinkoffClient $tinkoffClient, private EntityManagerInterface $entityManager,
                                private TransactionService $transactionService, private StateMachineInterface $stateMachine)
    {}

    public function __invoke(CreatePaymentMessage $message): PaymentResponse
    {
        $order = $this->entityManager->getRepository(Order::class)->find($message->getOrderId());

        $paymentResponse = $this->tinkoffClient->initPayment($order, 'Оплата заказа #' . $order->getId());
        $payment = $this->createPayment($order, $message->getPaymentMethod());

        if ($paymentResponse->isSuccess()) {
            $this->transactionService->createTransaction($payment, $paymentResponse);
            $this->stateMachine->apply($payment, PaymentStatusTransitions::GRAPH, PaymentStatusTransitions::TRANSITION_PROCESS);
        } else {
            $this->stateMachine->apply($payment, PaymentStatusTransitions::GRAPH, PaymentStatusTransitions::TRANSITION_FAIL);
        }

        $this->entityManager->flush();

        return $paymentResponse;
    }

    private function createPayment(Order $order, PaymentMethod $paymentMethod): Payment
    {
        $payment = new Payment($order, $paymentMethod);

        $this->entityManager->persist($payment);
        $this->entityManager->flush();

        return $payment;
    }
}
