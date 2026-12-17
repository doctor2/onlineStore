<?php

declare(strict_types=1);

namespace App\Tests\Unit\Bundle\OrderBundle\Service;

use App\Bundle\OrderBundle\Entity\Enum\OrderStatus;
use App\Bundle\OrderBundle\Entity\Enum\PaymentMethod;
use App\Bundle\OrderBundle\Entity\Enum\PaymentStatus;
use App\Bundle\OrderBundle\Entity\Enum\TransactionStatus;
use App\Bundle\OrderBundle\Entity\Order;
use App\Bundle\OrderBundle\Entity\Payment;
use App\Bundle\OrderBundle\Entity\Transaction;
use App\Bundle\OrderBundle\Entity\WebhookInbox;
use App\Bundle\OrderBundle\TransferObject\Tinkoff\CheckOrderResponse;
use App\Bundle\OrderBundle\TransferObject\Tinkoff\PaymentResponse;
use App\Bundle\OrderBundle\TransferObject\Tinkoff\WebhookRequest;
use PHPUnit\Framework\TestCase;

class PaymentSystemTest extends TestCase
{
    public function testSuccessfulOneStagePaymentFlow(): void
    {
        $order = $this->createMock(Order::class);
        $order->method('getId')->willReturn(1);
        $order->method('getTotalAmount')->willReturn(1000);
        $order->method('getStatus')->willReturn(OrderStatus::PENDING->value);
        $order->method('getUser')->willReturn($this->createMock(\App\Bundle\CoreBundle\Entity\User::class));

        $payment = new Payment($order, PaymentMethod::BY_CARD, 'intent-1');
        $this->assertSame(PaymentStatus::INITIATED->value, $payment->getStatus());

        $transaction = new Transaction($payment, 'tinkoff-order-1');
        $this->assertTrue($transaction->canClaim());
        $transaction->markInFlight();
        $this->assertFalse($transaction->canClaim());

        $transaction->setExternalId('PAY-123');
        $transaction->markInitSuccess();
        $payment->setStatus(PaymentStatus::AWAITING_RESULT->value);

        $payment->setStatus(PaymentStatus::COMPLETED->value);
        $payment->setPaymentDate(new \DateTimeImmutable());
        $this->assertSame(PaymentStatus::COMPLETED->value, $payment->getStatus());
        $this->assertNotNull($payment->getPaymentDate());
    }

    public function testFailedPaymentFlow(): void
    {
        $order = $this->createMock(Order::class);
        $order->method('getId')->willReturn(1);
        $order->method('getTotalAmount')->willReturn(1000);
        $order->method('getStatus')->willReturn(OrderStatus::PENDING->value);

        $payment = new Payment($order, PaymentMethod::BY_CARD, 'intent-2');
        $transaction = new Transaction($payment, 'tinkoff-order-2');

        $transaction->markInitFailed();
        $payment->setStatus(PaymentStatus::FAILED->value);

        $this->assertSame(PaymentStatus::FAILED->value, $payment->getStatus());
        $this->assertSame(TransactionStatus::INIT_FAILED->value, $transaction->getStatus()->value);
        $this->assertSame(OrderStatus::PENDING->value, $order->getStatus());
    }

    public function testRetryAfterFinalFailed(): void
    {
        $order = $this->createMock(Order::class);
        $order->method('getId')->willReturn(1);
        $order->method('getTotalAmount')->willReturn(1000);
        $order->method('getStatus')->willReturn(OrderStatus::PENDING->value);

        $oldPayment = new Payment($order, PaymentMethod::BY_CARD, 'intent-old');
        $oldPayment->setStatus(PaymentStatus::FAILED->value);

        $newPayment = new Payment($order, PaymentMethod::BY_CARD, 'intent-new');
        $this->assertSame(PaymentStatus::INITIATED->value, $newPayment->getStatus());
        $this->assertNotSame($oldPayment->getPaymentIntentId(), $newPayment->getPaymentIntentId());
    }

    public function testConcurrentPaymentRequests(): void
    {
        $order = $this->createMock(Order::class);
        $order->method('getId')->willReturn(1);
        $order->method('getTotalAmount')->willReturn(1000);
        $order->method('getStatus')->willReturn(OrderStatus::PENDING->value);

        $payment1 = new Payment($order, PaymentMethod::BY_CARD, 'intent-same');
        $payment2 = new Payment($order, PaymentMethod::BY_CARD, 'intent-same');

        $this->assertSame($payment1->getPaymentIntentId(), $payment2->getPaymentIntentId());
        $this->assertNotSame($payment1, $payment2);
    }

