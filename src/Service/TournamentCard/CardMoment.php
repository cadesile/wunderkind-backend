<?php

declare(strict_types=1);

namespace App\Service\TournamentCard;

use App\Enum\TournamentCard\CardEffectType;
use App\Enum\TournamentCard\CardFamily;
use App\Enum\TournamentCard\CardVerdict;
use App\Service\MatchEngine\MatchEngineResult;

/**
 * When a played tournament card shows up in the match UI (Courtney, 2026-12-18): cards do not
 * change the commentary, instead each card appears on the live screen at the moment it takes
 * effect, and again in the report.
 *
 * The engine applies a card as a whole-match threshold, so a moment is presentation, picked to
 * read naturally from the card's effect and the real match:
 *
 * | Card                                   | Moment                                         |
 * | -------------------------------------- | ---------------------------------------------- |
 * | Counter cards, and any card cancelled  | Kick-off (the counter is revealed and cancels) |
 * | Tactical Edge, Togetherness, Giant     | Kick-off                                       |
 * | Killer, Clean Hands                    |                                                |
 * | Team Talk                              | Second-half kick-off (46')                     |
 * | Fresh Legs                             | 65'                                            |
 * | Star Turn                              | The side's first goal, else 70'                |
 * | Spot Kick Ace                          | Start of the shoot-out; none if there was none |
 * | Prize Boost, Fee Back                  | Full time, only when it paid out               |
 *
 * A card with no moment (`null`) still shows in the report with its verdict.
 *
 * @phpstan-type Moment array{period:string, minute:int, kind:string}
 */
final class CardMoment
{
    /** @return array{period:string, minute:int, kind:string}|null */
    public static function for(PlayedCard $card, string $side, CardVerdict $verdict, MatchEngineResult $actual): ?array
    {
        if ($verdict === CardVerdict::CANCELLED) {
            return self::at('kickoff', 0, 'cancelled');
        }
        if ($card->effect->family() === CardFamily::COUNTER) {
            return self::at('kickoff', 0, 'counter');
        }

        return match ($card->effect) {
            CardEffectType::TACTICAL_EDGE,
            CardEffectType::TOGETHERNESS,
            CardEffectType::GIANT_KILLER,
            CardEffectType::CLEAN_HANDS   => self::at('kickoff', 0, 'boost'),
            CardEffectType::TEAM_TALK     => self::at('second_half', 46, 'boost'),
            CardEffectType::FRESH_LEGS    => self::at('second_half', 65, 'boost'),
            CardEffectType::STAR_TURN     => self::firstGoal($side, $actual) ?? self::at('second_half', 70, 'boost'),
            CardEffectType::SPOT_KICK_ACE => $actual->wentToPenalties ? self::at('penalties', 0, 'shootout') : null,
            CardEffectType::PRIZE_BOOST,
            CardEffectType::FEE_BACK      => $verdict === CardVerdict::HELPED ? self::at('full_time', 0, 'money') : null,
            default                       => self::at('kickoff', 0, 'boost'),
        };
    }

    /** @return array{period:string, minute:int, kind:string}|null */
    private static function firstGoal(string $side, MatchEngineResult $actual): ?array
    {
        foreach ($actual->report['events'] ?? [] as $e) {
            if (($e['type'] ?? null) === 'goal' && ($e['side'] ?? null) === $side) {
                return self::at((string) $e['period'], (int) $e['minute'] + (int) ($e['addedTime'] ?? 0), 'goal');
            }
        }

        return null;
    }

    /** @return array{period:string, minute:int, kind:string} */
    private static function at(string $period, int $minute, string $kind): array
    {
        return ['period' => $period, 'minute' => $minute, 'kind' => $kind];
    }
}
