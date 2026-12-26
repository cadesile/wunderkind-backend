<?php

declare(strict_types=1);

namespace App\Entity\TournamentCard;

use App\Entity\Competition\CompetitionEntrant;
use App\Entity\User;
use App\Enum\TournamentCard\OwnerCardStatus;
use App\Repository\TournamentCard\OwnerTournamentCardRepository;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Uid\UuidV7;

/**
 * One card an owner holds. Its id is server-issued when the pack is rolled and is what the
 * registration request carries: register() moves it ready → entered under the competition
 * lock, so a card can be played once, by its owner, and never invented on the device.
 *
 * Owned by the account, not a club: any save can play it.
 */
#[ORM\Entity(repositoryClass: OwnerTournamentCardRepository::class)]
#[ORM\Table(name: 'owner_tournament_card')]
#[ORM\Index(columns: ['owner_id', 'status'], name: 'idx_owner_tournament_card_owner_status')]
#[ORM\Index(columns: ['entrant_id'], name: 'idx_owner_tournament_card_entrant')]
class OwnerTournamentCard
{
    /** $roundIndex of a whole-cup card entered before cards were tied to a round (2026-12-25). */
    public const WHOLE_CUP = 0;

    #[ORM\Id]
    #[ORM\Column(type: 'uuid', unique: true)]
    // Uuid, not UuidV7: the migration seeds rows with gen_random_uuid() (v4).
    private Uuid $id;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'owner_id', nullable: false, onDelete: 'CASCADE')]
    private User $owner;

    #[ORM\ManyToOne(targetEntity: TournamentCardDefinition::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    private TournamentCardDefinition $definition;

    /** The pack it came out of; null for an admin grant. */
    #[ORM\ManyToOne(targetEntity: CardPack::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?CardPack $pack = null;

    #[ORM\Column(length: 10, enumType: OwnerCardStatus::class)]
    private OwnerCardStatus $status = OwnerCardStatus::READY;

    /** The cup entry it was played into, while entered or spent. */
    #[ORM\ManyToOne(targetEntity: CompetitionEntrant::class)]
    #[ORM\JoinColumn(name: 'entrant_id', nullable: true, onDelete: 'SET NULL')]
    private ?CompetitionEntrant $entrant = null;

    /**
     * The round it is played in, 1-based. Only cards entered before 2026-12-25 have anything
     * else: null = the entry's next tie, WHOLE_CUP = every tie of the run.
     */
    #[ORM\Column(type: 'smallint', nullable: true)]
    private ?int $roundIndex = null;

    #[ORM\Column(type: 'datetime_immutable')]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $enteredAt = null;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $spentAt = null;

    public function __construct(User $owner, TournamentCardDefinition $definition, ?CardPack $pack = null)
    {
        $this->id         = new UuidV7();
        $this->owner      = $owner;
        $this->definition = $definition;
        $this->pack       = $pack;
        $this->createdAt  = new \DateTimeImmutable();
    }

    public function getId(): Uuid { return $this->id; }
    public function getOwner(): User { return $this->owner; }
    public function getDefinition(): TournamentCardDefinition { return $this->definition; }
    public function getPack(): ?CardPack { return $this->pack; }
    public function getStatus(): OwnerCardStatus { return $this->status; }
    public function getEntrant(): ?CompetitionEntrant { return $this->entrant; }
    public function getRoundIndex(): ?int { return $this->roundIndex; }
    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }
    public function getEnteredAt(): ?\DateTimeImmutable { return $this->enteredAt; }
    public function getSpentAt(): ?\DateTimeImmutable { return $this->spentAt; }

    public function markSpent(): void
    {
        if ($this->status !== OwnerCardStatus::SPENT) {
            $this->status  = OwnerCardStatus::SPENT;
            $this->spentAt = new \DateTimeImmutable();
        }
    }

    /** Client shape: the id to send at registration, the card, and where it stands. */
    public function toArray(): array
    {
        return [
            'id'        => (string) $this->id,
            'status'    => $this->status->value,
            'def'       => $this->definition->toArray(),
            'entrantId' => $this->entrant !== null ? (string) $this->entrant->getId() : null,
            // The round it plays in (1-based); null when not entered, or entered under the old rules.
            'roundIndex' => $this->roundIndex !== null && $this->roundIndex > 0 ? $this->roundIndex : null,
        ];
    }
}
