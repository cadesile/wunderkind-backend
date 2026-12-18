<?php

declare(strict_types=1);

namespace App\Entity\TournamentCard;

use App\Enum\TournamentCard\CardBand;
use App\Repository\TournamentCard\CardPackBandRepository;
use App\Service\TournamentCard\CardArt;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Uid\UuidV7;

/**
 * The shop and reward settings for one pack band (Low, Mid, High): its price range, the frame
 * colour and sprite art of its pack face, how many cards it holds, and the band odds of each
 * card inside. One row per band.
 *
 * The shop price is rolled inside [priceMinPence, priceMaxPence] once per ISO week
 * (CardPackPricing), so every player sees the same price that week and it moves week to week.
 */
#[ORM\Entity(repositoryClass: CardPackBandRepository::class)]
#[ORM\Table(name: 'card_pack_band')]
#[ORM\UniqueConstraint(name: 'uq_card_pack_band_band', columns: ['band'])]
class CardPackBand
{
    #[ORM\Id]
    #[ORM\Column(type: 'uuid', unique: true)]
    // Uuid, not UuidV7: the migration seeds rows with gen_random_uuid() (v4).
    private Uuid $id;

    #[ORM\Column(length: 10, enumType: CardBand::class)]
    private CardBand $band;

    #[ORM\Column(length: 60, nullable: true)]
    private ?string $name = null;

    #[ORM\Column(type: 'bigint')]
    private int $priceMinPence = 0;

    #[ORM\Column(type: 'bigint')]
    private int $priceMaxPence = 0;

    /** Pack frame + header colour, #rrggbb. Null = the band's own colour in the app. */
    #[ORM\Column(length: 7, nullable: true)]
    private ?string $colour = null;

    /** card16 sprite config for the pack face, possibly partial; null = the band's default. */
    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $art = null;

    #[ORM\Column(type: 'smallint', options: ['default' => 5])]
    private int $cardsPerPack = 5;

    /** Relative odds that each card in the pack is Low / Mid / High. */
    #[ORM\Column(type: 'smallint')]
    private int $oddsLow = 0;

    #[ORM\Column(type: 'smallint')]
    private int $oddsMid = 0;

    #[ORM\Column(type: 'smallint')]
    private int $oddsHigh = 0;

    /** Off = not sold in the shop (rewards can still grant it). */
    #[ORM\Column(options: ['default' => true])]
    private bool $onSale = true;

    public function __construct(CardBand $band = CardBand::LOW)
    {
        $this->id   = new UuidV7();
        $this->band = $band;
    }

    public function getId(): Uuid { return $this->id; }
    public function getBand(): CardBand { return $this->band; }
    public function setBand(CardBand $band): static { $this->band = $band; return $this; }
    public function getName(): ?string { return $this->name; }
    public function setName(?string $name): static { $this->name = $name !== null && trim($name) !== '' ? trim($name) : null; return $this; }
    public function getPriceMinPence(): int { return (int) $this->priceMinPence; }
    public function setPriceMinPence(int $pence): static { $this->priceMinPence = max(0, $pence); return $this; }
    public function getPriceMaxPence(): int { return (int) $this->priceMaxPence; }
    public function setPriceMaxPence(int $pence): static { $this->priceMaxPence = max(0, $pence); return $this; }
    public function getColour(): ?string { return $this->colour; }
    public function setColour(?string $colour): static
    {
        $this->colour = $colour !== null && preg_match('/^#[0-9a-fA-F]{6}$/', $colour) === 1 ? strtolower($colour) : null;
        return $this;
    }
    public function getArt(): ?array { return $this->art; }
    public function setArt(?array $art): static { $this->art = CardArt::validate($art); return $this; }
    public function getCardsPerPack(): int { return $this->cardsPerPack; }
    public function setCardsPerPack(int $n): static { $this->cardsPerPack = max(1, min(10, $n)); return $this; }
    public function getOddsLow(): int { return $this->oddsLow; }
    public function setOddsLow(int $v): static { $this->oddsLow = max(0, $v); return $this; }
    public function getOddsMid(): int { return $this->oddsMid; }
    public function setOddsMid(int $v): static { $this->oddsMid = max(0, $v); return $this; }
    public function getOddsHigh(): int { return $this->oddsHigh; }
    public function setOddsHigh(int $v): static { $this->oddsHigh = max(0, $v); return $this; }
    public function isOnSale(): bool { return $this->onSale; }
    public function setOnSale(bool $onSale): static { $this->onSale = $onSale; return $this; }

    /** @return array{low:int, mid:int, high:int} */
    public function odds(): array
    {
        return ['low' => $this->oddsLow, 'mid' => $this->oddsMid, 'high' => $this->oddsHigh];
    }

    /** The low/high bounds in order, whichever way the admin typed them. */
    public function priceRange(): array
    {
        return [min($this->getPriceMinPence(), $this->getPriceMaxPence()), max($this->getPriceMinPence(), $this->getPriceMaxPence())];
    }

    public function __toString(): string
    {
        return $this->name ?? ($this->band->label() . ' pack');
    }
}
