<?php

namespace App\Bundle\OrderBundle\TransferObject\Tinkoff;

use Symfony\Component\Serializer\Attribute\SerializedName;

class PaymentResponse
{
    #[SerializedName('Success')]
    public ?bool $success = null;
    #[SerializedName('ErrorCode')]
    public ?int $errorCode = null;
    #[SerializedName('PaymentId')]
    public ?string $paymentId = null;
    #[SerializedName('PaymentURL')]
    public ?string $paymentURL = null;
    #[SerializedName('Status')]
    public ?string $status = null;
    public ?string $errorMessage = null;

    public function isInitUnknown(): bool
    {
        return $this->success === null && $this->errorCode === null && $this->paymentId === null;
    }

    public function isUncertain(): bool
    {
        return $this->success === null;
    }

    public function isSuccess(): ?bool
    {
        return $this->success;
    }

    public function getErrorMessage(): ?string
    {
        if ($this->errorCode) {
            return 'Tinkoff error: ' . $this->errorCode;
        }

        return $this->errorMessage;
    }

    public function getPaymentUrl(): ?string
    {
        return $this->paymentURL;
    }

    public function getPaymentId(): ?string
    {
        return $this->paymentId;
    }

    public function getErrorCode(): ?int
    {
        return $this->errorCode;
    }
}
