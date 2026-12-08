<?php

namespace App\Enum;

/**
 * THE formation list (Courtney, 2026-12-08: "Formations should be entirely centralised around
 * the options the backend returns. And the backend itself should centralise where formations
 * are defined and used").
 *
 * Every formation the game knows, with the XI it fields, lives here and nowhere else:
 *   - managers' preferred formations are drawn from it (StaffGenerationService);
 *   - NPC squads are shaped to their manager's formation (WorldPackClubGenerationService);
 *   - the app gets the list and shapes in GET /api/game-config (`formations`,
 *     `defaultFormation`) and keeps no list of its own.
 * Adding a formation here adds it everywhere.
 */
enum Formation: string
{
    case F_442  = '4-4-2';
    case F_433  = '4-3-3';
    case F_4231 = '4-2-3-1';
    case F_352  = '3-5-2';
    case F_532  = '5-3-2';
    case F_451  = '4-5-1';
    case F_541  = '5-4-1';

    /** What a club plays when nothing else says. */
    public const DEFAULT = self::F_442;

    /**
     * The XI by position row.
     *
     * @return array{GK: int, DEF: int, MID: int, ATT: int}
     */
    public function xi(): array
    {
        return match ($this) {
            self::F_442  => ['GK' => 1, 'DEF' => 4, 'MID' => 4, 'ATT' => 2],
            self::F_433  => ['GK' => 1, 'DEF' => 4, 'MID' => 3, 'ATT' => 3],
            self::F_4231 => ['GK' => 1, 'DEF' => 4, 'MID' => 5, 'ATT' => 1],
            self::F_352  => ['GK' => 1, 'DEF' => 3, 'MID' => 5, 'ATT' => 2],
            self::F_532  => ['GK' => 1, 'DEF' => 5, 'MID' => 3, 'ATT' => 2],
            self::F_451  => ['GK' => 1, 'DEF' => 4, 'MID' => 5, 'ATT' => 1],
            self::F_541  => ['GK' => 1, 'DEF' => 5, 'MID' => 4, 'ATT' => 1],
        };
    }

    public static function random(): self
    {
        $cases = self::cases();
        return $cases[random_int(0, count($cases) - 1)];
    }

    /**
     * The list as the app receives it, in display order.
     *
     * @return list<array{key: string, xi: array{GK: int, DEF: int, MID: int, ATT: int}}>
     */
    public static function catalogue(): array
    {
        return array_map(fn (self $f) => ['key' => $f->value, 'xi' => $f->xi()], self::cases());
    }

    /**
     * A formation's squad shape at `$total` players: the XI, then the surplus split in
     * proportion to it (largest remainder), at most two keepers with any spare going to the
     * widest outfield row. The app's `distributeAcrossPositions` is the same function.
     *
     * @return array{GK: int, DEF: int, MID: int, ATT: int}
     */
    public function shapeAt(int $total): array
    {
        $xi      = $this->xi();
        $pos     = ['GK', 'DEF', 'MID', 'ATT'];
        $xiTotal = array_sum($xi);
        $out     = $xi;
        $surplus = max(0, $total - $xiTotal);
        $exact   = [];
        $given   = 0;
        foreach ($pos as $p) {
            $exact[$p] = $surplus * $xi[$p] / $xiTotal;
            $out[$p]  += (int) floor($exact[$p]);
            $given    += (int) floor($exact[$p]);
        }
        $order = $pos;
        usort($order, fn ($a, $b) => ($exact[$b] - floor($exact[$b])) <=> ($exact[$a] - floor($exact[$a])));
        for ($i = 0, $left = $surplus - $given; $left > 0; $i++, $left--) {
            $out[$order[$i % 4]]++;
        }
        if ($out['GK'] > 2) {
            $spare  = $out['GK'] - 2;
            $out['GK'] = 2;
            $widest = 'DEF';
            foreach (['DEF', 'MID', 'ATT'] as $p) {
                if ($xi[$p] > $xi[$widest]) {
                    $widest = $p;
                }
            }
            $out[$widest] += $spare;
        }
        return $out;
    }
}
