<?php

declare(strict_types=1);

namespace App\Entity\TournamentCard;

use App\Entity\Competition\CompetitionEntrant;
use App\Entity\Competition\CompetitionResult;
use App\Enum\TournamentCard\CardVerdict;
use App\Repository\TournamentCard\CompetitionResultCardRepository;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Uid\UuidV7;

/**
 * One card's part in one played tie: which side played it, the card as it stood (frozen),
 * whether a counter cancelled it, the verdict from the seeded no-cards replay, and the effect
 * line key the app words. Shown to both sides once the result is out (GET /api/matches/{id}).
 */
#[ORM\Entity(repositoryClass: CompetitionResultCardRepository::class)]
#[ORM\Table(name: 'competition_result_card')]
#[ORM\Index(columns: ['result_id'], name: 'idx_competition_result_card_result')]
#[ORM\Index(columns: ['entrant_id'], name: 'idx_competition_result_card_entrant')]
class CompetitionResultCard
{
    #[ORM\Id]
    #[ORM\Column(type: 'uuid', unique: true)]
    // Uuid, not UuidV7: the migration seeds rows with gen_random_uuid() (v4).
    private Uuid $id;

    #[ORM\ManyToOne(targetEntity: CompetitionResult::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private CompetitionResult $result;

    #[ORM\ManyToOne(targetEntity: CompetitionEntrant::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private CompetitionEntrant $entrant;

    /** 'home' | 'away' */
    #[ORM\Column(length: 4)]
    private string $side;

    #[ORM\ManyToOne(targetEntity: OwnerTournamentCard::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?OwnerTournamentCard $ownerCard = null;

    /** TournamentCardDefinition::toArray() at the time of the tie. */
    #[ORM\Column(type: 'json')]
    private array $cardSnapshot;

    #[ORM\Column(length: 20, enumType: CardVerdict::class)]
    private CardVerdict $verdict;

    /** Owner card id of the opposing counter that cancelled this one. */
    #[ORM\Column(length: 36, nullable: true)]
    private ?string $cancelledBy = null;

    /** App catalogue key for the effect line, e.g. tcard.report.fresh_legs.applied. */
    #[ORM\Column(length: 80)]
    private string $effectKey;

    /** What the card changed, for the admin audit (multipliers, cancelled ids). Never sent to clients. */
    #[ORM\Column(type: 'json')]
    private array $audit = [];

    #[ORM\Column(type: 'datetime_immutable')]
    private \DateTimeImmutable $createdAt;

    /**
     * When the card shows in the match UI (match report v2, 2026-12-18): {period, minute, kind},
     * or null for a card with no live moment. See CardMoment.
     */
    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $moment = null;

    public function __construct(
        CompetitionResult $result,
        CompetitionEntrant $entrant,
        string $side,
        ?OwnerTournamentCard $ownerCard,
        array $cardSnapshot,
        CardVerdict $verdict,
        ?string $cancelledBy,
        string $effectKey,
        array $audit = [],
        ?array $moment = null,
    ) {
        $this->id           = new UuidV7();
        $this->result       = $result;
        $this->entrant      = $entrant;
        $this->side         = $side;
        $this->ownerCard    = $ownerCard;
        $this->cardSnapshot = $cardSnapshot;
        $this->verdict      = $verdict;
        $this->cancelledBy  = $cancelledBy;
        $this->effectKey    = $effectKey;
        $this->audit        = $audit;
        $this->moment       = $moment;
        $this->createdAt    = new \DateTimeImmutable();
    }

    public function getId(): Uuid { return $this->id; }
    public function getResult(): CompetitionResult { return $this->result; }
    public function getEntrant(): CompetitionEntrant { return $this->entrant; }
    public function getSide(): string { return $this->side; }
    public function getOwnerCard(): ?OwnerTournamentCard { return $this->ownerCard; }
    public function getCardSnapshot(): array { return $this->cardSnapshot; }
    public function getVerdict(): CardVerdict { return $this->verdict; }
    public function getCancelledBy(): ?string { return $this->cancelledBy; }
    public function getEffectKey(): string { return $this->effectKey; }
    public function getAudit(): array { return $this->audit; }
    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }
    public function getMoment(): ?array { return $this->moment; }

    /** Client shape for the post-match card report. */
    public function toArray(): array
    {
        return [
            'side'        => $this->side,
            'card'        => $this->cardSnapshot,
            'verdict'     => $this->verdict->value,
            'cancelled'   => $this->cancelledBy !== null,
            'effectKey'   => $this->effectKey,
            'moment'      => $this->moment,
        ];
    }
}
