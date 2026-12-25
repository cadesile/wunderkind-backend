<?php

namespace App\Entity\Competition;

use App\Entity\Concern\EditableJsonColumnTrait;
use App\Enum\Competition\CompetitionDuration;
use App\Repository\Competition\CompetitionTemplateRepository;
use App\Service\TournamentLogoFactory;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\UuidV7;

/**
 * Admin-defined blueprint. Deliberately decoupled from ActiveCompetition — a template
 * edit must never reach into a live tournament, so ActiveCompetition copies
 * entrantCapacity/durationOption at creation rather than reading this entity live.
 */
#[ORM\Entity(repositoryClass: CompetitionTemplateRepository::class)]
#[ORM\Table(name: 'competition_template')]
#[ORM\Index(columns: ['is_active'], name: 'idx_competition_template_active')]
#[ORM\HasLifecycleCallbacks]
class CompetitionTemplate
{
    use EditableJsonColumnTrait;

    public const ALLOWED_ENTRANT_CAPACITIES = [4, 8, 16, 32, 64];

    /** Minutes after the first entrant registers before auto-fill kicks in — see $autoFillSpoofEntrants. */
    public const ALLOWED_AUTO_FILL_DELAY_MINUTES = [5, 10, 20, 30, 60];

    #[ORM\Id]
    #[ORM\Column(type: 'uuid', unique: true)]
    private UuidV7 $id;

    #[ORM\Column(length: 100)]
    private string $name;

    #[ORM\Column(length: 80, unique: true)]
    private string $slug;

    #[ORM\Column(type: 'smallint')]
    private int $entrantCapacity;

    #[ORM\Column(type: 'string', enumType: CompetitionDuration::class)]
    private CompetitionDuration $durationOption;

    /** @var list<int>|null Tier semantics inverted — tier 1 = top division, per AudienceCriteriaEvaluator convention. */
    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $allowedTiers = null;

    #[ORM\Column(type: 'smallint', options: ['default' => 0])]
    private int $minClubReputation = 0;

    /** "Future/advanced" gate — inert unless an admin sets it above 0. */
    #[ORM\Column(type: 'smallint', options: ['default' => 0])]
    private int $minClubAgeSeasons = 0;

    /** One-off registration entry fee in pence (legacy column name entry_fee_per_round). */
    #[ORM\Column(type: 'integer', options: ['default' => 0])]
    private int $entryFeePerRound = 0;

    /** Pence. Synthesized into a ledger_delta reward at completion — no RewardTemplate row needed. */
    #[ORM\Column(type: 'integer', options: ['default' => 0])]
    private int $victorPrize = 0;

    /**
     * Tournament cards a club may play in each round. Null = the global value (Game Config,
     * tournamentCardsPerRound); 0 = a no-cards cup. Copied onto an instance when it opens.
     */
    #[ORM\Column(type: 'smallint', nullable: true)]
    private ?int $cardsPerRound = null;

    /** Whole-entry limit from before 2026-12-25. Read only for cups that were already running then. */
    #[ORM\Column(type: 'smallint', options: ['default' => 5])]
    private int $cardLimit = 5;

    /**
     * The trophy this competition awards, as the 16-bit trophy sprite's own
     * `TrophyConfig`: {style, finish, ribbons, ribbonPrimary, ribbonSecondary}.
     * Stored and served verbatim — a schema-agnostic passthrough, exactly like
     * Player::$appearance and NpcClub::$identity — and rendered by
     * composeTrophySvg() (public/assets/trophy-compositor.js) on the admin and
     * landing side, by TrophySprite in the app.
     *
     * Replaces the retired `trophyImage` slug + `trophyColour` enum pair, which
     * named one of 15 static black SVGs in public/images/trophies/ recoloured by
     * a CSS filter chain. Nullable: a cup may simply have no trophy configured.
     * Read live off the template by the API rather than copied onto
     * ActiveCompetition, since the trophy is a property of the blueprint.
     *
     * @var array{style:string,finish:string,ribbons:bool,ribbonPrimary:string,ribbonSecondary:string}|null
     */
    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $trophy = null;

    /**
     * Branding (Courtney, 2026-12-15): two brand colours and a pixel logo, served to the app as the
     * `branding` block beside `trophy`. Colours are #rrggbb or null (not set: the app draws no strip).
     */
    #[ORM\Column(length: 7, nullable: true)]
    private ?string $primaryColour = null;

