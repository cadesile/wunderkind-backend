<?php

declare(strict_types=1);

namespace App\Tests\Service\MatchEngine;

use App\Service\Appearance\SeededRng;
use App\Service\MatchEngine\PenaltyShootout;
use PHPUnit\Framework\TestCase;

class PenaltyShootoutTest extends TestCase
{
    private function squad(string $p, float $ability): array
    {
        $out = [['id' => "$p-gk", 'name' => "$p Keeper", 'position' => 'GK', 'currentAbility' => $ability]];
        for ($i = 1; $i <= 10; $i++) {
            $out[] = ['id' => "$p-$i", 'name' => "$p Taker $i", 'position' => 'MID', 'currentAbility' => $ability + $i];
        }

        return $out;
    }

    public function testEveryShootoutIsDecidedAndCountedFromItsKicks(): void
    {
        for ($seed = 1; $seed <= 400; $seed++) {
            $s = PenaltyShootout::take(new SeededRng($seed), $this->squad('H', 50), $this->squad('A', 50), [], 0.0);
            $this->assertNotSame($s['home'], $s['away']);
            $this->assertSame($s['home'], count(array_filter($s['kicks'], static fn ($k) => $k['side'] === 'home' && $k['scored'])));
            $this->assertSame($s['away'], count(array_filter($s['kicks'], static fn ($k) => $k['side'] === 'away' && $k['scored'])));
            $taken = ['home' => 0, 'away' => 0];
            foreach ($s['kicks'] as $k) {
                $taken[$k['side']]++;
            }
            $this->assertLessThanOrEqual(1, abs($taken['home'] - $taken['away']));
            if ($taken['home'] > 5) {
                $this->assertSame($taken['home'], $taken['away'], 'Sudden death is a kick each.');
                $this->assertSame(1, abs($s['home'] - $s['away']), 'Sudden death is won by one.');
            }
            $this->assertNotContains('H Keeper', array_column($s['kicks'], 'taker'), 'Keepers do not take kicks here.');
        }
    }

    public function testBestTakersGoFirstAndSentOffPlayersDoNotTakeOne(): void
    {
        $s = PenaltyShootout::take(new SeededRng(7), $this->squad('H', 50), $this->squad('A', 50), ['H-10'], 0.0);
        $homeTakers = array_values(array_column(array_filter($s['kicks'], static fn ($k) => $k['side'] === 'home'), 'taker'));
        $this->assertSame('H Taker 9', $homeTakers[0], 'H-10 is the best taker but was sent off.');
        $this->assertNotContains('H Taker 10', $homeTakers);
    }

    public function testSameSeedSameShootout(): void
    {
        $a = PenaltyShootout::take(new SeededRng(99), $this->squad('H', 50), $this->squad('A', 60), [], 0.1);
        $b = PenaltyShootout::take(new SeededRng(99), $this->squad('H', 50), $this->squad('A', 60), [], 0.1);
        $this->assertSame($a, $b);
    }
}
