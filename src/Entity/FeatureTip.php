<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enum\FeatureTipScreen;
use App\Enum\FeatureTipTarget;
use App\Enum\FeatureTipTrigger;
use App\Repository\FeatureTipRepository;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Uid\UuidV7;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * A feature tip: a short line the owner's Personal Assistant says in its own pop-up, to point
 * players at a part of the game they may not have tried (Courtney, 2026-12-03). For example
 * "Have you tried a tournament? It's a good way to earn the club extra money."
 *
 * SERVED IN GET /api/game-config `featureTips` (see toConfigArray()), so the app gets the list
 * at boot with the rest of its config and keeps it for offline play. Nothing here is per user:
 * the app decides on the device which tip fits the save (trigger, week, country, tier) and
 * remembers per account which tips it has shown, so each tip is shown once per player.
 *
 * The app shows at most one tip per app session, at a calm moment after a week advance, never
 * over the match/event chain.
 */
#[ORM\Entity(repositoryClass: FeatureTipRepository::class)]
#[ORM\Table(name: 'feature_tip')]
#[ORM\UniqueConstraint(name: 'uniq_feature_tip_slug', columns: ['slug'])]
#[ORM\HasLifecycleCallbacks]
#[UniqueEntity(fields: ['slug'], message: 'Another tip already uses this slug.')]
class FeatureTip
{
    public const MESSAGE_MAX = 400;

    #[ORM\Id]
    #[ORM\Column(type: 'uuid')]
    private Uuid $id;

    /**
     * Stable key: what the app remembers as "seen" and what Amplitude reports as `tip`.
     * Locked after creation, because changing it would show the tip again to everyone.
     */
    #[ORM\Column(length: 60)]
    #[Assert\NotBlank]
    #[Assert\Regex(pattern: '/^[a-z0-9]+(?:-[a-z0-9]+)*$/', message: 'Lowercase letters, digits and single hyphens only, e.g. try-tournaments.')]
    #[Assert\Length(max: 60)]
    private string $slug = '';

    /** What the PA says. Plain text; {club} and {pa} are replaced in the app. */
    #[ORM\Column(type: 'text')]
    #[Assert\NotBlank]
    #[Assert\Length(max: self::MESSAGE_MAX)]
    private string $message = '';

    #[ORM\Column(length: 40, enumType: FeatureTipTarget::class)]
    private FeatureTipTarget $target = FeatureTipTarget::GENERAL;

    #[ORM\Column(name: 'trigger_rule', length: 40, enumType: FeatureTipTrigger::class)]
    private FeatureTipTrigger $trigger = FeatureTipTrigger::AFTER_ADVANCE;

    /**
     * The screen a "When a screen opens" tip belongs to (2026-12-16). Required for that trigger,
     * ignored (and cleared) for the others.
     */
    #[ORM\Column(length: 40, nullable: true, enumType: FeatureTipScreen::class)]
    private ?FeatureTipScreen $screen = null;

    /** Higher wins when several tips fit at once. */
    #[ORM\Column]
    #[Assert\Range(min: 1, max: 100)]
    private int $priority = 50;

    /** Earliest game week of the save (week 1 = the club's first week; it keeps counting across seasons). Null = any week. */
    #[ORM\Column(nullable: true)]
    #[Assert\Range(min: 1, max: 1000)]
    private ?int $minWeek = null;

    /** Country codes (e.g. EN, ES). Null = every country. @var list<string>|null */
    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $countries = null;

    /** League tier range, 1 = top. Null = no limit on that side. */
    #[ORM\Column(nullable: true)]
    #[Assert\Range(min: 1, max: 20)]
    private ?int $minTier = null;

    #[ORM\Column(nullable: true)]
    #[Assert\Range(min: 1, max: 20)]
    private ?int $maxTier = null;

    /** Skip players who have already opened the target feature (ignored for "general"). */
    #[ORM\Column(options: ['default' => true])]
    private bool $onlyIfUnused = true;

    /** Adds a "Take me there" button that opens the target feature. */
    #[ORM\Column(options: ['default' => false])]
    private bool $showLink = false;

