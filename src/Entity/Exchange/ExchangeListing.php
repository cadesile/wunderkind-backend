<?php

declare(strict_types=1);

namespace App\Entity\Exchange;

use App\Entity\User;
use App\Enum\Exchange\ExchangeListingStatus;
use App\Repository\Exchange\ExchangeListingRepository;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\UuidV7;

/**
 * One auction on the Transfer Exchange (Courtney, 2026-12-20): an owner lists a player with a
 * starting bid, an optional buy now price and a real-world clock (12/24/48/72 h).
 *
 * MONEY IS ENGLAND PENCE. Every figure here is at country factor 1.0; each device scales it by
 * its own club's country factor for display and for paying. The server never touches a club or
 * owner balance (finance rule): the buyer's device pays from its DoF pot when it collects, the
 * seller's device credits its balance when it collects.
 *
 * CLUBS AND OWNERS ARE COPIED AS STRINGS. Clubs are deleted when sold or folded; the history of
 * who sold whom to whom must outlive them, so there is no FK to club, same technique as
 * ClubSale::$clubId. Users are FKs (an erased account takes its listings and bids with it).
 *
 * THE SNAPSHOT is the whole player as the seller's device held him when listed (attributes,
 * personality, history, date of birth). The buyer's device builds the new player from it. The
 * website never shows ability from it.
 */
#[ORM\Entity(repositoryClass: ExchangeListingRepository::class)]
#[ORM\Table(name: 'exchange_listing')]
#[ORM\Index(columns: ['status', 'ends_at'], name: 'idx_exchange_listing_status_ends')]
#[ORM\Index(columns: ['seller_club_id', 'status'], name: 'idx_exchange_listing_seller_club_status')]
#[ORM\Index(columns: ['ended_at'], name: 'idx_exchange_listing_ended')]
#[ORM\UniqueConstraint(name: 'uq_exchange_listing_seller_key', columns: ['seller_id', 'idempotency_key'])]
class ExchangeListing
{
    public const METHOD_BID = 'bid';
    public const METHOD_BUY_NOW = 'buy_now';

    #[ORM\Id]
    #[ORM\Column(type: 'uuid', unique: true)]
    private UuidV7 $id;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ExchangePlayer $exchangePlayer;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private User $seller;

    #[ORM\Column(length: 64, nullable: true)]
    private ?string $idempotencyKey;

    #[ORM\Column(name: 'seller_club_id', length: 36)]
    private string $sellerClubId;

    #[ORM\Column(length: 100)]
    private string $sellerClubName;

    #[ORM\Column(length: 8, nullable: true)]
    private ?string $sellerClubCountry;

    #[ORM\Column(length: 120, nullable: true)]
    private ?string $sellerOwnerName;

    /** The seller's local player id, so his device can find the row again. */
    #[ORM\Column(length: 64)]
    private string $sellerPlayerLocalId;

    #[ORM\Column(type: 'json')]
    private array $snapshot;

    #[ORM\Column(length: 120)]
    private string $playerName;

    #[ORM\Column(length: 8)]
    private string $position;

    #[ORM\Column(length: 64, nullable: true)]
    private ?string $nationality;

    #[ORM\Column(type: 'smallint')]
    private int $ageAtListing;

    #[ORM\Column(type: 'integer')]
    private int $contractWeeksAtListing;

    #[ORM\Column(type: 'bigint')]
    private string $startingBidPence;

    #[ORM\Column(type: 'bigint', nullable: true)]
    private ?string $buyNowPence;

    #[ORM\Column(type: 'bigint', nullable: true)]
    private ?string $currentBidPence = null;

    #[ORM\Column(type: 'integer', options: ['default' => 0])]
    private int $bidCount = 0;

    #[ORM\Column(type: 'smallint')]
    private int $durationHours;

    #[ORM\Column(type: 'datetime_immutable')]
    private \DateTimeImmutable $startsAt;

    #[ORM\Column(type: 'datetime_immutable')]
    private \DateTimeImmutable $endsAt;

    #[ORM\Column(length: 16, enumType: ExchangeListingStatus::class)]
    private ExchangeListingStatus $status = ExchangeListingStatus::LIVE;

