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
}