    #[ORM\Column(options: ['default' => true])]
    private bool $isActive = true;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $startsAt = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $endsAt = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column]
    private \DateTimeImmutable $updatedAt;

    public function __construct()
    {
        $this->id        = new UuidV7();
        $this->createdAt = new \DateTimeImmutable();
        $this->updatedAt = $this->createdAt;
    }

    #[ORM\PreUpdate]
    public function touch(): void
    {
        $this->updatedAt = new \DateTimeImmutable();
    }

    #[Assert\Callback]
    public function validateRanges(ExecutionContextInterface $context): void
    {
        if ($this->minTier !== null && $this->maxTier !== null && $this->minTier > $this->maxTier) {
            $context->buildViolation('Top tier must be a number no bigger than bottom tier (1 is the top league).')
                ->atPath('minTier')->addViolation();
        }
        if ($this->trigger === FeatureTipTrigger::SCREEN_OPEN && $this->screen === null) {
            $context->buildViolation('Pick the screen this tip pops up on.')
                ->atPath('screen')->addViolation();
        }
        if ($this->startsAt !== null && $this->endsAt !== null && $this->startsAt > $this->endsAt) {
            $context->buildViolation('The start must be before the end.')
                ->atPath('endsAt')->addViolation();
        }
    }

    /**
     * The shape served in GET /api/game-config `featureTips`. The app re-checks the dates on the
     * device too, because a bundled offline copy can outlive its window.
     *
     * @return array<string, mixed>
     */
    public function toConfigArray(): array
    {
        return [
            'id'           => (string) $this->id,
            'slug'         => $this->slug,
            'message'      => $this->message,
            'target'       => $this->target->value,
            'trigger'      => $this->trigger->value,
            // Only for trigger screen_open; null otherwise (2026-12-16).
            'screen'       => $this->trigger === FeatureTipTrigger::SCREEN_OPEN ? $this->screen?->value : null,
            'priority'     => $this->priority,
            'minWeek'      => $this->minWeek,
            'countries'    => $this->countries,
            'minTier'      => $this->minTier,
            'maxTier'      => $this->maxTier,
            'onlyIfUnused' => $this->onlyIfUnused,
            'showLink'     => $this->showLink,
            'startsAt'     => $this->startsAt?->format(\DateTimeInterface::ATOM),
            'endsAt'       => $this->endsAt?->format(\DateTimeInterface::ATOM),
        ];
    }

    public function getId(): Uuid { return $this->id; }

    public function getSlug(): string { return $this->slug; }
    public function setSlug(?string $slug): void { $this->slug = trim((string) $slug); }

    public function getMessage(): string { return $this->message; }
    public function setMessage(?string $message): void { $this->message = trim((string) $message); }

    public function getTarget(): FeatureTipTarget { return $this->target; }
    public function setTarget(FeatureTipTarget $target): void { $this->target = $target; }

    public function getTrigger(): FeatureTipTrigger { return $this->trigger; }
    public function setTrigger(FeatureTipTrigger $trigger): void { $this->trigger = $trigger; }

    public function getScreen(): ?FeatureTipScreen { return $this->screen; }
    public function setScreen(?FeatureTipScreen $screen): void { $this->screen = $screen; }

    public function getPriority(): int { return $this->priority; }
    public function setPriority(?int $priority): void { $this->priority = $priority ?? 50; }

    public function getMinWeek(): ?int { return $this->minWeek; }
    public function setMinWeek(?int $minWeek): void { $this->minWeek = $minWeek; }

    /** @return list<string>|null */
    public function getCountries(): ?array { return $this->countries; }

    /** @param list<string>|null $countries */
    public function setCountries(?array $countries): void
    {
        $clean = array_values(array_unique(array_filter(array_map(
            static fn ($c) => strtoupper(trim((string) $c)),
            $countries ?? [],
        ), static fn (string $c) => $c !== '')));
        $this->countries = $clean === [] ? null : $clean;
    }

    /** The admin form edits the countries as "EN, ES". */
    public function getCountriesText(): string { return implode(', ', $this->countries ?? []); }
    public function setCountriesText(?string $text): void
    {
        $this->setCountries(preg_split('/[\s,;]+/', (string) $text) ?: []);
    }

    public function getMinTier(): ?int { return $this->minTier; }
    public function setMinTier(?int $minTier): void { $this->minTier = $minTier; }

    public function getMaxTier(): ?int { return $this->maxTier; }
    public function setMaxTier(?int $maxTier): void { $this->maxTier = $maxTier; }

    public function isOnlyIfUnused(): bool { return $this->onlyIfUnused; }
    public function setOnlyIfUnused(bool $onlyIfUnused): void { $this->onlyIfUnused = $onlyIfUnused; }

    public function isShowLink(): bool { return $this->showLink; }
    public function setShowLink(bool $showLink): void { $this->showLink = $showLink; }

    public function isActive(): bool { return $this->isActive; }
    public function setIsActive(bool $isActive): void { $this->isActive = $isActive; }

    public function getStartsAt(): ?\DateTimeImmutable { return $this->startsAt; }
    public function setStartsAt(?\DateTimeImmutable $startsAt): void { $this->startsAt = $startsAt; }

    public function getEndsAt(): ?\DateTimeImmutable { return $this->endsAt; }
    public function setEndsAt(?\DateTimeImmutable $endsAt): void { $this->endsAt = $endsAt; }

    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }
    public function getUpdatedAt(): \DateTimeImmutable { return $this->updatedAt; }
}
