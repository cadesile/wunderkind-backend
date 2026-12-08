<?php

declare(strict_types=1);

namespace App\Tests\Enum;

use App\Enum\Formation;
use PHPUnit\Framework\TestCase;

final class FormationTest extends TestCase
{
    public function testEveryFormationFieldsElevenWithOneKeeper(): void
    {
        foreach (Formation::cases() as $f) {
            $this->assertSame(11, array_sum($f->xi()), $f->value);
            $this->assertSame(1, $f->xi()['GK'], $f->value);
        }
    }

    public function testCatalogueListsEveryCaseWithItsShape(): void
    {
        $cat = Formation::catalogue();
        $this->assertSame(array_column(Formation::cases(), 'value'), array_column($cat, 'key'));
        $this->assertSame(['GK' => 1, 'DEF' => 4, 'MID' => 3, 'ATT' => 3], $cat[1]['xi']);
    }

    /** Same output as the app's distributeAcrossPositions. */
    public function testShapeAtMatchesTheAppDistribution(): void
    {
        $this->assertSame(['GK' => 2, 'DEF' => 6, 'MID' => 4, 'ATT' => 4], Formation::F_433->shapeAt(16));
        $this->assertSame(['GK' => 1, 'DEF' => 6, 'MID' => 6, 'ATT' => 3], Formation::F_442->shapeAt(16));
        $this->assertSame(['GK' => 2, 'DEF' => 9, 'MID' => 7, 'ATT' => 2], Formation::F_541->shapeAt(20));
    }
}