    #[ORM\Column(length: 7, nullable: true)]
    private ?string $secondaryColour = null;

    /**
     * The tournament16 pixel logo: {mark, fill, accent, colour, initials}, stored verbatim and drawn by the
     * app's TournamentLogo and the admin tournament-compositor (a full copy of the sponsor logo sprite).
     * Null = not generated yet; getLogoConfig() then derives the same logo from the id, so a tournament
     * never shows without one.
     *
     * @var array{mark:string,fill:string,accent:string,colour:string,initials:string}|null
     */
    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $logo = null;

    /** @var array<string, string>|null Keyed by round label (QF/SF/FINAL/...) -> MatchEngineIdentifier value. */
    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $roundEngineConfig = null;

    /** Additional rewards applied to the winner on completion, alongside victorPrize. */
    #[ORM\ManyToMany(targetEntity: RewardTemplate::class)]
    #[ORM\JoinTable(name: 'competition_template_reward_template')]
    private Collection $rewardTemplates;

    #[ORM\Column(options: ['default' => true])]
    private bool $isActive = true;

    /**
     * Dev/testing convenience: once the first entrant registers into an instance of this
     * template, automatically fill every remaining slot with spoof entrants (cloned from
     * that first entrant) after $autoFillDelayMinutes — so a solo tester isn't stuck waiting
     * on real registrants to fill a bracket. Filling to capacity triggers the exact same
     * auto-lock/round-1-draw path a real full house would (CompetitionRegistrationService::
     * register()), so from that point on an auto-filled instance behaves identically to a
     * genuinely full one. See CompetitionAutoFillService.
     */
    #[ORM\Column(options: ['default' => false])]
    private bool $autoFillSpoofEntrants = false;

    #[ORM\Column(type: 'smallint', options: ['default' => 20])]
    private int $autoFillDelayMinutes = 20;

    /**
     * Fraction (0,1) of each round's time-budget spent in the post-results/pre-next-draw
     * intermission; the remainder is the pre-resolve "fixtures revealed" reveal window.
     * Also governs the lead time before round 1's own draw (applied to round 1's own
     * budget) — see CompetitionScheduleCalculator. 0/1 are disallowed since either would
     * silently mean "no reveal window ever"/"no intermission ever".
     */
    #[ORM\Column(type: 'float', options: ['default' => 0.3])]
    private float $intermissionRatio = 0.3;

    #[ORM\Column(type: 'datetime_immutable')]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(type: 'datetime_immutable')]
    private \DateTimeImmutable $updatedAt;

    public function __construct(string $name = '', string $slug = '', int $entrantCapacity = 4, CompetitionDuration $durationOption = CompetitionDuration::ONE_DAY)
    {
        $this->id              = new UuidV7();
        $this->name            = $name;
        $this->slug            = $slug;
        $this->entrantCapacity = $entrantCapacity;
        $this->durationOption  = $durationOption;
        $this->rewardTemplates = new ArrayCollection();
        $this->createdAt       = new \DateTimeImmutable();
        $this->updatedAt       = new \DateTimeImmutable();
    }

    public function getId(): UuidV7 { return $this->id; }

    public function getName(): string { return $this->name; }
    public function setName(string $name): static { $this->name = $name; return $this; }

    public function getSlug(): string { return $this->slug; }
    public function setSlug(string $slug): static { $this->slug = $slug; return $this; }

    public function getEntrantCapacity(): int { return $this->entrantCapacity; }
    public function setEntrantCapacity(int $entrantCapacity): static { $this->entrantCapacity = $entrantCapacity; return $this; }

    public function getDurationOption(): CompetitionDuration { return $this->durationOption; }
    public function setDurationOption(CompetitionDuration $durationOption): static { $this->durationOption = $durationOption; return $this; }

    public function getAllowedTiers(): ?array { return $this->allowedTiers; }
    public function setAllowedTiers(?array $allowedTiers): static { $this->allowedTiers = $allowedTiers; return $this; }

    /** Virtual property for the admin form — serialises allowedTiers as a JSON string. Empty/null means "no tier restriction". */
    public function getAllowedTiersJson(): string
    {
        if (($invalid = $this->invalidJsonInputFor('allowedTiersJson')) !== null) {
            return $invalid;
        }

        return $this->allowedTiers !== null
            ? (json_encode($this->allowedTiers, JSON_PRETTY_PRINT) ?: '[]')
            : '';
    }

