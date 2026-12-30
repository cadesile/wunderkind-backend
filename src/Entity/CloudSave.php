<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\CloudSaveRepository;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;

/**
 * One club's cloud save: which phone is playing it, and which uploaded copy is the current one.
 *
 * One per CLUB, not per save slot. The slot is a place on one phone; the club is the same on
 * every phone, so an account can hold more cloud saves than a phone has slots.
 *
 * The holder is the one phone allowed to play the club (Courtney, 2026-12-30). See CloudSaveGuard.
 */
#[ORM\Entity(repositoryClass: CloudSaveRepository::class)]
#[ORM\Table(name: 'cloud_save')]
class CloudSave
{
    #[ORM\Id]
    #[ORM\Column(type: 'uuid')]
    private Uuid $id;

    #[ORM\OneToOne(targetEntity: Club::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Club $club;

    /** Counts completed uploads. 0 = nothing uploaded yet, and the save is not listed. */
    #[ORM\Column(type: 'integer', options: ['default' => 0])]
    private int $currentRevision = 0;

    #[ORM\Column(length: 64, nullable: true)]
    private ?string $holderDeviceId = null;

    #[ORM\Column(length: 80, nullable: true)]
    private ?string $holderDeviceName = null;

    #[ORM\Column(type: 'datetimetz_immutable', nullable: true)]
    private ?\DateTimeImmutable $heldSince = null;

    #[ORM\Column(type: 'datetimetz_immutable')]
    private \DateTimeImmutable $createdAt;

    public function __construct(Club $club)
    {
        $this->id        = Uuid::v7();
        $this->club      = $club;
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): Uuid { return $this->id; }
    public function getClub(): Club { return $this->club; }
    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }

    public function getCurrentRevision(): int { return $this->currentRevision; }
    public function advanceRevision(): int { return ++$this->currentRevision; }

    public function getHolderDeviceId(): ?string { return $this->holderDeviceId; }
    public function getHolderDeviceName(): ?string { return $this->holderDeviceName; }
    public function getHeldSince(): ?\DateTimeImmutable { return $this->heldSince; }

    public function isHeldElsewhere(string $deviceId): bool
    {
        return $this->holderDeviceId !== null && $this->holderDeviceId !== $deviceId;
    }

    public function holdBy(string $deviceId, string $deviceName): void
    {
        if ($this->holderDeviceId !== $deviceId) {
            $this->heldSince = new \DateTimeImmutable();
        }
        $this->holderDeviceId   = $deviceId;
        $this->holderDeviceName = $deviceName;
    }
}
