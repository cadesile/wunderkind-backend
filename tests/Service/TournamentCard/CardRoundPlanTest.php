<?php

declare(strict_types=1);

namespace App\Tests\Service\TournamentCard;

use App\Service\TournamentCard\CardRoundPlan;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class CardRoundPlanTest extends TestCase
{
    public function testAChosenPlanIsKept(): void
    {
        $plan = CardRoundPlan::assign(['a' => 'fresh_legs', 'b' => 'fresh_legs', 'c' => 'fee_back'], ['a' => 3, 'b' => 2, 'c' => 1], 1, 3);
        self::assertSame(['a' => 3, 'b' => 2, 'c' => 1], $plan);
    }

    /** @return iterable<string, array{array<string, string>, array<mixed>, int, string}> */
    public static function refusals(): iterable
    {
        yield 'two cards in a one-card round' => [['a' => 'fresh_legs', 'b' => 'team_talk'], ['a' => 1, 'b' => 1], 1, 'too_many_cards'];
        yield 'same kind twice in one round'  => [['a' => 'fresh_legs', 'b' => 'fresh_legs'], ['a' => 1, 'b' => 1], 2, 'duplicate_card_effect'];
        yield 'a round past the final'        => [['a' => 'fresh_legs'], ['a' => 4], 1, 'card_wrong_round'];
        yield 'round zero'                    => [['a' => 'fresh_legs'], ['a' => 0], 1, 'card_wrong_round'];
        yield 'a card with no round'          => [['a' => 'fresh_legs', 'b' => 'team_talk'], ['a' => 1], 1, 'card_wrong_round'];
        yield 'fee back after round one'      => [['a' => 'fee_back'], ['a' => 2], 1, 'card_wrong_round'];
        yield 'spread runs out of rounds'     => [['a' => 'fresh_legs', 'b' => 'team_talk', 'c' => 'star_turn', 'd' => 'calm_heads'], [], 1, 'too_many_cards'];
        yield 'spread cannot place two fee backs' => [['a' => 'fee_back', 'b' => 'fee_back'], [], 1, 'too_many_cards'];
    }

    #[DataProvider('refusals')]
    public function testRefusals(array $effects, array $chosen, int $perRound, string $error): void
    {
        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage($error);
        CardRoundPlan::assign($effects, $chosen, $perRound, 3);
    }

    public function testAnOlderAppsCardsAreSpreadFromRoundOneWithFeeBackFirst(): void
    {
        $plan = CardRoundPlan::assign(['a' => 'fresh_legs', 'b' => 'team_talk', 'c' => 'fee_back'], [], 1, 3);
        self::assertEquals(['c' => 1, 'a' => 2, 'b' => 3], $plan);
    }
}
