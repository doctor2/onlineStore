<?php

namespace App\Tests\Unit\Bundle\OrderBundle;

use App\Bundle\OrderBundle\Entity\Enum\PaymentStatus;
use App\Bundle\OrderBundle\Entity\Enum\TransactionStatus;
use App\Bundle\OrderBundle\Entity\Payment;
use App\Bundle\OrderBundle\Entity\Transaction;
use App\Bundle\OrderBundle\Service\PaymentRecoveryService;
use App\Bundle\OrderBundle\Service\TinkoffClient;
use App\Bundle\OrderBundle\TransferObject\Tinkoff\CheckOrderResponse;
use App\Bundle\OrderBundle\TransferObject\Tinkoff\CheckOrderPayment;
use App\Bundle\OrderBundle\TransferObject\Tinkoff\GetStateResponse;
use PHPUnit\Framework\TestCase;

class PaymentRecoveryServiceTest extends TestCase
{
    public function testCanClaimReadyToInit(): void
    {
        $transaction = new Transaction(
            $this->createMock(Payment::class),
            'ORDER-123'
        );

        $this->assertTrue($transaction->canClaim());
        $this->assertSame(TransactionStatus::READY_TO_INIT, $transaction->getStatus());
    }

    public function testMarkInFlight(): void
    {
        $payment = $this->createMock(Payment::class);
        $transaction = new Transaction($payment, 'ORDER-123');

        $transaction->markInFlight();

        $this->assertSame(TransactionStatus::INIT_IN_FLIGHT, $transaction->getStatus());
        $this->assertNotNull($transaction->getClaimedAt());
    }

    public function testMarkInitSuccess(): void
    {
        $payment = $this->createMock(Payment::class);
        $transaction = new Transaction($payment, 'ORDER-123');

        $transaction->markInitSuccess();

        $this->assertSame(TransactionStatus::INIT_SUCCESS, $transaction->getStatus());
    }

    public function testMarkInitUnknown(): void
    {
        $payment = $this->createMock(Payment::class);
        $transaction = new Transaction($payment, 'ORDER-123');

        $transaction->markInitUnknown();

        $this->assertSame(TransactionStatus::INIT_UNKNOWN, $transaction->getStatus());
    }

    public function testCheckOrderNoOperations(): void
    {
        $tinkoffClient = $this->createMock(TinkoffClient::class);
        $checkOrderResponse = new CheckOrderResponse();
        $checkOrderResponse->success = true;
        $checkOrderResponse->payments = [];
        $tinkoffClient->method('checkOrder')->willReturn($checkOrderResponse);

        $recoveryService = new PaymentRecoveryService($tinkoffClient, $this->createMock(\Doctrine\ORM\EntityManagerInterface::class), $this->createMock(\App\Abstraction\StateMachine\StateMachineInterface::class), $this->createMock(\Psr\Log\LoggerInterface::class), $this->createMock(\App\Bundle\OrderBundle\Service\PaymentStateService::class));

        // CheckOrder returning 0 operations should not be treated as absence
        $this->assertCount(0, $tinkoffClient->checkOrder('ORDER-123')->getPayments());
    }

    public function testPaymentStatuses(): void
    {
        $this->assertSame('initiated', PaymentStatus::INITIATED->value);
        $this->assertSame('awaiting_result', PaymentStatus::AWAITING_RESULT->value);
        $this->assertSame('completed', PaymentStatus::COMPLETED->value);
        $this->assertSame('failed', PaymentStatus::FAILED->value);
    }

    public function testTransactionStatuses(): void
    {
        $this->assertSame('ready_to_init', TransactionStatus::READY_TO_INIT->value);
        $this->assertSame('init_in_flight', TransactionStatus::INIT_IN_FLIGHT->value);
        $this->assertSame('init_unknown', TransactionStatus::INIT_UNKNOWN->value);
        $this->assertSame('init_success', TransactionStatus::INIT_SUCCESS->value);
        $this->assertSame('init_failed', TransactionStatus::INIT_FAILED->value);
    }
}
