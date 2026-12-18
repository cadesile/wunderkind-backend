<?php

declare(strict_types=1);

namespace App\Service\MatchEngine;

/**
 * Builds the public match report (v2, 2026-12-18) that GET /api/matches/{id} serves beside the
 * score: structured events, team stats, the shoot-out kick by kick and the star player.
 *
 * Until v2 a cup result's goals and bookings only reached the app inside commentary text, and
 * the event log itself is admin-only (CompetitionResultAudit). The report carries names, never
 * player ids, the same as the public lineups (CompetitionRegistrationService::formatLineupForClient).
 *
 * Periods: `first_half` (1-45'), `second_half` (46' on, stoppage time as 90+N) and
 * `extra_time` (91-120', 120+N). The engine tags extra-time events itself, because a
 * regulation stoppage-time goal and an extra-time goal can share a raw minute.
 *
 * Big moments are tagged on goals so the app and the commentary can call them out:
 * `opener`, `equaliser`, `go_ahead`, `late_winner` (the deciding goal at 85' or later, or in
 * extra time) and `comeback` (a winner by a side that was behind earlier).
 */
final class MatchReportBuilder
{
    public const VERSION = 2;

    /**
     * @param list<array<string, mixed>> $eventLog engine events, already in match order
     * @param list<array<string, mixed>> $homeLineup
     * @param list<array<string, mixed>> $awayLineup
     * @param array{home: array<string,int>, away: array<string,int>} $stats
     * @param array<string, mixed>|null $shootout PenaltyShootout::take() output
     * @return array<string, mixed>
     */
    public static function build(
        array $eventLog,
        array $homeLineup,
        array $awayLineup,
        array $stats,
        ?array $shootout,
        bool $wentToExtraTime,
    ): array {
        $names = ['home' => self::nameMap($homeLineup), 'away' => self::nameMap($awayLineup)];
        $events = self::events($eventLog, $names);

        return [
            'version'    => self::VERSION,
            'extraTime'  => $wentToExtraTime,
            'events'     => $events,
            'stats'      => $stats,
            'shootout'   => $shootout === null ? null : [
                'firstSide' => $shootout['firstSide'],
                'home'      => $shootout['home'],
                'away'      => $shootout['away'],
                'winner'    => $shootout['winner'],
                'kicks'     => $shootout['kicks'],
            ],
            'starPlayer' => self::starPlayer($homeLineup, $awayLineup, $events, $shootout),
        ];
    }

    /** Sort key that keeps regulation stoppage time (91'-95') ahead of extra time. */
    public static function orderKey(array $event): int
    {
        $rank = ($event['period'] ?? null) === 'extra_time' ? 1 : 0;

        return $rank * 1000 + (int) $event['minute'];
    }

