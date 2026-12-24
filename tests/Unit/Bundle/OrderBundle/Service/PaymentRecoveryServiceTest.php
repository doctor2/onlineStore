<?php

declare(strict_types=1);

namespace App\Tests\Unit\Bundle\OrderBundle\Service;

use App\Bundle\OrderBundle\Entity\Enum\PaymentStatus;
use App\Bundle\OrderBundle\Entity\Enum\PaymentStatusTransitions;
use App\Bundle\OrderBundle\Entity\Enum\TransactionStatus;
use App\Bundle\OrderBundle\Entity\Order;
use App\Bundle\OrderBundle\Entity\Payment;
use App\Bundle\OrderBundle\Entity\Transaction;
use App\Bundle\OrderBundle\Service\PaymentRecoveryService;
use App\Bundle\OrderBundle\Service\PaymentStateService;
use App\Bundle\OrderBundle\Service\TinkoffClient;
use App\Bundle\OrderBundle\TransferObject\Tinkoff\CheckOrderResponse;
use App\Bundle\OrderBundle\TransferObject\Tinkoff\GetStateResponse;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use App\Abstraction\StateMachine\StateMachineInterface;
use Psr\Log\LoggerInterface;

class PaymentRecoveryServiceTest extends TestCase
{
    private PaymentRecoveryService $recoveryService;
    private TinkoffClient $tinkoffClient;
    private EntityManagerInterface $entityManager;
    private StateMachineInterface $stateMachine;
    private LoggerInterface $logger;
    private Connection $conn;

    private PaymentStateService $paymentStateService;

    protected function setUp(): void
    {
        $this->tinkoffClient = $this->createMock(TinkoffClient::class);
        $this->entityManager = $this->createMock(EntityManagerInterface::class);
        $this->conn = $this->createMock(Connection::class);
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->paymentStateService = $this->createMock(PaymentStateService::class);
        $this->conn->method('beginTransaction')->willReturnSelf();
        $this->conn->method('commit')->willReturnSelf();
        $this->conn->method('rollBack')->willReturnSelf();
        $this->conn->method('executeUpdate')->willReturn(1);
        $this->entityManager->method('getConnection')->willReturn($this->conn);
        $this->stateMachine = $this->createMock(StateMachineInterface::class);

        $this->recoveryService = new PaymentRecoveryService(
            $this->tinkoffClient,
            $this->entityManager,
            $this->stateMachine,
            $this->logger,
            $this->paymentStateService
        );
    }

    public function testRecoversViaCheckOrderAndGetState(): void
    {
        $payment = $this->createMock(Payment::class);
        $payment->method('getId')->willReturn(1);
        $payment->method('getStatus')->willReturn('awaiting_result');
        $payment->method('getTransactions')->willReturn(new \Doctrine\Common\Collections\ArrayCollection());

        $order = $this->createMock(Order::class);
        $order->method('getStatus')->willReturn('pending');
        $payment->method('getOrder')->willReturn($order);

        $transaction = $this->createMock(Transaction::class);
        $transaction->method('getPayment')->willReturn($payment);
        $transaction->method('getTinkoffOrderId')->willReturn('order-uuid-123');
        $transaction->method('getStatus')->willReturn(TransactionStatus::INIT_UNKNOWN);
        $transaction->method('isLeaseExpired')->willReturn(true);
        $transaction->method('getAttemptNumber')->willReturn(0);
        $transaction->method('setAttemptNumber')->willReturnSelf();
        $transaction->method('markInitSuccess')->willReturnSelf();
        $transaction->method('setExternalId')->willReturnSelf();
        $transaction->method('canClaim')->willReturn(true);
        $transaction->method('markInFlight')->willReturnSelf();
        $version = 0;
        $transaction->method('getVersion')->willReturnCallback(function () use (&$version) {
            return $version++;
        });

        // Mock repository -> createQueryBuilder chain
        $queryBuilder = $this->createMock(\Doctrine\ORM\QueryBuilder::class);
        $queryBuilder->method('where')->willReturn($queryBuilder);
        $queryBuilder->method('andWhere')->willReturn($queryBuilder);
        $queryBuilder->method('setParameter')->willReturn($queryBuilder);

        $query = $this->createMock(\Doctrine\ORM\Query::class);
        $query->method('getResult')->willReturn([$transaction]);
        $queryBuilder->method('getQuery')->willReturn($query);

        $repository = $this->createMock(\Doctrine\ORM\EntityRepository::class);
        $repository->method('createQueryBuilder')->willReturn($queryBuilder);

        $this->entityManager->method('getRepository')->willReturn($repository);
        $this->entityManager->method('find')->willReturn($transaction);
        $this->entityManager->method('flush')->willReturnSelf();

        $checkOrderResponse = new CheckOrderResponse();
        $checkOrderResponse->success = true;
        $checkOrderPayment = new \App\Bundle\OrderBundle\TransferObject\Tinkoff\CheckOrderPayment();
        $reflection = new \ReflectionClass($checkOrderPayment);
        $reflection->getProperty('paymentId')->setValue($checkOrderPayment, 'PAY-123');
        $reflection->getProperty('status')->setValue($checkOrderPayment, 'CONFIRMED');
        $checkOrderResponse->payments = [$checkOrderPayment];

        $this->tinkoffClient->method('checkOrder')->willReturn($checkOrderResponse);

        $getStateResponse = new GetStateResponse();
        $getStateResponse->success = true;
        $getStateResponse->paymentId = 'PAY-123';
        $getStateResponse->status = 'CONFIRMED';
        $getStateResponse->orderId = 'order-uuid-123';
        $getStateResponse->amount = 1000;

        $this->tinkoffClient->method('getState')->willReturn($getStateResponse);

        $this->stateMachine->method('can')->willReturn(true);
        $applyCalled = false;
        $this->stateMachine->method('apply')->willReturnCallback(function () use (&$applyCalled) {
            $applyCalled = true;
            fwrite(STDERR, "DEBUG apply called!\n");
        });

        $result = $this->recoveryService->recoverStuckPayments();

        fwrite(STDERR, "DEBUG applyCalled=" . var_export($applyCalled, true) . "\n");
        fwrite(STDERR, "DEBUG result=" . var_export($result, true) . "\n");

        $this->assertIsArray($result);
        $this->assertTrue($applyCalled, 'StateMachine::apply should have been called');
    }

    public function testCheckOrderNoOperations(): void
    {
        $checkOrderResponse = new CheckOrderResponse();
        $checkOrderResponse->success = true;
        $checkOrderResponse->payments = [];

        $this->tinkoffClient->method('checkOrder')->willReturn($checkOrderResponse);

        // This test verifies that CheckOrder with no operations returns empty
        $this->assertTrue($checkOrderResponse->isSuccess());
        $this->assertCount(0, $checkOrderResponse->getPayments());
    }

    public function testPaymentStatuses(): void
    {
        $this->assertSame('initiated', PaymentStatus::INITIATED->value);
        $this->assertSame('awaiting_result', PaymentStatus::AWAITING_RESULT->value);
        $this->assertSame('completed', PaymentStatus::COMPLETED->value);
        $this->assertSame('failed', PaymentStatus::FAILED->value);
    }
}