    #[ORM\Column(length: 16, nullable: true)]
    private ?string $method = null;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $endedAt = null;

    #[ORM\Column(type: 'bigint', nullable: true)]
    private ?string $finalFeePence = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?User $winner = null;

    #[ORM\Column(length: 36, nullable: true)]
    private ?string $winnerClubId = null;

    #[ORM\Column(length: 100, nullable: true)]
    private ?string $winnerClubName = null;

    #[ORM\Column(length: 8, nullable: true)]
    private ?string $winnerClubCountry = null;

    #[ORM\Column(length: 120, nullable: true)]
    private ?string $winnerOwnerName = null;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $sellerCollectedAt = null;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $buyerCollectedAt = null;

    #[ORM\Column(length: 32, nullable: true)]
    private ?string $withdrawReason = null;

    #[ORM\Column(type: 'datetime_immutable')]
    private \DateTimeImmutable $createdAt;

    public function __construct(
        ExchangePlayer $exchangePlayer,
        User $seller,
        ?string $idempotencyKey,
        string $sellerClubId,
        string $sellerClubName,
        ?string $sellerClubCountry,
        ?string $sellerOwnerName,
        string $sellerPlayerLocalId,
        array $snapshot,
        int $ageAtListing,
        int $contractWeeksAtListing,
        int $startingBidPence,
        ?int $buyNowPence,
        int $durationHours,
        \DateTimeImmutable $now,
    ) {
        $this->id                     = new UuidV7();
        $this->exchangePlayer         = $exchangePlayer;
        $this->seller                 = $seller;
        $this->idempotencyKey         = $idempotencyKey;
        $this->sellerClubId           = $sellerClubId;
        $this->sellerClubName         = mb_substr($sellerClubName, 0, 100);
        $this->sellerClubCountry      = $sellerClubCountry;
        $this->sellerOwnerName        = $sellerOwnerName === null ? null : mb_substr($sellerOwnerName, 0, 120);
        $this->sellerPlayerLocalId    = mb_substr($sellerPlayerLocalId, 0, 64);
        $this->snapshot               = $snapshot;
        $this->playerName             = $exchangePlayer->getName();
        $this->position               = $exchangePlayer->getPosition();
        $this->nationality            = $exchangePlayer->getNationality();
        $this->ageAtListing           = $ageAtListing;
        $this->contractWeeksAtListing = $contractWeeksAtListing;
        $this->startingBidPence       = (string) $startingBidPence;
        $this->buyNowPence            = $buyNowPence === null ? null : (string) $buyNowPence;
        $this->durationHours          = $durationHours;
        $this->startsAt               = $now;
        $this->endsAt                 = $now->modify('+' . $durationHours . ' hours');
        $this->createdAt              = $now;
    }

