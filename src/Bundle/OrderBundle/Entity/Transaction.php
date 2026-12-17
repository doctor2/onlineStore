<?php

namespace App\Bundle\OrderBundle\Entity;

use App\Bundle\OrderBundle\Entity\Enum\TransactionStatus;
use App\Bundle\OrderBundle\Repository\TransactionRepository;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: TransactionRepository::class)]
#[ORM\Table(name: '`transactions`')]
#[ORM\HasLifecycleCallbacks]
class Transaction
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(inversedBy: 'transactions')]
    #[ORM\JoinColumn(nullable: false)]
    private ?Payment $payment = null;

    #[ORM\Column(type: 'integer')]
    private ?int $amount = null;

    #[ORM\Column(enumType: TransactionStatus::class, length: 50)]
    private ?TransactionStatus $status = null;

    #[ORM\Column(length: 50, nullable: true, unique: true)]
    private ?string $tinkoffOrderId = null;

    #[ORM\Column(length: 50, nullable: true)]
    private ?string $externalId = null;

    #[ORM\Column(length: 50, nullable: true)]
    private ?string $tinkoffStatus = null;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $claimedAt = null;

    #[ORM\Column(type: 'integer', options: ['default' => 60])]
    private int $leaseTtlSeconds = 60;

    #[ORM\Column(type: 'integer', nullable: true)]
    private ?int $attemptNumber = null;

    #[ORM\Column(type: 'integer', options: ['default' => 0])]
    private int $version = 0;

    #[ORM\Column(type: 'boolean', options: ['default' => false])]
    private bool $isRetry = false;

    #[ORM\Column(type: 'integer', nullable: true)]
    private ?int $errorCode = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $errorMessage = null;

    #[ORM\Column]
    private ?\DateTimeImmutable $createdAt = null;

    #[ORM\Column]
    private ?\DateTimeImmutable $updatedAt = null;

    public function __construct(Payment $payment, string $tinkoffOrderId, int $attemptNumber = 1, bool $isRetry = false)
    {
        $this->payment = $payment;
        $this->amount = $payment->getAmount();
        $this->status = TransactionStatus::READY_TO_INIT;
        $this->tinkoffOrderId = $tinkoffOrderId;
        $this->attemptNumber = $attemptNumber;
        $this->isRetry = $isRetry;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getPayment(): ?Payment
    {
        return $this->payment;
    }

    public function setPayment(?Payment $payment): static
    {
        $this->payment = $payment;

        return $this;
    }

    public function getAmount(): ?int
    {
        return $this->amount;
    }

    public function setAmount(int $amount): static
    {
        $this->amount = $amount;

        return $this;
    }

    public function getStatus(): ?TransactionStatus
    {
        return $this->status;
    }

    public function setStatus(?TransactionStatus $status): static
    {
        $this->status = $status;

        return $this;
    }

    public function getExternalId(): ?string
    {
        return $this->externalId;
    }

    public function setExternalId(?string $externalId): static
    {
        $this->externalId = $externalId;

        return $this;
    }

    public function getDescription(): ?string
    {
        return $this->description;
    }

    public function getAttemptNumber(): ?int
    {
        return $this->attemptNumber;
    }

    public function setAttemptNumber(int $attemptNumber): static
    {
        $this->attemptNumber = $attemptNumber;

        return $this;
    }

    public function isRetry(): bool
    {
        return $this->isRetry;
    }

    public function setIsRetry(bool $isRetry): static
    {
        $this->isRetry = $isRetry;

        return $this;
    }

    public function getVersion(): int
    {
        return $this->version;
    }

    public function incrementVersion(): static
    {
        $this->version++;

        return $this;
    }

    public function getErrorCode(): ?int
    {
        return $this->errorCode;
    }

    public function setErrorCode(?int $errorCode): static
    {
        $this->errorCode = $errorCode;

        return $this;
    }

    public function getErrorMessage(): ?string
    {
        return $this->errorMessage;
    }

    public function setErrorMessage(?string $errorMessage): static
    {
        $this->errorMessage = $errorMessage;

        return $this;
    }

    public function setDescription(?string $description): static
    {
        $this->description = $description;

        return $this;
    }

    public function getTinkoffOrderId(): ?string
    {
        return $this->tinkoffOrderId;
    }

    public function setTinkoffOrderId(string $tinkoffOrderId): static
    {
        $this->tinkoffOrderId = $tinkoffOrderId;

        return $this;
    }

    public function getTinkoffStatus(): ?string
    {
        return $this->tinkoffStatus;
    }

    public function setTinkoffStatus(?string $tinkoffStatus): static
    {
        $this->tinkoffStatus = $tinkoffStatus;

        return $this;
    }

    public function getClaimedAt(): ?\DateTimeImmutable
    {
        return $this->claimedAt;
    }

    public function setClaimedAt(?\DateTimeImmutable $claimedAt): static
    {
        $this->claimedAt = $claimedAt;

        return $this;
    }

    public function getLeaseTtlSeconds(): int
    {
        return $this->leaseTtlSeconds;
    }

    public function setLeaseTtlSeconds(int $leaseTtlSeconds): static
    {
        $this->leaseTtlSeconds = $leaseTtlSeconds;

        return $this;
    }

    public function canClaim(): bool
    {
        if ($this->status === TransactionStatus::READY_TO_INIT) {
            return true;
        }

        if (in_array($this->status, [TransactionStatus::INIT_IN_FLIGHT, TransactionStatus::INIT_UNKNOWN], true) && $this->isLeaseExpired()) {
            return true;
        }

        return false;
    }

    public function canReclaim(): bool
    {
        return $this->status === TransactionStatus::INIT_IN_FLIGHT && $this->isLeaseExpired();
    }

    public function isLeaseExpired(): bool
    {
        if ($this->claimedAt === null) {
            return true;
        }

        return $this->claimedAt->getTimestamp() + $this->leaseTtlSeconds < time();
    }

    public function markInFlight(): static
    {
        $this->status = TransactionStatus::INIT_IN_FLIGHT;
        $this->claimedAt = new \DateTimeImmutable();
        $this->incrementVersion();

        return $this;
    }

    public function markInitSuccess(): static
    {
        $this->status = TransactionStatus::INIT_SUCCESS;

        return $this;
    }

    public function markInitUnknown(): static
    {
        $this->status = TransactionStatus::INIT_UNKNOWN;

        return $this;
    }

    public function markInitFailed(): static
    {
        $this->status = TransactionStatus::INIT_FAILED;

        return $this;
    }

    #[ORM\PrePersist]
    public function onPrePersist(): void
    {
        $this->createdAt = new \DateTimeImmutable();
        $this->updatedAt = new \DateTimeImmutable();
    }

    #[ORM\PreUpdate]
    public function onPreUpdate(): void
    {
        $this->updatedAt = new \DateTimeImmutable();
    }

    public function getCreatedAt(): ?\DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): ?\DateTimeImmutable
    {
        return $this->updatedAt;
    }
}
