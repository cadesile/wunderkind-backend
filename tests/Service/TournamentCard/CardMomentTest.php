<?php

declare(strict_types=1);

namespace App\Tests\Service\TournamentCard;

use App\Enum\TournamentCard\CardBand;
use App\Enum\TournamentCard\CardDuration;
use App\Enum\TournamentCard\CardEffectType;
use App\Enum\TournamentCard\CardVerdict;
use App\Service\MatchEngine\MatchEngineResult;
use App\Service\TournamentCard\CardMoment;
use App\Service\TournamentCard\PlayedCard;
use PHPUnit\Framework\TestCase;

class CardMomentTest extends TestCase
{
    private function card(CardEffectType $effect): PlayedCard
    {
        return new PlayedCard('card-1', $effect, CardBand::MID, CardDuration::MATCH, []);
    }

    private function tie(bool $pens = false, array $events = []): MatchEngineResult
    {
        return new MatchEngineResult(1, 1, [], null, [], [], $pens, $pens, $pens ? 4 : null, $pens ? 3 : null, null, ['events' => $events]);
    }

    public function testCancelledAndCounterCardsShowAtKickOff(): void
    {
        $this->assertSame(['period' => 'kickoff', 'minute' => 0, 'kind' => 'cancelled'], CardMoment::for($this->card(CardEffectType::TEAM_TALK), 'home', CardVerdict::CANCELLED, $this->tie()));
        $this->assertSame('counter', CardMoment::for($this->card(CardEffectType::CALM_HEADS), 'home', CardVerdict::HELPED, $this->tie())['kind']);
    }

    public function testStarTurnShowsAtTheSidesFirstGoal(): void
    {
        $events = [
            ['type' => 'goal', 'side' => 'away', 'period' => 'first_half', 'minute' => 10, 'addedTime' => 0],
            ['type' => 'goal', 'side' => 'home', 'period' => 'second_half', 'minute' => 90, 'addedTime' => 3],
        ];
        $this->assertSame(['period' => 'second_half', 'minute' => 93, 'kind' => 'goal'], CardMoment::for($this->card(CardEffectType::STAR_TURN), 'home', CardVerdict::HELPED, $this->tie(false, $events)));
        $this->assertSame(70, CardMoment::for($this->card(CardEffectType::STAR_TURN), 'home', CardVerdict::NO_DIFFERENCE, $this->tie())['minute']);
    }

    public function testSpotKickAceOnlyHasAMomentInAShootout(): void
    {
        $this->assertNull(CardMoment::for($this->card(CardEffectType::SPOT_KICK_ACE), 'home', CardVerdict::NOT_NEEDED, $this->tie()));
        $this->assertSame('penalties', CardMoment::for($this->card(CardEffectType::SPOT_KICK_ACE), 'home', CardVerdict::DECISIVE, $this->tie(true))['period']);
    }

    public function testMoneyCardsShowAtFullTimeOnlyWhenTheyPaid(): void
    {
        $this->assertNull(CardMoment::for($this->card(CardEffectType::PRIZE_BOOST), 'home', CardVerdict::NOT_NEEDED, $this->tie()));
        $this->assertSame('full_time', CardMoment::for($this->card(CardEffectType::FEE_BACK), 'home', CardVerdict::HELPED, $this->tie())['period']);
    }
}