    public function getId(): UuidV7 { return $this->id; }
    public function getExchangePlayer(): ExchangePlayer { return $this->exchangePlayer; }
    public function getSeller(): User { return $this->seller; }
    public function getIdempotencyKey(): ?string { return $this->idempotencyKey; }
    public function getSellerClubId(): string { return $this->sellerClubId; }
    public function getSellerClubName(): string { return $this->sellerClubName; }
    public function getSellerClubCountry(): ?string { return $this->sellerClubCountry; }
    public function getSellerOwnerName(): ?string { return $this->sellerOwnerName; }
    public function getSellerPlayerLocalId(): string { return $this->sellerPlayerLocalId; }
    public function getSnapshot(): array { return $this->snapshot; }
    public function getPlayerName(): string { return $this->playerName; }
    public function getPosition(): string { return $this->position; }
    public function getNationality(): ?string { return $this->nationality; }
    public function getAgeAtListing(): int { return $this->ageAtListing; }
    public function getContractWeeksAtListing(): int { return $this->contractWeeksAtListing; }
    public function getStartingBidPence(): int { return (int) $this->startingBidPence; }
    public function getBuyNowPence(): ?int { return $this->buyNowPence === null ? null : (int) $this->buyNowPence; }
    public function getCurrentBidPence(): ?int { return $this->currentBidPence === null ? null : (int) $this->currentBidPence; }
    public function getBidCount(): int { return $this->bidCount; }
    public function getDurationHours(): int { return $this->durationHours; }
    public function getStartsAt(): \DateTimeImmutable { return $this->startsAt; }
    public function getEndsAt(): \DateTimeImmutable { return $this->endsAt; }
    public function getStatus(): ExchangeListingStatus { return $this->status; }
    public function isLive(): bool { return $this->status === ExchangeListingStatus::LIVE; }
    public function getMethod(): ?string { return $this->method; }
    public function getEndedAt(): ?\DateTimeImmutable { return $this->endedAt; }
    public function getFinalFeePence(): ?int { return $this->finalFeePence === null ? null : (int) $this->finalFeePence; }
    public function getWinner(): ?User { return $this->winner; }
    public function getWinnerClubId(): ?string { return $this->winnerClubId; }
    public function getWinnerClubName(): ?string { return $this->winnerClubName; }
    public function getWinnerClubCountry(): ?string { return $this->winnerClubCountry; }
    public function getWinnerOwnerName(): ?string { return $this->winnerOwnerName; }
    public function getSellerCollectedAt(): ?\DateTimeImmutable { return $this->sellerCollectedAt; }
    public function getBuyerCollectedAt(): ?\DateTimeImmutable { return $this->buyerCollectedAt; }
    public function getWithdrawReason(): ?string { return $this->withdrawReason; }
    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }

    /** The lowest bid that would be accepted now, England pence. */
    public function minimumNextBid(float $stepPercent): int
    {
        $current = $this->getCurrentBidPence();
        if ($current === null) {
            return $this->getStartingBidPence();
        }
        // Whole pounds, rounded up, never less than £1 more than the current bid.
        $raised = (int) (ceil($current * (1 + max(0.0, $stepPercent) / 100) / 100) * 100);
        return max($raised, $current + 100);
    }

    /** Buy now is offered until the bidding reaches it. */
    public function isBuyNowAvailable(): bool
    {
        $buyNow = $this->getBuyNowPence();
        if ($buyNow === null || !$this->isLive()) {
            return false;
        }
        $current = $this->getCurrentBidPence();
        return $current === null || $current < $buyNow;
    }

    public function recordBid(int $amountPence, \DateTimeImmutable $now, int $lateWindowSeconds): void
    {
        $this->currentBidPence = (string) $amountPence;
        $this->bidCount++;
        // A bid in the last N seconds puts N seconds back on the clock.
        if ($lateWindowSeconds > 0) {
            $floor = $now->modify('+' . $lateWindowSeconds . ' seconds');
            if ($this->endsAt < $floor) {
                $this->endsAt = $floor;
            }
        }
    }

    public function markSold(string $method, int $feePence, User $winner, string $clubId, string $clubName, ?string $clubCountry, ?string $ownerName, \DateTimeImmutable $now): void
    {
        $this->status            = ExchangeListingStatus::SOLD;
        $this->method            = $method;
        $this->finalFeePence     = (string) $feePence;
        $this->winner            = $winner;
        $this->winnerClubId      = $clubId;
        $this->winnerClubName    = mb_substr($clubName, 0, 100);
        $this->winnerClubCountry = $clubCountry;
        $this->winnerOwnerName   = $ownerName === null ? null : mb_substr($ownerName, 0, 120);
        $this->endedAt           = $now;
        if ($method === self::METHOD_BUY_NOW) {
            $this->endsAt = $now;
        }
    }

    public function markUnsold(\DateTimeImmutable $now): void
    {
        $this->status  = ExchangeListingStatus::UNSOLD;
        $this->endedAt = $now;
    }

    public function markWithdrawn(?string $reason, \DateTimeImmutable $now): void
    {
        $this->status         = ExchangeListingStatus::WITHDRAWN;
        $this->withdrawReason = $reason === null ? null : mb_substr($reason, 0, 32);
        $this->endedAt        = $now;
        $this->endsAt         = $now;
    }

    public function markSellerCollected(\DateTimeImmutable $now): void
    {
        $this->sellerCollectedAt ??= $now;
    }

    public function markBuyerCollected(\DateTimeImmutable $now): void
    {
        $this->buyerCollectedAt ??= $now;
    }
}
