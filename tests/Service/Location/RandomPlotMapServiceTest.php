<?php

declare(strict_types=1);

namespace App\Tests\Service\Location;

use App\Entity\Location\CountryProfile;
use App\Enum\Country;
use App\Repository\Location\CountryProfileRepository;
use App\Service\Location\RandomPlotMapService;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;

/** The "Buy the land" card's map: always a map, with the picked plot inside the cropped view. */
class RandomPlotMapServiceTest extends TestCase
{
    private const MAPS = __DIR__ . '/../../../config/geo/country-maps';

    public function testMarksThePlotInsideTheCrop(): void
    {
        // Truro is near the bottom-left corner of England, Berwick near the top.
        foreach ([['Truro', '50.263', '-5.051'], ['Berwick', '55.77', '-2.005']] as [$town, $lat, $lng]) {
            $map = $this->service(['EN'], [['town' => $town, 'lat' => $lat, 'lng' => $lng]])->pick();

            self::assertSame($town, $map['town']);
            [$left, $top, $w, $h] = array_map('floatval', explode(' ', $map['viewBox']));
            self::assertEqualsWithDelta(1.3, $w / $h, 0.01);
            self::assertGreaterThan($left, $map['plot']['x']);
            self::assertLessThan($left + $w, $map['plot']['x']);
            self::assertGreaterThan($top, $map['plot']['y']);
            self::assertLessThan($top + $h, $map['plot']['y']);
            self::assertNotEmpty($map['regions']);
        }
    }

    public function testSkipsAPlotOutsideTheFrame(): void
    {
        $map = $this->service(['ES'], [
            ['town' => 'Las Palmas', 'lat' => '28.12', 'lng' => '-15.43'],
            ['town' => 'Madrid', 'lat' => '40.41', 'lng' => '-3.70'],
        ])->pick();

        self::assertSame('Madrid', $map['town']);
    }

    public function testStillDrawsAMapWithoutAnyPositionedPlot(): void
    {
        $map = $this->service(['IT'], [])->pick();

        self::assertSame('IT', $map['code']);
        self::assertNull($map['plot']);
        self::assertNull($map['town']);
    }

    public function testNoLiveCountryIsNull(): void
    {
        self::assertNull($this->service([], [])->pick());
    }

    public function testEveryGameCountryHasAMapFile(): void
    {
        $missing = [];
        foreach (Country::cases() as $country) {
            if (!is_file(self::MAPS . '/' . $country->value . '.json')) {
                $missing[] = $country->value;
            }
        }

        // Gibraltar is not in the source data; the app has no map for it either.
        self::assertSame(['GI'], $missing);
    }

    /**
     * @param list<string>                                      $codes
     * @param list<array{town: string, lat: string, lng: string}> $plots
     */
    private function service(array $codes, array $plots): RandomPlotMapService
    {
        $profiles = array_map(function (string $code): CountryProfile {
            $profile = $this->createStub(CountryProfile::class);
            $profile->method('getCode')->willReturn($code);
            $profile->method('getName')->willReturn($code);

            return $profile;
        }, $codes);

        $repository = $this->createStub(CountryProfileRepository::class);
        $repository->method('findLive')->willReturn($profiles);
        $connection = $this->createStub(Connection::class);
        $connection->method('fetchAllAssociative')->willReturn($plots);

        return new RandomPlotMapService($repository, $connection, self::MAPS);
    }
}
