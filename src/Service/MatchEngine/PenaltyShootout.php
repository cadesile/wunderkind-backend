<?php

declare(strict_types=1);

namespace App\Service\MatchEngine;

use App\Service\Appearance\SeededRng;

/**
 * A kick-by-kick penalty shoot-out (match report v2, 2026-12-18).
 *
 * Replaces the coin flip and the made-up 5-x score. Five kicks each, taken alternately, ending
 * early once one side cannot catch up; then sudden death, a kick each, until a round is won.
 * The score is counted from the kicks, so it is always a real shoot-out score.
 *
 * Takers are the side's outfield players (no one sent off), best first: ability weighted by the
 * `pressure` personality trait, the same trait the rating noise reads. Sudden death cycles
 * round the list. Each kick's chance starts at 75%, moves with the taker against the opposing
 * goalkeeper, and is clamped to 55-92%.
 *
 * The Spot Kick Ace card edge (CardModifiers::shootoutHomeEdge, -0.45..0.45, home positive) is
 * split across both sides' kicks: half added to every home kick, half taken off every away
 * kick. A no-cards replay passes 0.0 and draws the same numbers, so the card verdict compares
 * like with like.
 */
final class PenaltyShootout
{
    private const BASE_CHANCE = 0.75;
    private const MIN_CHANCE  = 0.55;
    private const MAX_CHANCE  = 0.92;
    /** Sudden death is real, but a broken input must never loop forever. */
    private const MAX_ROUNDS = 30;

    /**
     * @param list<array<string, mixed>> $homePlayers snapshot players
     * @param list<array<string, mixed>> $awayPlayers
     * @param list<string> $sentOff player ids sent off in the match (either side)
     * @return array{firstSide:string, kicks:list<array{round:int,side:string,taker:?string,position:?string,scored:bool,outcome:string}>, home:int, away:int, winner:string, edge:float}
     */
    public static function take(SeededRng $rng, array $homePlayers, array $awayPlayers, array $sentOff, float $homeEdge): array
    {
        $takers = [
            'home' => self::takers($homePlayers, $sentOff),
            'away' => self::takers($awayPlayers, $sentOff),
        ];
        $keeper = [
            'home' => self::keeperAbility($homePlayers),
            'away' => self::keeperAbility($awayPlayers),
        ];
        $order = ['home', 'away'];

        $score = ['home' => 0, 'away' => 0];
        $taken = ['home' => 0, 'away' => 0];
        $kicks = [];

        for ($round = 1; $round <= self::MAX_ROUNDS; $round++) {
            foreach ($order as $side) {
                $other = $side === 'home' ? 'away' : 'home';
                $list  = $takers[$side];
                $taker = $list === [] ? null : $list[$taken[$side] % count($list)];

                $chance = self::BASE_CHANCE;
                if ($taker !== null) {
                    $chance += ((float) $taker['ability'] - $keeper[$other]) / 200;
                }
                $chance += $side === 'home' ? $homeEdge / 2 : -$homeEdge / 2;
                $chance  = max(self::MIN_CHANCE, min(self::MAX_CHANCE, $chance));

                $scored = $rng->chance($chance);
                // A miss is saved or off target; the split is narrative only.
                $outcome = $scored ? 'scored' : ($rng->chance(0.6) ? 'saved' : 'missed');

                $taken[$side]++;
                if ($scored) {
                    $score[$side]++;
                }
                $kicks[] = [
                    'round'    => $round,
                    'side'     => $side,
                    'taker'    => $taker['name'] ?? null,
                    'position' => $taker['position'] ?? null,
                    'scored'   => $scored,
                    'outcome'  => $outcome,
                ];

                if ($round <= 5 && self::decidedEarly($score, $taken)) {
                    break 2;
                }
            }
            if ($round >= 5 && $score['home'] !== $score['away']) {
                break;
            }
        }

        // MAX_ROUNDS reached level (practically impossible): settle it on a weighted coin.
        if ($score['home'] === $score['away']) {
            $score[$rng->chance(0.5 + $homeEdge) ? 'home' : 'away']++;
        }

        return [
            'firstSide' => $order[0],
            'kicks'     => $kicks,
            'home'      => $score['home'],
            'away'      => $score['away'],
            'winner'    => $score['home'] > $score['away'] ? 'home' : 'away',
            'edge'      => $homeEdge,
        ];
    }

    /** In the first five kicks each: can the side behind still draw level with what it has left? */
    private static function decidedEarly(array $score, array $taken): bool
    {
        $homeLeft = 5 - $taken['home'];
        $awayLeft = 5 - $taken['away'];

        return $score['home'] + $homeLeft < $score['away'] || $score['away'] + $awayLeft < $score['home'];
    }

    /**
     * @param list<array<string, mixed>> $players
     * @param list<string> $sentOff
     * @return list<array{name:?string,position:?string,ability:float}>
     */
    private static function takers(array $players, array $sentOff): array
    {
        $out = [];
        foreach ($players as $p) {
            if (!is_array($p) || ($p['position'] ?? null) === 'GK') {
                continue;
            }
            if (is_string($p['id'] ?? null) && in_array($p['id'], $sentOff, true)) {
                continue;
            }
            $ability  = is_numeric($p['currentAbility'] ?? null) ? (float) $p['currentAbility'] : 50.0;
            $persona  = is_array($p['personality'] ?? null) ? $p['personality'] : [];
            $pressure = is_numeric($persona['pressure'] ?? null) ? (float) $persona['pressure'] : 10.0;
            $out[] = [
                'name'     => is_string($p['name'] ?? null) ? $p['name'] : null,
                'position' => is_string($p['position'] ?? null) ? $p['position'] : null,
                'ability'  => $ability * (0.8 + 0.2 * max(1.0, min(20.0, $pressure)) / 20),
                'sort'     => $ability * (0.8 + 0.2 * max(1.0, min(20.0, $pressure)) / 20),
            ];
        }
        usort($out, static fn (array $a, array $b) => $b['sort'] <=> $a['sort']);

        return array_map(static fn (array $t) => ['name' => $t['name'], 'position' => $t['position'], 'ability' => $t['ability']], $out);
    }

    /** @param list<array<string, mixed>> $players */
    private static function keeperAbility(array $players): float
    {
        foreach ($players as $p) {
            if (is_array($p) && ($p['position'] ?? null) === 'GK' && is_numeric($p['currentAbility'] ?? null)) {
                return (float) $p['currentAbility'];
            }
        }

        return 50.0;
    }
}
