<?php

declare(strict_types=1);

namespace App\Entity\TournamentCard;

use App\Enum\TournamentCard\CardBand;
use App\Enum\TournamentCard\CardDuration;
use App\Enum\TournamentCard\CardEffectType;
use App\Repository\TournamentCard\TournamentCardDefinitionRepository;
use App\Service\TournamentCard\CardArt;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Uid\UuidV7;

/**
 * One card in the catalogue: an effect at a band, how long it lasts, optional admin name,
 * description and sprite art, and how often a pack rolls it (weight, within its band).
 *
 * Owner cards point here but also freeze a snapshot of it when they are entered into a cup
 * (CompetitionResultCard::$cardSnapshot), so editing or retiring a definition never rewrites a
 * played tie's report.
 */
#[ORM\Entity(repositoryClass: TournamentCardDefinitionRepository::class)]
#[ORM\Table(name: 'tournament_card_definition')]
#[ORM\UniqueConstraint(name: 'uq_tournament_card_definition_slug', columns: ['slug'])]
class TournamentCardDefinition
{
    #[ORM\Id]
    #[ORM\Column(type: 'uuid', unique: true)]
    // Uuid, not UuidV7: the migration seeds rows with gen_random_uuid() (v4).
    private Uuid $id;

    #[ORM\Column(length: 60)]
    private string $slug;

    #[ORM\Column(length: 30, enumType: CardEffectType::class)]
    private CardEffectType $effectType;

    #[ORM\Column(length: 10, enumType: CardBand::class)]
    private CardBand $band;

    #[ORM\Column(length: 10, enumType: CardDuration::class)]
    private CardDuration $duration = CardDuration::MATCH;

    /** Shown instead of the app's default name for the effect, when set. */
    #[ORM\Column(length: 60, nullable: true)]
    private ?string $name = null;

    #[ORM\Column(length: 200, nullable: true)]
    private ?string $description = null;

    /** card16 sprite config, possibly partial; null = the effect's default picture. */
    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $art = null;

    /** Relative chance of being rolled among the active cards of its band. 0 = never rolled. */
    #[ORM\Column(type: 'integer', options: ['default' => 10])]
    private int $weight = 10;

    #[ORM\Column(options: ['default' => true])]
    private bool $active = true;

    #[ORM\Column(type: 'datetime_immutable')]
    private \DateTimeImmutable $createdAt;

    public function __construct(string $slug = '', CardEffectType $effectType = CardEffectType::FRESH_LEGS, CardBand $band = CardBand::LOW)
    {
        $this->id         = new UuidV7();
        $this->slug       = $slug;
        $this->effectType = $effectType;
        $this->band       = $band;
        $this->createdAt  = new \DateTimeImmutable();
    }

    public function getId(): Uuid { return $this->id; }
    public function getSlug(): string { return $this->slug; }
    public function setSlug(string $slug): static { $this->slug = $slug; return $this; }
    public function getEffectType(): CardEffectType { return $this->effectType; }
    public function setEffectType(CardEffectType $effectType): static { $this->effectType = $effectType; return $this; }
    public function getBand(): CardBand { return $this->band; }
    public function setBand(CardBand $band): static { $this->band = $band; return $this; }
    public function getDuration(): CardDuration { return $this->duration; }
    public function setDuration(CardDuration $duration): static { $this->duration = $duration; return $this; }
    public function getName(): ?string { return $this->name; }
    public function setName(?string $name): static { $this->name = $name !== null && trim($name) !== '' ? trim($name) : null; return $this; }
    public function getDescription(): ?string { return $this->description; }
    public function setDescription(?string $description): static { $this->description = $description !== null && trim($description) !== '' ? trim($description) : null; return $this; }
    public function getArt(): ?array { return $this->art; }
    public function setArt(?array $art): static { $this->art = CardArt::validate($art); return $this; }
    public function getWeight(): int { return $this->weight; }
    public function setWeight(int $weight): static { $this->weight = max(0, $weight); return $this; }
    public function isActive(): bool { return $this->active; }
    public function setActive(bool $active): static { $this->active = $active; return $this; }
    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }

    /** The client shape (also frozen as a card snapshot at registration). */
    public function toArray(): array
    {
        return [
            'slug'        => $this->slug,
            'effectType'  => $this->effectType->value,
            'band'        => $this->band->value,
            'duration'    => $this->duration->value,
            'name'        => $this->name,
            'description' => $this->description,
            'art'         => $this->art,
        ];
    }

    public function __toString(): string
    {
        return sprintf('%s (%s %s)', $this->name ?? $this->effectType->label(), $this->band->label(), $this->duration->value);
    }
}
