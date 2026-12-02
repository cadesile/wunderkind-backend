<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\PaAdviceUsageRepository;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\UuidV7;

/**
 * How many Personal Assistant advice requests one account has made on one UTC day
 * (Courtney, 2026-12-01: usage is held against the account in the database, not in a cache).
 *
 * One row per account per day. There is no reset job: a new day has no row yet, so the count
 * starts again from zero the moment the UTC date changes. Old rows are the usage history.
 *
 * The count is only ever changed by PaAdviceUsageRepository::consume(), one atomic statement,
 * so two requests arriving together can never both take the last one.
 */
#[ORM\Entity(repositoryClass: PaAdviceUsageRepository::class)]
#[ORM\Table(name: 'pa_advice_usage')]
#[ORM\UniqueConstraint(name: 'uniq_pa_advice_usage_user_day', columns: ['user_id', 'usage_date'])]
class PaAdviceUsage
{
    #[ORM\Id]
    #[ORM\Column(type: 'uuid', unique: true)]
    private UuidV7 $id;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private User $user;

    /** The UTC calendar day the requests were made on. */
    #[ORM\Column(type: 'date_immutable')]
    private \DateTimeImmutable $usageDate;

    #[ORM\Column(type: 'integer', options: ['default' => 0])]
    private int $requests = 0;

    public function __construct(User $user, \DateTimeImmutable $usageDate)
    {
        $this->id        = new UuidV7();
        $this->user      = $user;
        $this->usageDate = $usageDate;
    }

    public function getId(): UuidV7 { return $this->id; }
    public function getUser(): User { return $this->user; }
    public function getUsageDate(): \DateTimeImmutable { return $this->usageDate; }
    public function getRequests(): int { return $this->requests; }
}
