<?php

declare(strict_types=1);

namespace App\Tests\Service\TournamentCard;

use App\Entity\TournamentCard\CardPackBand;
use App\Entity\TournamentCard\TournamentCardDefinition;
use App\Enum\TournamentCard\CardBand;
use App\Enum\TournamentCard\CardEffectType;
use App\Service\TournamentCard\CardArt;
use App\Service\TournamentCard\CardPackPricing;
use App\Service\TournamentCard\CardPackService;
use PHPUnit\Framework\TestCase;

final class CardPackRollTest extends TestCase
{
    public function testRollIsSeededAndRespectsOdds(): void
    {
        $low  = (new TournamentCardDefinition('a-low', CardEffectType::FRESH_LEGS, CardBand::LOW));
        $mid  = (new TournamentCardDefinition('a-mid', CardEffectType::FRESH_LEGS, CardBand::MID));
        $byBand = ['low' => [$low], 'mid' => [$mid], 'high' => []];

        $one = CardPackService::rollDefinitions($byBand, ['low' => 1, 'mid' => 0, 'high' => 0], 5, 42);
        self::assertCount(5, $one);
        self::assertSame(['a-low'], array_values(array_unique(array_map(fn ($d) => $d->getSlug(), $one))));

        // High odds but no High cards: falls back down to Mid, never up.
        $two = CardPackService::rollDefinitions($byBand, ['low' => 0, 'mid' => 0, 'high' => 1], 3, 7);
        self::assertSame(['a-mid'], array_values(array_unique(array_map(fn ($d) => $d->getSlug(), $two))));

        self::assertSame(
            array_map(fn ($d) => $d->getSlug(), CardPackService::rollDefinitions($byBand, ['low' => 5, 'mid' => 5, 'high' => 0], 5, 99)),
            array_map(fn ($d) => $d->getSlug(), CardPackService::rollDefinitions($byBand, ['low' => 5, 'mid' => 5, 'high' => 0], 5, 99)),
        );
    }

    public function testWeeklyPriceIsInRangeWholePoundsAndStableWithinAWeek(): void
    {
        $band = (new CardPackBand(CardBand::MID))->setPriceMinPence(25_000_000)->setPriceMaxPence(50_000_000);
        $mon = new \DateTimeImmutable('2026-12-14 09:00');
        $sun = new \DateTimeImmutable('2026-12-20 22:00');
        $p = CardPackPricing::priceFor($band, $mon);
        self::assertSame($p, CardPackPricing::priceFor($band, $sun));
        self::assertGreaterThanOrEqual(25_000_000, $p);
        self::assertLessThanOrEqual(50_000_000, $p);
        self::assertSame(0, $p % 100);
    }

    public function testArtValidationKeepsOnlyValidKeys(): void
    {
        self::assertNull(CardArt::validate(['motif' => 'nope']));
        self::assertSame(
            ['motif' => 'bolt', 'colour' => '#c8202f'],
            CardArt::validate(['motif' => 'bolt', 'frame' => 'x', 'colour' => '#C8202F', 'ground' => 'red']),
        );
    }
}
