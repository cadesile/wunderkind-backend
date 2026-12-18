<?php

declare(strict_types=1);

namespace App\Entity\TournamentCard;

use App\Entity\User;
use App\Enum\TournamentCard\CardBand;
use App\Enum\TournamentCard\CardPackStatus;
use App\Repository\TournamentCard\CardPackRepository;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Uid\UuidV7;

/**
 * One pack an owner holds: bought in the hub or earned in game. Created QUEUED; the card-pack
 * worker rolls its cards (OwnerTournamentCard rows pointing back here) and seals it; opening
 * it shows them.
 *
 * (sourceKind, sourceRef) is the idempotency key, unique: a retried purchase (same client
 * request id) or a resent conclude-season grant finds the pack it already made.
 */
#[ORM\Entity(repositoryClass: CardPackRepository::class)]
#[ORM\Table(name: 'card_pack')]
#[ORM\UniqueConstraint(name: 'uq_card_pack_source', columns: ['source_kind', 'source_ref'])]
#[ORM\Index(columns: ['owner_id', 'status'], name: 'idx_card_pack_owner_status')]
class CardPack
{
    public const SOURCE_PURCHASE = 'purchase';
    public const SOURCE_REWARD   = 'reward';
    public const SOURCE_ADMIN    = 'admin';

    #[ORM\Id]
    #[ORM\Column(type: 'uuid', unique: true)]
    // Uuid, not UuidV7: the migration seeds rows with gen_random_uuid() (v4).
    private Uuid $id;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'owner_id', nullable: false, onDelete: 'CASCADE')]
    private User $owner;

    #[ORM\Column(length: 10, enumType: CardBand::class)]
    private CardBand $band;

    #[ORM\Column(length: 10, enumType: CardPackStatus::class)]
    private CardPackStatus $status = CardPackStatus::QUEUED;

    #[ORM\Column(length: 20)]
    private string $sourceKind;

    #[ORM\Column(length: 120)]
    private string $sourceRef;

    /** What the owner paid, frozen at purchase. 0 for an earned pack. */
    #[ORM\Column(type: 'bigint', options: ['default' => 0])]
    private int $pricePence = 0;

    /** Shown on the pack in the hub ("Season 3 finished"). */
    #[ORM\Column(length: 120, nullable: true)]
    private ?string $label = null;

    #[ORM\Column(type: 'datetime_immutable')]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $sealedAt = null;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $openedAt = null;

    public function __construct(User $owner, CardBand $band, string $sourceKind, string $sourceRef, int $pricePence = 0, ?string $label = null)
    {
        $this->id         = new UuidV7();
        $this->owner      = $owner;
        $this->band       = $band;
        $this->sourceKind = $sourceKind;
        $this->sourceRef  = $sourceRef;
        $this->pricePence = $pricePence;
        $this->label      = $label;
        $this->createdAt  = new \DateTimeImmutable();
    }

    public function getId(): Uuid { return $this->id; }
    public function getOwner(): User { return $this->owner; }
    public function getBand(): CardBand { return $this->band; }
    public function getStatus(): CardPackStatus { return $this->status; }
    public function getSourceKind(): string { return $this->sourceKind; }
    public function getSourceRef(): string { return $this->sourceRef; }
    public function getPricePence(): int { return (int) $this->pricePence; }
    public function getLabel(): ?string { return $this->label; }
    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }
    public function getSealedAt(): ?\DateTimeImmutable { return $this->sealedAt; }
    public function getOpenedAt(): ?\DateTimeImmutable { return $this->openedAt; }

    public function markSealed(): void { $this->status = CardPackStatus::SEALED; $this->sealedAt = new \DateTimeImmutable(); }
    public function markOpened(): void { $this->status = CardPackStatus::OPENED; $this->openedAt = new \DateTimeImmutable(); }
    public function markFailed(): void { $this->status = CardPackStatus::FAILED; }
}