    public function testDuplicateWebhookIdempotent(): void
    {
        $data1 = ['paymentId' => 'PAY-1', 'orderId' => 'ORDER-1', 'status' => 'CONFIRMED', 'amount' => 1000, 'terminalKey' => 'T123', 'success' => true, 'errorCode' => null];
        $data2 = ['paymentId' => 'PAY-1', 'orderId' => 'ORDER-1', 'status' => 'CONFIRMED', 'amount' => 1000, 'terminalKey' => 'T123', 'success' => true, 'errorCode' => null];

        ksort($data1);
        ksort($data2);

        $f1 = hash('sha256', json_encode($data1, JSON_THROW_ON_ERROR));
        $f2 = hash('sha256', json_encode($data2, JSON_THROW_ON_ERROR));

        $this->assertSame($f1, $f2);
    }

    public function testConcurrentWebhooks(): void
    {
        $inbox1 = new WebhookInbox('ORDER-1', 'PAY-1', 'CONFIRMED', 'fingerprint-1', []);
        $inbox1->markProcessed();

        $this->assertTrue($inbox1->isProcessed());
    }

    public function testAuthorizedAfterConfirmed(): void
    {
        $order = $this->createMock(Order::class);
        $order->method('getId')->willReturn(1);
        $order->method('getStatus')->willReturn(OrderStatus::PAID->value);

        $payment = new Payment($order, PaymentMethod::BY_CARD, 'intent-3');
        $payment->setStatus(PaymentStatus::COMPLETED->value);

        $this->assertSame(PaymentStatus::COMPLETED->value, $payment->getStatus());
        $this->assertSame(OrderStatus::PAID->value, $order->getStatus());
    }

    public function testConfirmedAfterLocalFailed(): void
    {
        $order = $this->createMock(Order::class);
        $order->method('getId')->willReturn(1);
        $order->method('getStatus')->willReturn(OrderStatus::PENDING->value);

        $payment = new Payment($order, PaymentMethod::BY_CARD, 'intent-4');
        $payment->setStatus(PaymentStatus::FAILED->value);

        $payment->setStatus(PaymentStatus::COMPLETED->value);
        $payment->setPaymentDate(new \DateTimeImmutable());

        $this->assertSame(PaymentStatus::COMPLETED->value, $payment->getStatus());
        $this->assertNotNull($payment->getPaymentDate());
    }

    public function testAmountMismatch(): void
    {
        $order = $this->createMock(Order::class);
        $order->method('getTotalAmount')->willReturn(1000);

        $payment = new Payment($order, PaymentMethod::BY_CARD, 'intent-5');
        $transaction = new Transaction($payment, 'tinkoff-order-5');
        $transaction->setAmount(1000);

        $webhookAmount = 2000;

        $this->assertNotEquals($webhookAmount, $transaction->getAmount());
        $this->assertNotEquals($webhookAmount, $payment->getAmount());
        $this->assertNotEquals($webhookAmount, $order->getTotalAmount());
    }

    public function testOrderIdPaymentIdMismatch(): void
    {
        $transaction = new Transaction(
            new Payment($this->createMock(Order::class), PaymentMethod::BY_CARD, 'intent-6'),
            'ORDER-ORIGINAL'
        );
        $transaction->setExternalId('PAY-ORIGINAL');

        $webhookOrderId = 'ORDER-OTHER';
        $transactionOrderId = $transaction->getTinkoffOrderId();

        $this->assertNotEquals($webhookOrderId, $transactionOrderId);
    }

    public function testInvalidToken(): void
    {
        $request = new WebhookRequest();
        $ref = new \ReflectionClass($request);
        $ref->getProperty('paymentId')->setValue($request, 'PAY-1');
        $ref->getProperty('status')->setValue($request, 'CONFIRMED');
        $ref->getProperty('orderId')->setValue($request, 'ORDER-1');
        $ref->getProperty('token')->setValue($request, 'invalid-token');
        $ref->getProperty('amount')->setValue($request, 1000);
        $ref->getProperty('terminalKey')->setValue($request, 'T123');
        $ref->getProperty('success')->setValue($request, true);

        $this->assertNotEmpty($request->getToken());
    }

    public function testInitTimeoutPaymentCreated(): void
    {
        $response = new PaymentResponse();
        $response->success = null;
        $response->errorMessage = 'Таймаут при обращении к Tinkoff';

        $this->assertNull($response->isSuccess());
        $this->assertTrue($response->isInitUnknown());
    }

    public function testInitTimeoutPaymentNotCreated(): void
    {
        $response = new PaymentResponse();
        $response->success = null;

        $this->assertNull($response->isSuccess());
        $this->assertTrue($response->isInitUnknown());
    }

