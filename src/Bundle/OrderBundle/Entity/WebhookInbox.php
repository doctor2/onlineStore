<?php

namespace App\Bundle\OrderBundle\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: '`webhook_inbox`')]
#[ORM\UniqueIndex(columns: ['fingerprint'], name: 'uk_webhook_inbox_fingerprint')]
class WebhookInbox
{
    public const STATUS_PENDING = 'pending';
    public const STATUS_PROCESSED = 'processed';
    public const STATUS_FAILED = 'failed';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 100, nullable: true)]
    private ?string $tinkoffOrderId = null;

    #[ORM\Column(length: 100, nullable: true)]
    private ?string $tinkoffPaymentId = null;

    #[ORM\Column(length: 50, nullable: true)]
    private ?string $tinkoffStatus = null;

    #[ORM\Column(length: 64, unique: true)]
    private string $fingerprint;

    #[ORM\Column(type: 'json')]
    private array $rawPayload = [];

    #[ORM\Column]
    private \DateTimeImmutable $receivedAt;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $processedAt = null;

    #[ORM\Column(length: 20, options: ['default' => 'pending'])]
    private string $processingStatus = self::STATUS_PENDING;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $processingError = null;

    public function __construct(string $tinkoffOrderId, ?string $tinkoffPaymentId, ?string $tinkoffStatus, string $fingerprint, array $rawPayload)
    {
        $this->tinkoffOrderId = $tinkoffOrderId;
        $this->tinkoffPaymentId = $tinkoffPaymentId;
        $this->tinkoffStatus = $tinkoffStatus;
        $this->fingerprint = $fingerprint;
        $this->rawPayload = $rawPayload;
        $this->receivedAt = new \DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getTinkoffOrderId(): ?string
    {
        return $this->tinkoffOrderId;
    }

    public function getTinkoffPaymentId(): ?string
    {
        return $this->tinkoffPaymentId;
    }

    public function setTinkoffPaymentId(?string $tinkoffPaymentId): static
    {
        $this->tinkoffPaymentId = $tinkoffPaymentId;

        return $this;
    }

    public function getTinkoffStatus(): ?string
    {
        return $this->tinkoffStatus;
    }

    public function getFingerprint(): string
    {
        return $this->fingerprint;
    }

    public function getRawPayload(): array
    {
        return $this->rawPayload;
    }

    public function getReceivedAt(): \DateTimeImmutable
    {
        return $this->receivedAt;
    }

    public function getProcessedAt(): ?\DateTimeImmutable
    {
        return $this->processedAt;
    }

    public function getProcessingStatus(): string
    {
        return $this->processingStatus;
    }

    public function getProcessingError(): ?string
    {
        return $this->processingError;
    }

    public function markProcessed(): static
    {
        $this->processingStatus = self::STATUS_PROCESSED;
        $this->processedAt = new \DateTimeImmutable();
        $this->processingError = null;

        return $this;
    }

    public function markFailed(string $error): static
    {
        $this->processingStatus = self::STATUS_FAILED;
        $this->processingError = $error;

        return $this;
    }

    public function isProcessed(): bool
    {
        return $this->processingStatus === self::STATUS_PROCESSED;
    }

    public function isFailed(): bool
    {
        return $this->processingStatus === self::STATUS_FAILED;
    }
}