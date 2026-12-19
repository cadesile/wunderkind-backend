<?php

declare(strict_types=1);

namespace App\Entity\Share;

use App\Repository\Share\ShareVisitRepository;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Uid\UuidV7;

/**
 * One unique visitor who opened a shared link (see ShareLink).
 *
 * "Unique" is per link, by `visitorHash`: an HMAC of the visitor's IP address and browser
 * string under the app secret. Neither is stored, and the hash cannot be turned back into
 * them, so the table holds nothing that identifies a person; it only tells two visits from
 * the same browser on the same network apart from two different people. The unique
 * constraint is the dedupe: a second insert for the same pair fails and nothing is paid.
 */
#[ORM\Entity(repositoryClass: ShareVisitRepository::class)]
#[ORM\Table(name: 'share_visit')]
#[ORM\UniqueConstraint(name: 'uniq_share_visit_link_visitor', columns: ['share_link_id', 'visitor_hash'])]
#[ORM\Index(name: 'idx_share_visit_owner_created', columns: ['owner_id', 'created_at'])]
class ShareVisit
{
    #[ORM\Id]
    #[ORM\Column(type: 'uuid', unique: true)]
    private UuidV7 $id;

    #[ORM\ManyToOne(targetEntity: ShareLink::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ShareLink $shareLink;

    /** The link's owner, copied so the per-day cap is one indexed count. */
    #[ORM\Column(type: 'uuid')]
    private Uuid $ownerId;

    #[ORM\Column(length: 64)]
    private string $visitorHash;

    #[ORM\Column(type: 'bigint', options: ['default' => 0])]
    private int|string $rewardPence = 0;

    #[ORM\Column(type: 'datetime_immutable')]
    private \DateTimeImmutable $createdAt;

    public function __construct(ShareLink $shareLink, string $visitorHash, ?\DateTimeImmutable $now = null)
    {
        $this->id          = new UuidV7();
        $this->shareLink   = $shareLink;
        $this->ownerId     = $shareLink->getUser()->getId();
        $this->visitorHash = $visitorHash;
        $this->createdAt   = $now ?? new \DateTimeImmutable();
    }

    public function getId(): UuidV7 { return $this->id; }
    public function getShareLink(): ShareLink { return $this->shareLink; }
    public function getVisitorHash(): string { return $this->visitorHash; }
    public function getRewardPence(): int { return (int) $this->rewardPence; }
    public function setRewardPence(int $pence): void { $this->rewardPence = max(0, $pence); }
    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }
}
