<?php

namespace App\Tests\Service\WorldPack;

use App\Enum\CompanySize;
use App\Service\WorldPack\WorldPackCompanyGenerationService;
use PHPUnit\Framework\TestCase;

final class WorldPackCompanyGenerationServiceTest extends TestCase
{
    public function testSizesReturnsExactlyTheCountInTheMix(): void
    {
        $sizes = WorldPackCompanyGenerationService::sizes(100);
        self::assertCount(100, $sizes);

        $counts = array_count_values(array_map(static fn (CompanySize $s): string => $s->value, $sizes));
        self::assertSame(45, $counts['small']);
        self::assertSame(35, $counts['medium']);
        self::assertSame(20, $counts['large']);
    }

    public function testSizesHandlesRemaindersAndZero(): void
    {
        self::assertCount(7, WorldPackCompanyGenerationService::sizes(7));
        self::assertSame([], WorldPackCompanyGenerationService::sizes(0));
    }
}
