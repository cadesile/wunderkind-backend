<?php

namespace App\Entity;

use App\Entity\Concern\EditableJsonColumnTrait;
use App\Repository\FacilityTemplateRepository;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Uid\UuidV7;

#[ORM\Entity(repositoryClass: FacilityTemplateRepository::class)]
class FacilityTemplate
{
    use EditableJsonColumnTrait;

    #[ORM\Id]
    #[ORM\Column(type: 'uuid', unique: true)]
    private Uuid $id;

    /** Canonical slug shared with the frontend, e.g. 'technical_zone' */
    #[ORM\Column(length: 60, unique: true)]
    private string $slug;

    #[ORM\Column(length: 100)]
    private string $label;

    #[ORM\Column(type: 'text')]
    private string $description;

    /** TRAINING | MEDICAL | SCOUTING */
    #[ORM\Column(length: 20)]
    private string $category;

    /** Base cost per upgrade level in pence. Frontend formula: (currentLevel + 1) × baseCost */
    #[ORM\Column(type: 'integer', options: ['unsigned' => true])]
    private int $baseCost;

    /**
     * Weekly upkeep base in pence. Charge at a given level is `weeklyUpkeepBase × 1.5^level`.
     *
     * THE "AT LEVEL 1" THIS USED TO SAY WAS THE HALF THAT WAS WRONG. This comment carried both
     * readings — "cost at level 1" and `1.5^level`, one power of 1.5 apart — and
     * FacilityCostCalculator::weeklyUpkeep() picked the first, making the server's projection
     * 1.5x cheaper than what the app actually charges. Resolved in favour of the formula, which
     * is what the device does; see that method's docblock. Its stray `baseCost` (a different
     * column) is corrected here too.
     */
    #[ORM\Column(type: 'integer', options: ['unsigned' => true, 'default' => 0])]
    private int $weeklyUpkeepBase = 0;

    /** Base income per home game in pence. null = this facility has no matchday income. */
    #[ORM\Column(type: 'bigint', nullable: true)]
    private ?int $matchdayIncome = null;

    /**
     * Per-level income multiplier. Formula: matchdayIncome × effectiveLevel × multiplier.
     * Only meaningful when matchdayIncome is non-null.
     */
    #[ORM\Column(type: 'float', nullable: true)]
    private ?float $matchdayIncomeMultiplier = null;

    /** Reputation awarded to the club per upgrade level */
    #[ORM\Column(type: 'float', options: ['default' => 0.0])]
    private float $reputationBonus = 0.0;

    #[ORM\Column(type: 'smallint', options: ['unsigned' => true, 'default' => 5])]
    private int $maxLevel = 5;

    /**
     * Another facility this one needs first, and the level it must have reached. Null = no requirement.
     *
     * Executive boxes use it (Courtney, 2026-12-25): `north_boxes` needs `north_stand` at 11, so boxes only
     * come once a stand is past level 10. The app applies the rule; the server leaves a facility with a
     * requirement out of club setup and out of generated NPC clubs, where nothing can have met it yet.
     */
    #[ORM\Column(length: 60, nullable: true)]
    private ?string $requiredFacilitySlug = null;

    #[ORM\Column(type: 'smallint', nullable: true, options: ['unsigned' => true])]
    private ?int $requiredFacilityLevel = null;

    /**
     * The oldest app that understands this facility, as its `X-Client-Api-Version`. Null = every app.
     * Older apps are not sent it at all: see ClientFacilityCatalogue.
     */
    #[ORM\Column(type: 'smallint', nullable: true, options: ['unsigned' => true])]
    private ?int $minClientApiVersion = null;

    /** Weekly condition decay base. Frontend formula: decayBase + level */
    #[ORM\Column(type: 'float', options: ['default' => 2.0])]
    private float $decayBase = 2.0;

