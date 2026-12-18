<?php

declare(strict_types=1);

namespace App\Service\MatchEngine;

use App\Service\Appearance\SeededRng;

/**
 * Team match stats for the match report (v2, 2026-12-18): possession, shots, shots on target,
 * corners, fouls, yellow and red cards.
 *
 * Built AFTER the result, from the result, so the numbers can never disagree with it: every
 * goal is a shot on target, on target never exceeds shots, bookings are counted from the
 * real events. Possession and shot volume follow each side's share of dominance, the same
 * ratio that drove its expected goals.
 *
 * Draws from its own RNG stream (`{matchId}:stats`), never the engine's, so adding stats did
 * not move a single goal, booking or rating in any result.
 */
final class MatchStatsBuilder
{
    /**
     * @param list<array{type:string,team?:string}> $eventLog
     * @return array{home: array<string,int>, away: array<string,int>}
     */
    public static function build(
        string $matchId,
        float $homeRatio,
        int $homeGoals,
        int $awayGoals,
        array $eventLog,
        bool $wentToExtraTime,
    ): array {
        $rng      = new SeededRng(SeededRng::hashId($matchId . ':stats'));
        $length   = $wentToExtraTime ? 120 / 90 : 1.0;
        $homeRatio = max(0.05, min(0.95, $homeRatio));

        $possessionHome = (int) round(50 + ($homeRatio - 0.5) * 60 + ($rng->next() - 0.5) * 8);
        $possessionHome = max(28, min(72, $possessionHome));

        $sides = [];
        foreach (['home' => [$homeRatio, $homeGoals], 'away' => [1 - $homeRatio, $awayGoals]] as $side => [$ratio, $goals]) {
            $shots    = (int) round((4 + 16 * $ratio + ($rng->next() - 0.5) * 4) * $length);
            $shots    = max($goals + (int) floor($rng->next() * 3), $shots);
            $misses   = $shots - $goals;
            $onTarget = $goals + (int) round($misses * (0.25 + 0.2 * $rng->next()));
            $corners  = (int) round(($shots * 0.35 + ($rng->next() - 0.5) * 3) * 1.0);
            $fouls    = (int) round((10 + ($rng->next() - 0.5) * 8 - ($ratio - 0.5) * 6) * $length);

            $yellow = 0;
            $red    = 0;
            foreach ($eventLog as $e) {
                if (($e['team'] ?? null) !== $side) {
                    continue;
                }
                if ($e['type'] === 'yellow_card') {
                    $yellow++;
                } elseif ($e['type'] === 'red_card') {
                    $red++;
                }
            }

            $sides[$side] = [
                'possession'    => $side === 'home' ? $possessionHome : 100 - $possessionHome,
                'shots'         => $shots,
                'shotsOnTarget' => min($shots, $onTarget),
                'corners'       => max(0, $corners),
                'fouls'         => max($yellow + $red, $fouls),
                'yellowCards'   => $yellow,
                'redCards'      => $red,
            ];
        }

        return $sides;
    }
}
