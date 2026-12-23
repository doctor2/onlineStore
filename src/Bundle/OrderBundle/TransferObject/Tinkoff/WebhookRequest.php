<?php

namespace App\Bundle\OrderBundle\TransferObject\Tinkoff;

use Symfony\Component\Serializer\Attribute\SerializedName;

readonly class WebhookRequest
{
    public const array ALLOWED_FIELDS = [
        'PaymentId', 'Status', 'Success', 'OrderId', 'Token',
        'Amount', 'TerminalKey', 'ErrorCode',
    ];

    public function __construct(
        #[SerializedName('PaymentId')]
        public ?string $paymentId = null,

        #[SerializedName('Status')]
        public ?string $status = null,

        #[SerializedName('Success')]
        public ?bool $success = null,

        #[SerializedName('OrderId')]
        public ?string $orderId = null,

        #[SerializedName('Token')]
        public ?string $token = null,

        #[SerializedName('Amount')]
        public ?int $amount = null,

        #[SerializedName('TerminalKey')]
        public ?string $terminalKey = null,

        #[SerializedName('ErrorCode')]
        public ?int $errorCode = null,
    ) {
    }

    public function getPaymentId(): ?string
    {
        return $this->paymentId;
    }

    public function getStatus(): ?string
    {
        return $this->status;
    }

    public function isSuccess(): ?bool
    {
        return $this->success;
    }

    public function getOrderId(): ?string
    {
        return $this->orderId;
    }

    public function getToken(): ?string
    {
        return $this->token;
    }

    public function getAmount(): ?int
    {
        return $this->amount;
    }

    public function getTerminalKey(): ?string
    {
        return $this->terminalKey;
    }

    public function getErrorCode(): ?int
    {
        return $this->errorCode;
    }
}
