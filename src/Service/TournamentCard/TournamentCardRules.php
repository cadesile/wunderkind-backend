<?php

declare(strict_types=1);

namespace App\Service\TournamentCard;

use App\Enum\TournamentCard\CardBand;
use App\Enum\TournamentCard\CardEffectType;

/**
 * How strong each card is, per band. One place, so tuning is one diff.
 *
 * Every engine effect moves a THRESHOLD (a dominance multiplier, a booking chance, the
 * shoot-out coin) and never adds an RNG draw, so a tie replayed with the same seed and no
 * cards is a fair "what if" for the post-match verdict.
 */
final class TournamentCardRules
{
    /** Dominance lift for the plain boosts (fresh legs, team talk, togetherness, tactical edge, star turn). */
    public const LIFT = ['low' => 0.04, 'mid' => 0.08, 'high' => 0.12];

    /** Giant Killer: lift only when the side starts the tie the weaker of the two. */
    public const UNDERDOG_LIFT = ['low' => 0.06, 'mid' => 0.12, 'high' => 0.18];

    /** Clean Hands: booking chances are cut by this share. */
    public const BOOKING_CUT = ['low' => 0.2, 'mid' => 0.35, 'high' => 0.5];

    /** Spot Kick Ace: added to the side's 50% shoot-out chance. */
    public const SHOOTOUT_EDGE = ['low' => 0.08, 'mid' => 0.15, 'high' => 0.22];

    /** Prize Boost: extra share of the round prize (or victor prize) when the side wins the tie. */
    public const PRIZE_BOOST = ['low' => 0.25, 'mid' => 0.5, 'high' => 1.0];

    /** Fee Back: share of the entry fee repaid when the side goes out in the first round. */
    public const FEE_BACK = ['low' => 0.5, 'mid' => 0.75, 'high' => 1.0];

    /** Effects that are a plain dominance lift. */
    public const PLAIN_LIFTS = [
        CardEffectType::FRESH_LEGS,
        CardEffectType::TEAM_TALK,
        CardEffectType::TOGETHERNESS,
        CardEffectType::TACTICAL_EDGE,
        CardEffectType::STAR_TURN,
    ];

    /**
     * The opposing cards a targeted counter goes for first, before any other card it can reach.
     *
     * @return list<CardEffectType>
     */
    public static function counterPrefers(CardEffectType $counter): array
    {
        return match ($counter) {
            CardEffectType::CALM_HEADS     => [CardEffectType::TEAM_TALK, CardEffectType::TOGETHERNESS],
            CardEffectType::TACTICAL_RESET => [CardEffectType::TACTICAL_EDGE, CardEffectType::GIANT_KILLER],
            default                        => [],
        };
    }

    public static function value(array $table, CardBand $band): float
    {
        return (float) $table[$band->value];
    }
}