    /**
     * Declarative per-level effect deltas applied by the client during the weekly tick.
     * The client reads these alongside GameConfig baselines to compute effective values.
     *
     * Supported keys (all values are per-level amounts):
     *   xpMultiplierPerLevel              — multiplies baseXP:               baseXP × (1 + v × level)
     *   technicalGrowthMultiplierPerLevel — multiplies technical attr XP:    xp × (1 + v × level)
     *   powerGrowthMultiplierPerLevel     — multiplies power attr XP:        xp × (1 + v × level)
     *   injuryProbabilityDeltaPerLevel    — reduces baseInjuryProbability:   base − (v × level)
     *   injuryRecoveryMultiplierPerLevel  — reduces recovery weeks:          weeks × (1 − v × level)
     *   scoutErrorRangeDeltaPerLevel      — reduces scoutAbilityErrorRange:  base − (v × level)
     *   scoutRevealWeeksDeltaPerLevel     — reduces scoutRevealWeeks:        base − (v × level)
     *   cohesionBonusPerLevel             — adds to team cohesion:           cohesion + (v × level)
     *
     * @var array<string, float>
     */
    #[ORM\Column(type: 'json', options: ['default' => '{}'])]
    private array $gameplayEffects = [];

    // ── Construction ─────────────────────────────────────────────────────────
    /**
     * Base number of weeks to complete construction at level 1.
     * Construction time scales with level using the same decayBase multiplier
     * as cost: constructionWeeks = baseConstructionWeeks * level^decayBase
     * Set to 0 to disable construction time for this facility type.
     * Default: 4
     */
    #[ORM\Column(type: 'integer')]
    private int $baseConstructionWeeks = 4;

    /** Controls display order in the facilities screen */
    #[ORM\Column(type: 'smallint', options: ['default' => 0])]
    private int $sortOrder = 0;

    #[ORM\Column(options: ['default' => true])]
    private bool $isActive = true;

    /** Path to the facility image, relative to /uploads/facilities, e.g. 'technical_zone.png'. Null if none uploaded. */
    #[ORM\Column(length: 255, nullable: true)]
    private ?string $imagePath = null;

    #[ORM\Column]
    private \DateTimeImmutable $updatedAt;

    public function __construct(
        string $slug = '',
        string $label = '',
        string $description = '',
        string $category = 'TRAINING',
        int $baseCost = 0,
    ) {
        $this->id          = new UuidV7();
        $this->slug        = $slug;
        $this->label       = $label;
        $this->description = $description;
        $this->category    = $category;
        $this->baseCost    = $baseCost;
        $this->updatedAt   = new \DateTimeImmutable();
    }

    public function getId(): Uuid { return $this->id; }

    public function getSlug(): string { return $this->slug; }
    public function setSlug(string $slug): void { $this->slug = $slug; }

    public function getLabel(): string { return $this->label; }
    public function setLabel(string $label): void { $this->label = $label; }

    public function getDescription(): string { return $this->description; }
    public function setDescription(string $description): void { $this->description = $description; }

    public function getCategory(): string { return $this->category; }
    public function setCategory(string $category): void { $this->category = $category; }

    public function getBaseCost(): int { return $this->baseCost; }
    public function setBaseCost(int $baseCost): void { $this->baseCost = max(0, $baseCost); }

    public function getWeeklyUpkeepBase(): int { return $this->weeklyUpkeepBase; }
    public function setWeeklyUpkeepBase(int $weeklyUpkeepBase): void { $this->weeklyUpkeepBase = max(0, $weeklyUpkeepBase); }

    public function getMatchdayIncome(): ?int { return $this->matchdayIncome; }
    public function setMatchdayIncome(?int $matchdayIncome): void
    {
        $this->matchdayIncome = $matchdayIncome !== null ? max(0, $matchdayIncome) : null;
    }

    public function getMatchdayIncomeMultiplier(): ?float { return $this->matchdayIncomeMultiplier; }
    public function setMatchdayIncomeMultiplier(?float $matchdayIncomeMultiplier): void
    {
        $this->matchdayIncomeMultiplier = $matchdayIncomeMultiplier !== null
            ? max(0.0, $matchdayIncomeMultiplier)
            : null;
    }

    public function getReputationBonus(): float { return $this->reputationBonus; }
    public function setReputationBonus(float $reputationBonus): void { $this->reputationBonus = $reputationBonus; }

