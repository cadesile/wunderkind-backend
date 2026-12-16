<?php

declare(strict_types=1);

namespace App\Tests\Service\Competition;

use App\Entity\TournamentCard\TournamentCardDefinition;
use App\Enum\TournamentCard\CardBand;
use App\Enum\TournamentCard\CardEffectType;
use App\Service\Competition\CompetitionSpoofEntrantService;
use PHPUnit\Framework\TestCase;

final class SpoofCardPickTest extends TestCase
{
    /** @return TournamentCardDefinition[] */
    private function catalogue(): array
    {
        $defs = [];
        foreach (CardEffectType::cases() as $effect) {
            foreach (CardBand::cases() as $band) {
                $defs[] = new TournamentCardDefinition($effect->value . '-' . $band->value, $effect, $band);
            }
        }

        return $defs;
    }

    public function testPicksOneToLimitWithDistinctEffects(): void
    {
        $defs = $this->catalogue();
        for ($n = 0; $n < 200; $n++) {
            $picked = CompetitionSpoofEntrantService::pickSpoofCardDefinitions($defs, 5, static fn (int $a, int $b) => random_int($a, $b));
            self::assertGreaterThanOrEqual(1, count($picked));
            self::assertLessThanOrEqual(5, count($picked));
            $effects = array_map(static fn ($d) => $d->getEffectType()->value, $picked);
            self::assertSame(count($effects), count(array_unique($effects)));
        }
    }

    public function testMaxRandomFillsTheLimit(): void
    {
        $picked = CompetitionSpoofEntrantService::pickSpoofCardDefinitions($this->catalogue(), 3, static fn (int $a, int $b) => $b);
        self::assertCount(3, $picked);
    }

    public function testNoCardsWhenLimitIsZeroOrCatalogueEmptyOrInactive(): void
    {
        $rand = static fn (int $a, int $b) => $b;
        self::assertSame([], CompetitionSpoofEntrantService::pickSpoofCardDefinitions($this->catalogue(), 0, $rand));
        self::assertSame([], CompetitionSpoofEntrantService::pickSpoofCardDefinitions([], 5, $rand));
        $off = new TournamentCardDefinition('x', CardEffectType::FRESH_LEGS, CardBand::LOW);
        $off->setActive(false);
        self::assertSame([], CompetitionSpoofEntrantService::pickSpoofCardDefinitions([$off], 5, $rand));
    }

    public function testLimitAboveEffectCountIsCapped(): void
    {
        $two = [
            new TournamentCardDefinition('a', CardEffectType::FRESH_LEGS, CardBand::LOW),
            new TournamentCardDefinition('b', CardEffectType::SCOUT_REPORT, CardBand::HIGH),
        ];
        self::assertCount(2, CompetitionSpoofEntrantService::pickSpoofCardDefinitions($two, 5, static fn (int $a, int $b) => $b));
    }
}