    /**
     * @param list<array<string, mixed>> $eventLog
     * @param array{home: array<string, array{name:?string,position:?string}>, away: array<string, array{name:?string,position:?string}>} $names
     * @return list<array<string, mixed>>
     */
    private static function events(array $eventLog, array $names): array
    {
        $score = ['home' => 0, 'away' => 0];
        $wasBehind = ['home' => false, 'away' => false];
        $out = [];
        $goalIndexes = [];

        foreach ($eventLog as $e) {
            $side = ($e['team'] ?? 'home') === 'away' ? 'away' : 'home';
            $other = $side === 'home' ? 'away' : 'home';
            [$period, $minute, $added] = self::clock($e);

            if ($e['type'] === 'goal') {
                $before = $score;
                $score[$side]++;
                $tag = match (true) {
                    $before['home'] + $before['away'] === 0 => 'opener',
                    $score[$side] === $score[$other] => 'equaliser',
                    $before[$side] === $before[$other] => 'go_ahead',
                    default => null,
                };
                foreach (['home', 'away'] as $s) {
                    $o = $s === 'home' ? 'away' : 'home';
                    if ($score[$s] < $score[$o]) {
                        $wasBehind[$s] = true;
                    }
                }
                $player = $names[$side][$e['scorer'] ?? ''] ?? null;
                $assist = $names[$side][$e['assist'] ?? ''] ?? null;
                $goalIndexes[] = count($out);
                $out[] = [
                    'type'      => 'goal',
                    'side'      => $side,
                    'period'    => $period,
                    'minute'    => $minute,
                    'addedTime' => $added,
                    'player'    => $player['name'] ?? null,
                    'position'  => $player['position'] ?? null,
                    'assist'    => $assist['name'] ?? null,
                    'score'     => $score,
                    'moment'    => $tag,
                ];
            } elseif ($e['type'] === 'yellow_card' || $e['type'] === 'red_card') {
                $player = $names[$side][$e['player'] ?? ''] ?? null;
                $out[] = [
                    'type'      => $e['type'],
                    'side'      => $side,
                    'period'    => $period,
                    'minute'    => $minute,
                    'addedTime' => $added,
                    'player'    => $player['name'] ?? null,
                    'position'  => $player['position'] ?? null,
                ];
            }
        }

        // The goal that decided it: the winner's goal that put them ahead for good.
        if ($score['home'] !== $score['away'] && $goalIndexes !== []) {
            $winner = $score['home'] > $score['away'] ? 'home' : 'away';
            $loserFinal = $score[$winner === 'home' ? 'away' : 'home'];
            foreach ($goalIndexes as $i) {
                $g = $out[$i];
                if ($g['side'] === $winner && $g['score'][$winner] === $loserFinal + 1) {
                    $late = $g['period'] === 'extra_time' || $g['minute'] >= 85;
                    if ($wasBehind[$winner]) {
                        $out[$i]['moment'] = 'comeback';
                    } elseif ($late) {
                        $out[$i]['moment'] = 'late_winner';
                    }
                    $out[$i]['decisive'] = true;
                    break;
                }
            }
        }

        return $out;
    }

    /** @return array{0:string,1:int,2:int} period, minute shown, added time */
    private static function clock(array $e): array
    {
        $m = (int) $e['minute'];
        if (($e['period'] ?? null) === 'extra_time') {
            return $m > 120 ? ['extra_time', 120, $m - 120] : ['extra_time', $m, 0];
        }
        if ($m <= 45) {
            return ['first_half', $m, 0];
        }

        return $m > 90 ? ['second_half', 90, $m - 90] : ['second_half', $m, 0];
    }

    /**
     * Highest rating; a tie goes to the winning side, then to goals scored.
     *
     * @param list<array<string, mixed>> $events
     * @return array{side:string,name:?string,position:?string,rating:float,goals:int,assists:int}|null
     */
    private static function starPlayer(array $homeLineup, array $awayLineup, array $events, ?array $shootout): ?array
    {
        $homeGoals = count(array_filter($events, static fn ($e) => $e['type'] === 'goal' && $e['side'] === 'home'));
        $awayGoals = count(array_filter($events, static fn ($e) => $e['type'] === 'goal' && $e['side'] === 'away'));
        $winner = $homeGoals === $awayGoals ? ($shootout['winner'] ?? null) : ($homeGoals > $awayGoals ? 'home' : 'away');

        $best = null;
        foreach (['home' => $homeLineup, 'away' => $awayLineup] as $side => $lineup) {
            foreach ($lineup as $p) {
                $cand = [
                    'side'     => $side,
                    'name'     => $p['name'] ?? null,
                    'position' => $p['position'] ?? null,
                    'rating'   => (float) ($p['rating'] ?? 0),
                    'goals'    => (int) ($p['goals'] ?? 0),
                    'assists'  => (int) ($p['assists'] ?? 0),
                ];
                if ($best === null || self::beats($cand, $best, $winner)) {
                    $best = $cand;
                }
            }
        }

        return $best;
    }

    private static function beats(array $a, array $b, ?string $winner): bool
    {
        if ($a['rating'] !== $b['rating']) {
            return $a['rating'] > $b['rating'];
        }
        $aw = $a['side'] === $winner ? 1 : 0;
        $bw = $b['side'] === $winner ? 1 : 0;
        if ($aw !== $bw) {
            return $aw > $bw;
        }

        return $a['goals'] > $b['goals'];
    }

    /** @return array<string, array{name:?string,position:?string}> */
    private static function nameMap(array $lineup): array
    {
        $map = [];
        foreach ($lineup as $p) {
            if (is_string($p['id'] ?? null)) {
                $map[$p['id']] = ['name' => $p['name'] ?? null, 'position' => $p['position'] ?? null];
            }
        }

        return $map;
    }
}
