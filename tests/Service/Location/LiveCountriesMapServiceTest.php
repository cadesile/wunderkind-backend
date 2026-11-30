<?php

declare(strict_types=1);

namespace App\Tests\Service\Location;

use App\Entity\Location\CountryProfile;
use App\Repository\Location\CountryProfileRepository;
use App\Service\Location\LiveCountriesMapService;
use PHPUnit\Framework\TestCase;

/**
 * The homepage map's LIVE countries: flag code, name and the cells to light up, read from the
 * real built shapes file so a code with no shape (or a missing build) is caught here.
 */
class LiveCountriesMapServiceTest extends TestCase
{
    private const SHAPES = __DIR__.'/../../../config/geo/world-countries.json';

    public function testEveryLiveCountryIsListedWithItsShape(): void
    {
        $repo = $this->createMock(CountryProfileRepository::class);
        $repo->method('findLive')->willReturn([
            new CountryProfile('EN', 'England'),
            new CountryProfile('SC', 'Scotland'),
        ]);

        $map = (new LiveCountriesMapService($repo, self::SHAPES))->getMap();

        self::assertSame(['cols' => 480, 'rows' => 189], $map['grid']);
        self::assertSame(['EN', 'SC'], array_column($map['countries'], 'code'));
        self::assertSame('en', $map['countries'][0]['flag']);
        self::assertStringStartsWith('M', (string) $map['countries'][0]['fill']);
        self::assertStringStartsWith('M', (string) $map['countries'][1]['edge']);
    }

    public function testShapesCoverEveryGameCountry(): void
    {
        $shapes = json_decode((string) file_get_contents(self::SHAPES), true);
        foreach (\App\Enum\Country::cases() as $country) {
            self::assertArrayHasKey(strtoupper($country->value), $shapes['countries'], $country->value.' has no map shape; re-run scripts/geo/build-world-countries.mjs');
        }
    }

    public function testALiveCountryWithoutAShapeIsStillListed(): void
    {
        $repo = $this->createMock(CountryProfileRepository::class);
        $repo->method('findLive')->willReturn([new CountryProfile('ZZ', 'Nowhere')]);

        $map = (new LiveCountriesMapService($repo, '/no/such/file.json'))->getMap();

        self::assertSame('ZZ', $map['countries'][0]['code']);
        self::assertNull($map['countries'][0]['fill']);
    }

    public function testOwnedShapesAreAnchoredInsideTheirCountry(): void
    {
        $repo = $this->createStub(CountryProfileRepository::class);
        $shapes = (new LiveCountriesMapService($repo, self::SHAPES))->shapesFor(['en', 'ZZ']);

        self::assertSame(['EN'], array_keys($shapes), 'codes are upper-cased and unknown ones dropped');
        // England sits just west of the meridian (x ~ 49.5%) at ~52N (y ~ 22%).
        self::assertEqualsWithDelta(49.5, $shapes['EN']['x'], 1.5);
        self::assertEqualsWithDelta(22.0, $shapes['EN']['y'], 3.0);
    }

    public function testAnchorIsTheCellWeightedCentre(): void
    {
        $anchor = LiveCountriesMapService::anchor('M0 0h4v1h-4zM0 1h2v1h-2z', ['cols' => 10, 'rows' => 10]);

        // Cells (0..3, row 0) and (0..1, row 1): x = (2*4 + 1*2) / 6 = 1.667, y = (0.5*4 + 1.5*2) / 6 = 0.833.
        self::assertSame(['x' => 16.667, 'y' => 8.333], $anchor);
    }
}
