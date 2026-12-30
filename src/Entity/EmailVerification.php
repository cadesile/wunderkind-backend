<?php

namespace App\Entity;

use App\Enum\VerificationPurpose;
use App\Repository\EmailVerificationRepository;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\UuidV7;

#[ORM\Entity(repositoryClass: EmailVerificationRepository::class)]
#[ORM\Table(name: 'email_verification')]
class EmailVerification
{
    #[ORM\Id]
    #[ORM\Column(type: 'uuid', unique: true)]
    private UuidV7 $id;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private User $user;

    /** 6-digit numeric code e.g. "847291" */
    #[ORM\Column(type: 'string', length: 6)]
    private string $code;

    /** Expires 15 minutes after creation */
    #[ORM\Column(type: 'datetimetz_immutable')]
    private \DateTimeImmutable $expiresAt;

    #[ORM\Column(type: 'string', length: 20, enumType: VerificationPurpose::class, options: ['default' => 'registration'])]
    private VerificationPurpose $purpose;

    /** Number of failed attempts. Lockout after 3. */
    #[ORM\Column(type: 'integer', options: ['default' => 0])]
    private int $attempts = 0;

    #[ORM\Column(type: 'datetimetz_immutable', nullable: true)]
    private ?\DateTimeImmutable $verifiedAt = null;

    #[ORM\Column(type: 'datetimetz_immutable')]
    private \DateTimeImmutable $createdAt;

    /**
     * EMAIL_CHANGE only: the address to switch to. Held here, not on the User, so the current
     * login keeps working untouched until the code proves the address is theirs.
     */
    #[ORM\Column(length: 180, nullable: true)]
    private ?string $pendingEmail = null;

    /** EMAIL_CHANGE only: a guest's new hashed password; null keeps the current one. Cleared once used. */
    #[ORM\Column(length: 255, nullable: true)]
    private ?string $pendingPasswordHash = null;

    public function __construct(User $user, string $code, VerificationPurpose $purpose = VerificationPurpose::REGISTRATION)
    {
        $this->id        = new UuidV7();
        $this->user      = $user;
        $this->code      = $code;
        $this->purpose   = $purpose;
        $this->expiresAt = new \DateTimeImmutable('+15 minutes');
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): UuidV7 { return $this->id; }
    public function getUser(): User { return $this->user; }
    public function getCode(): string { return $this->code; }
    public function getPurpose(): VerificationPurpose { return $this->purpose; }
    public function getExpiresAt(): \DateTimeImmutable { return $this->expiresAt; }
    public function setExpiresAt(\DateTimeImmutable $expiresAt): void { $this->expiresAt = $expiresAt; }
    public function getAttempts(): int { return $this->attempts; }
    public function getVerifiedAt(): ?\DateTimeImmutable { return $this->verifiedAt; }
    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }

    public function getPendingEmail(): ?string { return $this->pendingEmail; }
    public function getPendingPasswordHash(): ?string { return $this->pendingPasswordHash; }

    public function setPendingLogin(string $email, ?string $passwordHash): void
    {
        $this->pendingEmail        = $email;
        $this->pendingPasswordHash = $passwordHash;
    }

    public function clearPendingPassword(): void { $this->pendingPasswordHash = null; }

    public function isExpired(): bool
    {
        return $this->expiresAt < new \DateTimeImmutable();
    }

    public function isVerified(): bool
    {
        return $this->verifiedAt !== null;
    }

    public function isLockedOut(): bool
    {
        return $this->attempts >= 3;
    }

    public function incrementAttempts(): void
    {
        $this->attempts++;
    }

    public function markVerified(): void
    {
        $this->verifiedAt = new \DateTimeImmutable();
    }
}
