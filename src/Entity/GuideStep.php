<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enum\GuideAnchor;
use App\Enum\GuideMoment;
use App\Enum\GuideSignal;
use App\Enum\GuideTarget;
use App\Repository\GuideStepRepository;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Uid\UuidV7;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * One line of the PA's first-season guide (Courtney, 2026-12-06): the owner's Personal Assistant
 * walks a new player through their first weeks, one step at a time, and explains key moments the
 * first time they happen.
 *
 * Two kinds share this table:
 *  - step:   unlocks at a game week, points at one screen, ticked by a completion signal;
 *  - moment: shown once in season 1 when its trigger first fits (first defeat, halfway, ...);
 *  - tour:     one stop of the nav tour that runs straight after SHOW ME AROUND (2026-12-07),
 *              spotlighting a menu section (anchor);
 *  - tutorial: one part of the tournaments tutorial (anchor cup_*).
 *
 * SERVED IN GET /api/game-config `guideSteps` (see toConfigArray()) with the `guideEnabled`
 * switch, so the build-time offline bundle carries the whole guide. Nothing here is per user:
 * the app keeps each account's progress on the device.
 */
#[ORM\Entity(repositoryClass: GuideStepRepository::class)]
#[ORM\Table(name: 'guide_step')]
#[ORM\UniqueConstraint(name: 'uniq_guide_step_slug', columns: ['slug'])]
#[ORM\HasLifecycleCallbacks]
#[UniqueEntity(fields: ['slug'], message: 'Another guide line already uses this slug.')]
class GuideStep
{
    public const KIND_STEP   = 'step';
    public const KIND_MOMENT = 'moment';
    public const KIND_TOUR     = 'tour';
    public const KIND_TUTORIAL = 'tutorial';
    public const KINDS = [self::KIND_STEP, self::KIND_MOMENT, self::KIND_TOUR, self::KIND_TUTORIAL];

    public const MESSAGE_MAX = 400;
    public const NOTE_MAX    = 200;

    #[ORM\Id]
    #[ORM\Column(type: 'uuid')]
    private Uuid $id;

    /** Stable key: what the app stores as done/skipped and Amplitude reports as `step`. Locked after creation. */
    #[ORM\Column(length: 60)]
    #[Assert\NotBlank]
    #[Assert\Regex(pattern: '/^[a-z0-9]+(?:-[a-z0-9]+)*$/', message: 'Lowercase letters, digits and single hyphens only, e.g. meet-squad.')]
    #[Assert\Length(max: 60)]
    private string $slug = '';

    #[ORM\Column(length: 10)]
    #[Assert\Choice(choices: self::KINDS)]
    private string $kind = self::KIND_STEP;

    /** Order in the guide, lowest first (steps only; moments keep it for the admin list). */
    #[ORM\Column]
    #[Assert\Range(min: 1, max: 999)]
    private int $position = 10;

    /** Short checklist name, e.g. "Meet your squad". */
    #[ORM\Column(length: 60)]
    #[Assert\NotBlank]
    #[Assert\Length(max: 60)]
    private string $title = '';

    /** What the PA says. {club}, {owner} and {pa} are filled in on the device. */
    #[ORM\Column(type: 'text')]
    #[Assert\NotBlank]
    #[Assert\Length(max: self::MESSAGE_MAX)]
    private string $message = '';

    /** Button text, e.g. "Set your spending". Null = the app uses "Take me there". */
    #[ORM\Column(length: 40, nullable: true)]
    #[Assert\Length(max: 40)]
    private ?string $buttonLabel = null;

    #[ORM\Column(length: 40, enumType: GuideTarget::class)]
    private GuideTarget $target = GuideTarget::DASHBOARD;

    /** One line shown at the top of the target screen while the step is open. Null = none. */
    #[ORM\Column(type: 'text', nullable: true)]
    #[Assert\Length(max: self::NOTE_MAX)]
    private ?string $screenNote = null;

    /** Steps only: what ticks the step. */
    #[ORM\Column(name: 'completion_signal', length: 40, nullable: true, enumType: GuideSignal::class)]
    private ?GuideSignal $signal = null;

    /** Steps only: first game week of the save it may show (1 = from the start). */
    #[ORM\Column(nullable: true)]
    #[Assert\Range(min: 1, max: 60)]
    private ?int $unlockWeek = null;

    /** Moments only: when it fires. */
    #[ORM\Column(length: 40, nullable: true, enumType: GuideMoment::class)]
    private ?GuideMoment $moment = null;

