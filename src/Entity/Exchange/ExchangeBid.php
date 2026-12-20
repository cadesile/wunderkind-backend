<?php

declare(strict_types=1);

namespace App\Entity\Exchange;

use App\Entity\User;
use App\Repository\Exchange\ExchangeBidRepository;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\UuidV7;

/**
 * One bid on a Transfer Exchange listing (Courtney, 2026-12-20). England pence. The bidding
 * club and owner are copied as strings for the same reason as on ExchangeListing.
 */
#[ORM\Entity(repositoryClass: ExchangeBidRepository::class)]
#[ORM\Table(name: 'exchange_bid')]
#[ORM\Index(columns: ['listing_id', 'amount_pence'], name: 'idx_exchange_bid_listing_amount')]
#[ORM\Index(columns: ['bidder_id', 'placed_at'], name: 'idx_exchange_bid_bidder_placed')]
#[ORM\UniqueConstraint(name: 'uq_exchange_bid_listing_key', columns: ['listing_id', 'idempotency_key'])]
class ExchangeBid
{
    #[ORM\Id]
    #[ORM\Column(type: 'uuid', unique: true)]
    private UuidV7 $id;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'listing_id', nullable: false, onDelete: 'CASCADE')]
    private ExchangeListing $listing;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'bidder_id', nullable: false, onDelete: 'CASCADE')]
    private User $bidder;

    #[ORM\Column(length: 36)]
    private string $bidderClubId;

    #[ORM\Column(length: 100)]
    private string $bidderClubName;

    #[ORM\Column(length: 8, nullable: true)]
    private ?string $bidderClubCountry;

    #[ORM\Column(length: 120, nullable: true)]
    private ?string $bidderOwnerName;

    #[ORM\Column(name: 'amount_pence', type: 'bigint')]
    private string $amountPence;

    #[ORM\Column(name: 'idempotency_key', length: 64, nullable: true)]
    private ?string $idempotencyKey;

    #[ORM\Column(name: 'placed_at', type: 'datetime_immutable')]
    private \DateTimeImmutable $placedAt;

    public function __construct(
        ExchangeListing $listing,
        User $bidder,
        string $bidderClubId,
        string $bidderClubName,
        ?string $bidderClubCountry,
        ?string $bidderOwnerName,
        int $amountPence,
        ?string $idempotencyKey,
        \DateTimeImmutable $now,
    ) {
        $this->id                = new UuidV7();
        $this->listing           = $listing;
        $this->bidder            = $bidder;
        $this->bidderClubId      = $bidderClubId;
        $this->bidderClubName    = mb_substr($bidderClubName, 0, 100);
        $this->bidderClubCountry = $bidderClubCountry;
        $this->bidderOwnerName   = $bidderOwnerName === null ? null : mb_substr($bidderOwnerName, 0, 120);
        $this->amountPence       = (string) $amountPence;
        $this->idempotencyKey    = $idempotencyKey;
        $this->placedAt          = $now;
    }

    public function getId(): UuidV7 { return $this->id; }
    public function getListing(): ExchangeListing { return $this->listing; }
    public function getBidder(): User { return $this->bidder; }
    public function getBidderClubId(): string { return $this->bidderClubId; }
    public function getBidderClubName(): string { return $this->bidderClubName; }
    public function getBidderClubCountry(): ?string { return $this->bidderClubCountry; }
    public function getBidderOwnerName(): ?string { return $this->bidderOwnerName; }
    public function getAmountPence(): int { return (int) $this->amountPence; }
    public function getIdempotencyKey(): ?string { return $this->idempotencyKey; }
    public function getPlacedAt(): \DateTimeImmutable { return $this->placedAt; }
}
