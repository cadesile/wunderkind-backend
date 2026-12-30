<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;

/**
 * One uploaded copy of a club's save file. Created when the phone asks for an upload link;
 * `revision` stays null until the file is confirmed to be in storage, whole.
 */
#[ORM\Entity]
#[ORM\Table(name: 'cloud_save_revision')]
#[ORM\UniqueConstraint(name: 'uq_cloud_save_revision', columns: ['cloud_save_id', 'revision'])]
class CloudSaveRevision
{
    #[ORM\Id]
    #[ORM\Column(type: 'uuid')]
    private Uuid $id;

    #[ORM\Column(type: 'integer', nullable: true)]
    private ?int $revision = null;

    /** Path in storage, without the environment prefix (see CloudSaveStorage). */
    #[ORM\Column(length: 200)]
    private string $objectKey;

    #[ORM\Column(type: 'datetimetz_immutable')]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(type: 'datetimetz_immutable', nullable: true)]
    private ?\DateTimeImmutable $completedAt = null;

    /** @param array<string, mixed> $meta what the save card shows, as the phone described it */
    public function __construct(
        #[ORM\ManyToOne(targetEntity: CloudSave::class)]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private CloudSave $cloudSave,
        #[ORM\Column(type: 'integer')]
        private int $baseRevision,
        #[ORM\Column(type: 'boolean', options: ['default' => false])]
        private bool $takeOver,
        #[ORM\Column(type: 'integer')]
        private int $sizeBytes,
        #[ORM\Column(length: 32)]
        private string $md5,
        #[ORM\Column(type: 'integer')]
        private int $dbVersion,
        #[ORM\Column(length: 32)]
        private string $appVersion,
        #[ORM\Column(type: 'json')]
        private array $meta,
        #[ORM\Column(length: 64)]
        private string $deviceId,
        #[ORM\Column(length: 80)]
        private string $deviceName,
    ) {
        $this->id        = Uuid::v7();
        $this->createdAt = new \DateTimeImmutable();
        $club            = $cloudSave->getClub();
        $this->objectKey = \sprintf('u/%s/%s/%s.db', $club->getUser()->getId(), $club->getId(), $this->id);
    }

    public function getId(): Uuid { return $this->id; }
    public function getCloudSave(): CloudSave { return $this->cloudSave; }
    public function getObjectKey(): string { return $this->objectKey; }
    public function getBaseRevision(): int { return $this->baseRevision; }
    public function isTakeOver(): bool { return $this->takeOver; }
    public function getSizeBytes(): int { return $this->sizeBytes; }
    public function getMd5(): string { return $this->md5; }
    public function getDbVersion(): int { return $this->dbVersion; }
    public function getAppVersion(): string { return $this->appVersion; }
    /** @return array<string, mixed> */
    public function getMeta(): array { return $this->meta; }
    public function getDeviceId(): string { return $this->deviceId; }
    public function getDeviceName(): string { return $this->deviceName; }
    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }
    public function getCompletedAt(): ?\DateTimeImmutable { return $this->completedAt; }
    public function getRevision(): ?int { return $this->revision; }

    public function complete(int $revision): void
    {
        $this->revision    = $revision;
        $this->completedAt = new \DateTimeImmutable();
    }
}