    /** Tour stops and tutorial parts only: what the line points at. */
    #[ORM\Column(length: 30, nullable: true, enumType: GuideAnchor::class)]
    private ?GuideAnchor $anchor = null;

    #[ORM\Column(options: ['default' => true])]
    private bool $isActive = true;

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
    public function validateKind(ExecutionContextInterface $context): void
    {
        if ($this->kind === self::KIND_STEP) {
            if ($this->signal === null) {
                $context->buildViolation('A step needs "Done when".')->atPath('signal')->addViolation();
            }
            if ($this->unlockWeek === null) {
                $context->buildViolation('A step needs an unlock week (1 = from the start).')->atPath('unlockWeek')->addViolation();
            }
        } elseif ($this->kind === self::KIND_MOMENT) {
            if ($this->moment === null) {
                $context->buildViolation('A key moment needs "Fires when".')->atPath('moment')->addViolation();
            }
        } elseif ($this->anchor === null) {
            $context->buildViolation('A tour stop or tutorial part needs "Points at".')->atPath('anchor')->addViolation();
        } elseif ($this->anchor->isTutorial() !== ($this->kind === self::KIND_TUTORIAL)) {
            $context->buildViolation($this->kind === self::KIND_TUTORIAL
                ? 'A tutorial part points at one of the "Cup tutorial" places.'
                : 'A tour stop points at a "Tour" place.')->atPath('anchor')->addViolation();
        }
    }

    /**
     * The shape served in GET /api/game-config `guideSteps`.
     *
     * @return array<string, mixed>
     */
    public function toConfigArray(): array
    {
        return [
            'slug'        => $this->slug,
            'kind'        => $this->kind,
            'position'    => $this->position,
            'title'       => $this->title,
            'message'     => $this->message,
            'buttonLabel' => $this->buttonLabel,
            'target'      => $this->target->value,
            'screenNote'  => $this->screenNote,
            'signal'      => $this->kind === self::KIND_STEP ? $this->signal?->value : null,
            'unlockWeek'  => $this->kind === self::KIND_STEP ? $this->unlockWeek : null,
            'moment'      => $this->kind === self::KIND_MOMENT ? $this->moment?->value : null,
            'anchor'      => $this->kind === self::KIND_TOUR || $this->kind === self::KIND_TUTORIAL ? $this->anchor?->value : null,
        ];
    }

    public function getId(): Uuid { return $this->id; }

    public function getSlug(): string { return $this->slug; }
    public function setSlug(?string $slug): void { $this->slug = trim((string) $slug); }

    public function getKind(): string { return $this->kind; }
    public function setKind(?string $kind): void { $this->kind = in_array($kind, self::KINDS, true) ? $kind : self::KIND_STEP; }

    public function getPosition(): int { return $this->position; }
    public function setPosition(?int $position): void { $this->position = $position ?? 10; }

    public function getTitle(): string { return $this->title; }
    public function setTitle(?string $title): void { $this->title = trim((string) $title); }

    public function getMessage(): string { return $this->message; }
    public function setMessage(?string $message): void { $this->message = trim((string) $message); }

    public function getButtonLabel(): ?string { return $this->buttonLabel; }
    public function setButtonLabel(?string $v): void { $v = trim((string) $v); $this->buttonLabel = $v === '' ? null : $v; }

    public function getTarget(): GuideTarget { return $this->target; }
    public function setTarget(GuideTarget $target): void { $this->target = $target; }

    public function getScreenNote(): ?string { return $this->screenNote; }
    public function setScreenNote(?string $v): void { $v = trim((string) $v); $this->screenNote = $v === '' ? null : $v; }

    public function getSignal(): ?GuideSignal { return $this->signal; }
    public function setSignal(?GuideSignal $signal): void { $this->signal = $signal; }

    public function getUnlockWeek(): ?int { return $this->unlockWeek; }
    public function setUnlockWeek(?int $unlockWeek): void { $this->unlockWeek = $unlockWeek; }

    public function getMoment(): ?GuideMoment { return $this->moment; }
    public function setMoment(?GuideMoment $moment): void { $this->moment = $moment; }

    public function getAnchor(): ?GuideAnchor { return $this->anchor; }
    public function setAnchor(?GuideAnchor $anchor): void { $this->anchor = $anchor; }
    public function isActive(): bool { return $this->isActive; }
    public function setIsActive(bool $isActive): void { $this->isActive = $isActive; }

    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }
    public function getUpdatedAt(): \DateTimeImmutable { return $this->updatedAt; }
}
