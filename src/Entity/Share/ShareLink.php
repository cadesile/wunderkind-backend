<?php

declare(strict_types=1);

namespace App\Entity\Share;

use App\Entity\Club;
use App\Entity\User;
use App\Repository\Share\ShareLinkRepository;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\UuidV7;

/**
 * One share from the app: an owner sharing their club page or their own profile page
 * (Courtney, 2026-12-18, "Build owner profiles and club sharing", phase 2).
 *
 * The shared URL is the public page plus `?s={code}`. The code is what ties a later visit
 * back to this row, and so to the owner who is paid for it. A new row per tap: every share
 * gets its own code, so the per-link visitor cap is per share, and the per-day cap
 * (GameConfig::shareVisitRewardsPerDay) is what bounds an owner who taps SHARE all day.
 *
 * `rewardPence` is the flat share reward paid for THIS share, 0 when the cooldown had not
 * run out (or the reward is off). The ledger row is the record of payment; this copy is for
 * the cooldown check and the app's history, so neither has to read the ledger.
 */
#[ORM\Entity(repositoryClass: ShareLinkRepository::class)]
#[ORM\Table(name: 'share_link')]
#[ORM\UniqueConstraint(name: 'uniq_share_link_code', columns: ['code'])]
#[ORM\Index(name: 'idx_share_link_user_created', columns: ['user_id', 'created_at'])]
class ShareLink
{
    public const KIND_CLUB  = 'club';
    public const KIND_OWNER = 'owner';
    public const KINDS = [self::KIND_CLUB, self::KIND_OWNER];

    /**
     * What prompted the share, for reporting only (no effect on rewards). `manual` is a SHARE
     * button the owner pressed unprompted; the rest are the in-app moments from the plan.
     */
    public const MOMENTS = [
        'manual', 'promotion', 'title', 'cup_win', 'cup_round', 'stadium_built',
        'facility_built', 'season_end', 'big_win', 'signing', 'plot_bought', 'rich_list', 'card_pack',
    ];

    #[ORM\Id]
    #[ORM\Column(type: 'uuid', unique: true)]
    private UuidV7 $id;

    #[ORM\Column(length: 16)]
    private string $code;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private User $user;

    /** The club shared; null for an owner-profile share. Nulled if the club is deleted. */
    #[ORM\ManyToOne(targetEntity: Club::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?Club $club;

    #[ORM\Column(length: 8)]
    private string $kind;

    #[ORM\Column(length: 24)]
    private string $moment;

    #[ORM\Column(type: 'bigint', options: ['default' => 0])]
    private int|string $rewardPence = 0;

    /** Unique visitors counted (bots and repeat visitors are not). */
    #[ORM\Column(type: 'integer', options: ['default' => 0])]
    private int $visitCount = 0;

    /** Of those, how many were paid for. */
    #[ORM\Column(type: 'integer', options: ['default' => 0])]
    private int $paidVisitCount = 0;

    #[ORM\Column(type: 'bigint', options: ['default' => 0])]
    private int|string $visitRewardPence = 0;

    #[ORM\Column(type: 'datetime_immutable')]
    private \DateTimeImmutable $createdAt;

    public function __construct(string $code, User $user, ?Club $club, string $kind, string $moment, ?\DateTimeImmutable $now = null)
    {
        if (!in_array($kind, self::KINDS, true)) {
            throw new \InvalidArgumentException('Unknown share kind: ' . $kind);
        }
        if ($kind === self::KIND_CLUB && $club === null) {
            throw new \InvalidArgumentException('A club share needs its club.');
        }

        $this->id        = new UuidV7();
        $this->code      = $code;
        $this->user      = $user;
        $this->club      = $kind === self::KIND_CLUB ? $club : null;
        $this->kind      = $kind;
        $this->moment    = in_array($moment, self::MOMENTS, true) ? $moment : 'manual';
        $this->createdAt = $now ?? new \DateTimeImmutable();
    }

    public function getId(): UuidV7 { return $this->id; }
    public function getCode(): string { return $this->code; }
    public function getUser(): User { return $this->user; }
    public function getClub(): ?Club { return $this->club; }
    public function getKind(): string { return $this->kind; }
    public function getMoment(): string { return $this->moment; }
    public function getRewardPence(): int { return (int) $this->rewardPence; }
    public function setRewardPence(int $pence): void { $this->rewardPence = max(0, $pence); }
    public function getVisitCount(): int { return $this->visitCount; }
    public function getPaidVisitCount(): int { return $this->paidVisitCount; }
    public function getVisitRewardPence(): int { return (int) $this->visitRewardPence; }
    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }

    public function countVisit(int $paidPence): void
    {
        $this->visitCount++;
        if ($paidPence > 0) {
            $this->paidVisitCount++;
            $this->visitRewardPence = $this->getVisitRewardPence() + $paidPence;
        }
    }
}
