<?php

declare(strict_types=1);

namespace App\Tests\Entity;

use App\Entity\StarterConfig;
use PHPUnit\Framework\TestCase;

/**
 * The soft fan base ceiling (Courtney, 2026-12-01): a 20k-30k headcount band per tier.
 */
final class StarterConfigFanBaseCeilingTest extends TestCase
{
    public function testDefaultsAre20kTo30kAtEveryTier(): void
    {
        $ceiling = StarterConfig::defaults()->getFanBaseCeiling();

        self::assertSame(['1', '2', '3', '4', '5', '6', '7', '8'], array_map('strval', array_keys($ceiling)));
        foreach ($ceiling as $band) {
            self::assertSame(['min' => 20000, 'max' => 30000], $band);
        }
    }

    public function testSetterRoundTrips(): void
    {
        $config = StarterConfig::defaults();
        $config->setFanBaseCeiling(['5' => ['min' => 40000, 'max' => 50000]]);

        self::assertSame(['5' => ['min' => 40000, 'max' => 50000]], $config->getFanBaseCeiling());
    }
}
