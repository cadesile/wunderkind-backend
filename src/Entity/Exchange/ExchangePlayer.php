<?php

declare(strict_types=1);

namespace App\Entity\Exchange;

use App\Repository\Exchange\ExchangePlayerRepository;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\UuidV7;

/**
 * One footballer as the Transfer Exchange knows him, across every time he is listed
 * (Courtney, 2026-12-20).
 *
 * A player keeps this id for life: the device stores it on the player row
 * (`players.exchange_player_id`) when he is first listed, and the buyer's new player row carries
 * the same id, so a player sold three times is one row here with three sold listings. That is
 * what the website's player journey and "most active players" read.
 *
 * Totals are kept on the row (not summed on every page view) and only ever move when a listing
 * closes, inside ExchangeService.
 */
#[ORM\Entity(repositoryClass: ExchangePlayerRepository::class)]
#[ORM\Table(name: 'exchange_player')]
#[ORM\Index(columns: ['times_sold'], name: 'idx_exchange_player_times_sold')]
class ExchangePlayer
{
    #[ORM\Id]
    #[ORM\Column(type: 'uuid', unique: true)]
    private UuidV7 $id;

    #[ORM\Column(length: 120)]
    private string $name;

    #[ORM\Column(length: 8)]
    private string $position;

    #[ORM\Column(length: 64, nullable: true)]
    private ?string $nationality;

    #[ORM\Column(type: 'integer', options: ['default' => 0])]
    private int $timesListed = 0;

    #[ORM\Column(type: 'integer', options: ['default' => 0])]
    private int $timesSold = 0;

    #[ORM\Column(type: 'integer', options: ['default' => 0])]
    private int $totalBids = 0;

    /** Sum of every winning fee, England pence. */
    #[ORM\Column(type: 'bigint', options: ['default' => 0])]
    private string $totalFeesPence = '0';

    #[ORM\Column(type: 'datetime_immutable')]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(type: 'datetime_immutable')]
    private \DateTimeImmutable $updatedAt;

    public function __construct(string $name, string $position, ?string $nationality)
    {
        $this->id          = new UuidV7();
        $this->name        = mb_substr($name, 0, 120);
        $this->position    = mb_substr($position, 0, 8);
        $this->nationality = $nationality === null ? null : mb_substr($nationality, 0, 64);
        $this->createdAt   = new \DateTimeImmutable();
        $this->updatedAt   = $this->createdAt;
    }

    public function getId(): UuidV7 { return $this->id; }
    public function getName(): string { return $this->name; }
    public function getPosition(): string { return $this->position; }
    public function getNationality(): ?string { return $this->nationality; }
    public function getTimesListed(): int { return $this->timesListed; }
    public function getTimesSold(): int { return $this->timesSold; }
    public function getTotalBids(): int { return $this->totalBids; }
    public function getTotalFeesPence(): int { return (int) $this->totalFeesPence; }
    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }
    public function getUpdatedAt(): \DateTimeImmutable { return $this->updatedAt; }

    /** A new listing: the latest name/position/nationality win (a player can be retrained). */
    public function recordListed(string $name, string $position, ?string $nationality): void
    {
        $this->name        = mb_substr($name, 0, 120);
        $this->position    = mb_substr($position, 0, 8);
        $this->nationality = $nationality === null ? null : mb_substr($nationality, 0, 64);
        $this->timesListed++;
        $this->updatedAt   = new \DateTimeImmutable();
    }

    public function recordBid(): void
    {
        $this->totalBids++;
        $this->updatedAt = new \DateTimeImmutable();
    }

    public function recordSold(int $feePence): void
    {
        $this->timesSold++;
        $this->totalFeesPence = (string) ((int) $this->totalFeesPence + $feePence);
        $this->updatedAt      = new \DateTimeImmutable();
    }
}