    public function setAllowedTiersJson(?string $json): void
    {
        $trimmed = trim($json ?? '');
        if ($trimmed === '') {
            unset($this->invalidJsonInput['allowedTiersJson']);
            $this->allowedTiers = null;
            return;
        }

        $decoded = $this->decodeJsonInput('allowedTiersJson', $trimmed);
        if ($decoded !== null) {
            $this->allowedTiers = array_map('intval', $decoded);
        }
    }

    public function getMinClubReputation(): int { return $this->minClubReputation; }
    public function setMinClubReputation(int $minClubReputation): static { $this->minClubReputation = $minClubReputation; return $this; }

    public function getMinClubAgeSeasons(): int { return $this->minClubAgeSeasons; }
    public function setMinClubAgeSeasons(int $minClubAgeSeasons): static { $this->minClubAgeSeasons = $minClubAgeSeasons; return $this; }

    public function getEntryFeePence(): int { return $this->entryFeePerRound; }
    public function setEntryFeePence(int $entryFeePence): static { $this->entryFeePerRound = $entryFeePence; return $this; }

    public function getEntryFeePerRound(): int { return $this->entryFeePerRound; }
    public function setEntryFeePerRound(int $entryFeePerRound): static { $this->entryFeePerRound = $entryFeePerRound; return $this; }

    public function getVictorPrize(): int { return $this->victorPrize; }
    public function setVictorPrize(int $victorPrize): static { $this->victorPrize = $victorPrize; return $this; }

    public function getCardsPerRound(): ?int { return $this->cardsPerRound; }
    public function setCardsPerRound(?int $v): static { $this->cardsPerRound = $v === null ? null : max(0, min(ActiveCompetition::MAX_CARDS_PER_ROUND, $v)); return $this; }

    public function getCardLimit(): int { return $this->cardLimit; }
    public function setCardLimit(int $cardLimit): static { $this->cardLimit = max(0, min(10, $cardLimit)); return $this; }

    /** @return array{style:string,finish:string,ribbons:bool,ribbonPrimary:string,ribbonSecondary:string}|null */
    public function getTrophy(): ?array { return $this->trophy; }
    /** @param array{style:string,finish:string,ribbons:bool,ribbonPrimary:string,ribbonSecondary:string}|null $v */
    public function setTrophy(?array $v): static { $this->trophy = $v; return $this; }

    public function getPrimaryColour(): ?string { return $this->primaryColour; }
    public function setPrimaryColour(?string $v): static { $this->primaryColour = self::normaliseColour($v); return $this; }

    public function getSecondaryColour(): ?string { return $this->secondaryColour; }
    public function setSecondaryColour(?string $v): static { $this->secondaryColour = self::normaliseColour($v); return $this; }

    /** #rrggbb lower-cased, or null for blank/invalid, so the API only ever sends a colour the app can draw. */
    private static function normaliseColour(?string $v): ?string
    {
        $v = trim((string) $v);
        if ($v !== '' && $v[0] !== '#') {
            $v = '#' . $v;
        }

        return preg_match('/^#[0-9a-fA-F]{6}$/', $v) === 1 ? strtolower($v) : null;
    }

    /** @return array{mark:string,fill:string,accent:string,colour:string,initials:string}|null */
    public function getLogo(): ?array { return $this->logo; }

    /** Validated on the way in, so a stored logo is always one the sprite can draw. Null clears it. */
    public function setLogo(?array $logo): static
    {
        $this->logo = $logo === null ? null : TournamentLogoFactory::validate($logo);
        return $this;
    }

    /**
     * The logo to send and draw: the stored one, or the one generated from this template's id —
     * bit-identical with the app's tournamentLogoFromSeed(), so the two never disagree.
     *
     * @return array{mark:string,fill:string,accent:string,colour:string,initials:string}
     */
    public function getLogoConfig(): array
    {
        return $this->logo ?? TournamentLogoFactory::generate($this->id->toRfc4122(), $this->name);
    }

    public function generateLogoIfMissing(): void
    {
        if ($this->logo === null) {
            $this->logo = TournamentLogoFactory::generate($this->id->toRfc4122(), $this->name);
        }
    }

    /**
     * The `branding` block every competition payload carries beside `trophy`.
     *
     * @return array{primaryColour:?string,secondaryColour:?string,logo:array{mark:string,fill:string,accent:string,colour:string,initials:string}}
     */
    public function getBranding(): array
    {
        return [
            'primaryColour'   => $this->primaryColour,
            'secondaryColour' => $this->secondaryColour,
            'logo'            => $this->getLogoConfig(),
        ];
    }