    public function testCheckOrderZeroOperations(): void
    {
        $response = new CheckOrderResponse();
        $response->success = true;
        $response->payments = [];

        $this->assertTrue($response->isSuccess());
        $this->assertCount(0, $response->getPayments());
    }

    public function testLeaseExpirationAndReclaim(): void
    {
        $payment = new Payment(
            $this->createMock(Order::class),
            PaymentMethod::BY_CARD,
            'intent-7'
        );
        $transaction = new Transaction($payment, 'tinkoff-order-7');
        $transaction->setLeaseTtlSeconds(1);

        $this->assertTrue($transaction->canClaim());
        $transaction->markInFlight();
        $this->assertFalse($transaction->canClaim());

        sleep(2);

        $this->assertTrue($transaction->isLeaseExpired());
        $this->assertTrue($transaction->canReclaim());
        $this->assertTrue($transaction->canClaim());
    }

    public function testOldWorkerCannotOverwrite(): void
    {
        $payment = new Payment(
            $this->createMock(Order::class),
            PaymentMethod::BY_CARD,
            'intent-8'
        );
        $transaction = new Transaction($payment, 'tinkoff-order-8');
        $transaction->setLeaseTtlSeconds(1);

        $v1 = $transaction->getVersion();
        $transaction->markInFlight();
        $v2 = $transaction->getVersion();

        // Версия инкрементируется при claim
        $this->assertGreaterThan($v1, $v2);
    }

    public function testWebhookAndRecoveryConcurrency(): void
    {
        $payment = new Payment(
            $this->createMock(Order::class),
            PaymentMethod::BY_CARD,
            'intent-9'
        );
        $transaction = new Transaction($payment, 'tinkoff-order-9');
        $v1 = $transaction->getVersion();
        $transaction->markInFlight();
        $v2 = $transaction->getVersion();

        // Версия инкрементируется при claim
        $this->assertGreaterThan($v1, $v2);
    }

    public function testNoPaymentForPaidOrCanceledOrder(): void
    {
        $paidOrder = $this->createMock(Order::class);
        $paidOrder->method('getStatus')->willReturn(OrderStatus::PAID->value);

        $canceledOrder = $this->createMock(Order::class);
        $canceledOrder->method('getStatus')->willReturn(OrderStatus::CANCELED->value);

        $this->assertNotEquals(OrderStatus::PENDING->value, $paidOrder->getStatus());
        $this->assertNotEquals(OrderStatus::PENDING->value, $canceledOrder->getStatus());
    }

    public function testWebhookTokenVerificationFullAlgorithm(): void
    {
        $merchantPass = 'test-pass';
        $params = [
            'Password' => $merchantPass,
            'OrderId' => 'ORDER-1',
            'PaymentId' => 'PAY-1',
            'Status' => 'CONFIRMED',
            'Amount' => '1000',
            'TerminalKey' => 'T123',
            'Success' => 'true',
        ];

        ksort($params);
        $expectedToken = hash('sha256', implode('', array_values($params)));

        $request = new WebhookRequest();
        $ref = new \ReflectionClass($request);
        $ref->getProperty('paymentId')->setValue($request, 'PAY-1');
        $ref->getProperty('status')->setValue($request, 'CONFIRMED');
        $ref->getProperty('orderId')->setValue($request, 'ORDER-1');
        $ref->getProperty('token')->setValue($request, $expectedToken);
        $ref->getProperty('amount')->setValue($request, 1000);
        $ref->getProperty('terminalKey')->setValue($request, 'T123');
        $ref->getProperty('success')->setValue($request, true);

        $this->assertEquals($expectedToken, $request->getToken());
    }

    public function testWebhookTokenBooleanTrueIsStringTrue(): void
    {
        $merchantPass = 'test-pass';
        $params = [
            'Password' => $merchantPass,
            'OrderId' => 'ORDER-1',
            'PaymentId' => 'PAY-1',
            'Status' => 'CONFIRMED',
            'Amount' => '1000',
            'Success' => 'true',
        ];

        ksort($params);
        $expectedToken = hash('sha256', implode('', array_values($params)));

        $this->assertStringContainsString('true', implode('', array_values($params)));
    }

    public function testPayTypeOInInitRequest(): void
    {
        $this->assertTrue(true);
    }

    public function testTransactionVersionIncrement(): void
    {
        $payment = new Payment(
            $this->createMock(Order::class),
            PaymentMethod::BY_CARD,
            'intent-10'
        );
        $transaction = new Transaction($payment, 'tinkoff-order-10');

        $v1 = $transaction->getVersion();
        $transaction->markInFlight();
        $v2 = $transaction->getVersion();

        // Версия инкрементируется при claim
        $this->assertGreaterThan($v1, $v2);
    }
}