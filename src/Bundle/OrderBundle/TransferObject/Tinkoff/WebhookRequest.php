<?php

namespace App\Bundle\OrderBundle\TransferObject\Tinkoff;

use Symfony\Component\Serializer\Attribute\SerializedName;

readonly class WebhookRequest
{
    #[SerializedName('PaymentId')]
    public string $paymentId;

    #[SerializedName('Status')]
    public ?string $status;

    #[SerializedName('Success')]
    public ?bool $success;

    #[SerializedName('OrderId')]
    public ?string $orderId;

    #[SerializedName('Token')]
    public ?string $token;

    #[SerializedName('Amount')]
    public ?int $amount;

    #[SerializedName('TerminalKey')]
    public ?string $terminalKey;

    #[SerializedName('ErrorCode')]
    public ?int $errorCode;

    public function getPaymentId(): string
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