    public function getRoundEngineConfig(): ?array { return $this->roundEngineConfig; }
    public function setRoundEngineConfig(?array $roundEngineConfig): static { $this->roundEngineConfig = $roundEngineConfig; return $this; }

    /**
     * Virtual property for the admin form — serialises roundEngineConfig as a JSON
     * string. Keys are round labels (QF/SF/FINAL/R16/R32/R64) or "default"; values are
     * MatchEngineIdentifier values (deterministic/ai_assisted/ai_narrative).
     */
    public function getRoundEngineConfigJson(): string
    {
        if (($invalid = $this->invalidJsonInputFor('roundEngineConfigJson')) !== null) {
            return $invalid;
        }

        return $this->roundEngineConfig !== null
            ? (json_encode($this->roundEngineConfig, JSON_PRETTY_PRINT) ?: '{}')
            : '';
    }

    public function setRoundEngineConfigJson(?string $json): void
    {
        $trimmed = trim($json ?? '');
        if ($trimmed === '') {
            unset($this->invalidJsonInput['roundEngineConfigJson']);
            $this->roundEngineConfig = null;
            return;
        }

        $decoded = $this->decodeJsonInput('roundEngineConfigJson', $trimmed);
        if ($decoded !== null) {
            $this->roundEngineConfig = $decoded;
        }
    }

    /** @return Collection<int, RewardTemplate> */
    public function getRewardTemplates(): Collection { return $this->rewardTemplates; }

    public function addRewardTemplate(RewardTemplate $rewardTemplate): static
    {
        if (!$this->rewardTemplates->contains($rewardTemplate)) {
            $this->rewardTemplates->add($rewardTemplate);
        }
        return $this;
    }

    public function removeRewardTemplate(RewardTemplate $rewardTemplate): static
    {
        $this->rewardTemplates->removeElement($rewardTemplate);
        return $this;
    }

    public function isActive(): bool { return $this->isActive; }
    public function setIsActive(bool $isActive): static { $this->isActive = $isActive; return $this; }

    public function isAutoFillSpoofEntrants(): bool { return $this->autoFillSpoofEntrants; }
    public function setAutoFillSpoofEntrants(bool $autoFillSpoofEntrants): static { $this->autoFillSpoofEntrants = $autoFillSpoofEntrants; return $this; }

    public function getAutoFillDelayMinutes(): int { return $this->autoFillDelayMinutes; }
    public function setAutoFillDelayMinutes(int $autoFillDelayMinutes): static { $this->autoFillDelayMinutes = $autoFillDelayMinutes; return $this; }

    public function getIntermissionRatio(): float { return $this->intermissionRatio; }
    public function setIntermissionRatio(float $intermissionRatio): static { $this->intermissionRatio = $intermissionRatio; return $this; }

    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }
    public function getUpdatedAt(): \DateTimeImmutable { return $this->updatedAt; }

    /** Every new template gets its generated logo stored, so the admin edits a real value. */
    #[ORM\PrePersist]
    public function storeGeneratedLogo(): void
    {
        $this->generateLogoIfMissing();
    }

    #[ORM\PrePersist]
    #[ORM\PreUpdate]
    public function validate(): void
    {
        if (!in_array($this->entrantCapacity, self::ALLOWED_ENTRANT_CAPACITIES, true)) {
            throw new \InvalidArgumentException(
                'entrantCapacity must be one of: ' . implode(', ', self::ALLOWED_ENTRANT_CAPACITIES)
            );
        }
        if ($this->minClubReputation < 0 || $this->minClubReputation > 100) {
            throw new \InvalidArgumentException('minClubReputation must be between 0 and 100');
        }
        if (!in_array($this->autoFillDelayMinutes, self::ALLOWED_AUTO_FILL_DELAY_MINUTES, true)) {
            throw new \InvalidArgumentException(
                'autoFillDelayMinutes must be one of: ' . implode(', ', self::ALLOWED_AUTO_FILL_DELAY_MINUTES)
            );
        }
        if ($this->intermissionRatio <= 0.0 || $this->intermissionRatio >= 1.0) {
            throw new \InvalidArgumentException('intermissionRatio must be strictly between 0 and 1');
        }
        $this->updatedAt = new \DateTimeImmutable();
    }

    public function __toString(): string { return $this->name; }
}