    public function getMaxLevel(): int { return $this->maxLevel; }
    public function setMaxLevel(int $maxLevel): void { $this->maxLevel = max(1, $maxLevel); }

    public function getRequiredFacilitySlug(): ?string { return $this->requiredFacilitySlug; }
    public function setRequiredFacilitySlug(?string $slug): void
    {
        $slug = $slug !== null ? trim($slug) : '';
        $this->requiredFacilitySlug = $slug !== '' ? $slug : null;
    }

    public function getRequiredFacilityLevel(): ?int { return $this->requiredFacilityLevel; }
    public function setRequiredFacilityLevel(?int $level): void { $this->requiredFacilityLevel = $level !== null ? max(1, $level) : null; }

    public function getMinClientApiVersion(): ?int { return $this->minClientApiVersion; }
    public function setMinClientApiVersion(?int $version): void { $this->minClientApiVersion = $version !== null ? max(1, $version) : null; }

    public function getBaseConstructionWeeks(): int { return $this->baseConstructionWeeks; }
    public function setBaseConstructionWeeks(int $v): void { $this->baseConstructionWeeks = max(0, $v); }

    public function getDecayBase(): float { return $this->decayBase; }
    public function setDecayBase(float $decayBase): void { $this->decayBase = max(0.0, $decayBase); }

    /** @return array<string, float> */
    public function getGameplayEffects(): array { return $this->gameplayEffects; }
    /** @param array<string, float> $gameplayEffects */
    public function setGameplayEffects(array $gameplayEffects): void { $this->gameplayEffects = $gameplayEffects; }

    public function getGameplayEffectsJson(): string
    {
        return $this->invalidJsonInputFor('gameplayEffectsJson')
            ?? (json_encode($this->gameplayEffects, JSON_PRETTY_PRINT) ?: '{}');
    }

    public function setGameplayEffectsJson(string $v): void
    {
        $decoded = $this->decodeJsonInput('gameplayEffectsJson', $v);

        if ($decoded !== null) {
            $this->gameplayEffects = $decoded;
        }
    }

    public function getSortOrder(): int { return $this->sortOrder; }
    public function setSortOrder(int $sortOrder): void { $this->sortOrder = $sortOrder; }

    public function isActive(): bool { return $this->isActive; }
    public function setIsActive(bool $isActive): void { $this->isActive = $isActive; }

    public function getImagePath(): ?string { return $this->imagePath; }
    public function setImagePath(?string $imagePath): void { $this->imagePath = $imagePath; }

    public function getUpdatedAt(): \DateTimeImmutable { return $this->updatedAt; }
    public function setUpdatedAt(\DateTimeImmutable $updatedAt): void { $this->updatedAt = $updatedAt; }

    public function touch(): void { $this->updatedAt = new \DateTimeImmutable(); }

    public function toArray(): array
    {
        return [
            'slug'                     => $this->slug,
            'label'                    => $this->label,
            'description'              => $this->description,
            'category'                 => $this->category,
            'baseCost'                 => $this->baseCost,
            'weeklyUpkeepBase'         => $this->weeklyUpkeepBase,
            'matchdayIncome'           => $this->matchdayIncome,
            'matchdayIncomeMultiplier' => $this->matchdayIncomeMultiplier,
            'reputationBonus'          => $this->reputationBonus,
            'maxLevel'                 => $this->maxLevel,
            'requiredFacilitySlug'     => $this->requiredFacilitySlug,
            'requiredFacilityLevel'    => $this->requiredFacilitySlug !== null ? ($this->requiredFacilityLevel ?? 1) : null,
            'minClientApiVersion'      => $this->minClientApiVersion,
            'baseConstructionWeeks'    => $this->baseConstructionWeeks,
            'decayBase'                => $this->decayBase,
            'gameplayEffects'          => $this->gameplayEffects,
            'sortOrder'                => $this->sortOrder,
            'isActive'                 => $this->isActive,
            'imagePath'                => $this->imagePath !== null ? '/uploads/facilities/' . $this->imagePath : null,
        ];
    }
}
