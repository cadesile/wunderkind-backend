<?php

declare(strict_types=1);

namespace App\Tests\Service\TournamentCard;

use App\Enum\TournamentCard\CardBand;
use App\Enum\TournamentCard\CardDuration;
use App\Enum\TournamentCard\CardEffectType;
use App\Service\TournamentCard\CardMatchPlanner;
use App\Service\TournamentCard\PlayedCard;
use PHPUnit\Framework\TestCase;

final class CardMatchPlannerTest extends TestCase
{
    private static function card(string $id, CardEffectType $e, CardBand $b): PlayedCard
    {
        return new PlayedCard($id, $e, $b, CardDuration::MATCH, ['effectType' => $e->value, 'band' => $b->value]);
    }

    public function testNoCardsIsNone(): void
    {
        self::assertTrue((new CardMatchPlanner())->plan([], [])->modifiers->isNone());
    }

    public function testPlainLiftsAddUp(): void
    {
        $plan = (new CardMatchPlanner())->plan([
            self::card('a', CardEffectType::FRESH_LEGS, CardBand::LOW),
            self::card('b', CardEffectType::TEAM_TALK, CardBand::HIGH),
        ], []);
        self::assertEqualsWithDelta(0.16, $plan->modifiers->homeLift, 1e-9);
        self::assertSame(0.0, $plan->modifiers->awayLift);
    }

    public function testCounterCancelsOneCardOfItsBandOrLowerPreferringItsTarget(): void
    {
        $plan = (new CardMatchPlanner())->plan(
            [self::card('c1', CardEffectType::CALM_HEADS, CardBand::MID)],
            [
                self::card('x', CardEffectType::FRESH_LEGS, CardBand::MID),
                self::card('y', CardEffectType::TEAM_TALK, CardBand::LOW),
                self::card('z', CardEffectType::STAR_TURN, CardBand::HIGH),
            ],
        );
        self::assertSame(['y' => 'c1'], $plan->cancelled);
        self::assertEqualsWithDelta(0.08 + 0.12, $plan->modifiers->awayLift, 1e-9);
    }

    public function testCounterCannotReachAHigherBand(): void
    {
        $plan = (new CardMatchPlanner())->plan(
            [self::card('c', CardEffectType::SCOUT_REPORT, CardBand::LOW)],
            [self::card('h', CardEffectType::FRESH_LEGS, CardBand::HIGH)],
        );
        self::assertSame([], $plan->cancelled);
    }

    public function testCountersAreNeverCancelledAndCleanSheetPactTakesEveryLow(): void
    {
        $plan = (new CardMatchPlanner())->plan(
            [self::card('p', CardEffectType::CLEAN_SHEET_PACT, CardBand::LOW)],
            [
                self::card('l1', CardEffectType::FRESH_LEGS, CardBand::LOW),
                self::card('l2', CardEffectType::STAR_TURN, CardBand::LOW),
                self::card('m', CardEffectType::TEAM_TALK, CardBand::MID),
                self::card('k', CardEffectType::SCOUT_REPORT, CardBand::HIGH),
            ],
        );
        self::assertSame(['l1' => 'p', 'l2' => 'p'], $plan->cancelled);
        // The away Scout Report could reach the Pact's band, but counters are never cancelled.
        self::assertArrayNotHasKey('p', $plan->cancelled);
    }

    public function testShootoutEdgeIsTheDifferenceOfAces(): void
    {
        $plan = (new CardMatchPlanner())->plan(
            [self::card('a', CardEffectType::SPOT_KICK_ACE, CardBand::HIGH)],
            [self::card('b', CardEffectType::SPOT_KICK_ACE, CardBand::LOW)],
        );
        self::assertEqualsWithDelta(0.22 - 0.08, $plan->modifiers->shootoutHomeEdge, 1e-9);
    }

    public function testOrderOfSidesDoesNotChangeWhatIsCancelled(): void
    {
        $home = [self::card('h1', CardEffectType::TACTICAL_RESET, CardBand::HIGH), self::card('h2', CardEffectType::TACTICAL_EDGE, CardBand::MID)];
        $away = [self::card('a1', CardEffectType::TACTICAL_RESET, CardBand::MID), self::card('a2', CardEffectType::TACTICAL_EDGE, CardBand::HIGH)];
        $one = (new CardMatchPlanner())->plan($home, $away);
        $two = (new CardMatchPlanner())->plan($away, $home);
        $c1 = $one->cancelled;
        $c2 = $two->cancelled;
        ksort($c1);
        ksort($c2);
        self::assertSame($c1, $c2);
        self::assertSame(['a2' => 'h1', 'h2' => 'a1'], $c1);
    }
}
