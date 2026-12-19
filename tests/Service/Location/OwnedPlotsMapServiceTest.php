<?php

declare(strict_types=1);

namespace App\Tests\Service\Location;

use App\Service\Location\OwnedPlotsMapService;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

/**
 * The homepage plot map's data: active claims grouped by country, with every plot's owner,
 * club and town. The query is stubbed; what is tested is the grouping and fallbacks.
 */
class OwnedPlotsMapServiceTest extends TestCase
{
    public function testGroupsClaimsByCountryWithEveryOwnerClubAndTown(): void
    {
        $rows = [
            self::row('loc-1', 'Manchester', 'EN', 'England', 'Courtney', 'Factory FC', 'club-1'),
            self::row('loc-1', 'Manchester', 'EN', 'England', null, 'Salford Rovers', 'club-2'),
            // Owned but empty: the club was liquidated, the claim name is a leftover.
            self::row('loc-2', 'Wakefield', 'EN', 'England', 'Priya', 'Old Name FC', null),
            self::row('loc-3', 'Bari', 'IT', null, '  ', 'Bari Vecchia', 'club-3'),
            // Club row still there but liquidated: named on the map, never linked.
            self::row('loc-3', 'Bari', 'IT', 'Italy', 'Luca', 'Gone FC', 'club-4', '2026-12-01 00:00:00'),
        ];

        $connection = $this->createMock(Connection::class);
        $connection->expects(self::once())->method('fetchAllAssociative')->willReturn($rows);

        $service = new OwnedPlotsMapService($connection, new ArrayAdapter());
        $map = $service->getMap();
        $service->getMap(); // second read comes from the cache (fetch expected once)

        self::assertSame(['plots' => 5, 'towns' => 3, 'countries' => 2], $map['totals']);

        [$england, $italy] = $map['countries'];
        self::assertSame('EN', $england['countryCode']);
        self::assertSame(3, $england['plotCount']);
        self::assertSame(2, $england['townCount']);
        self::assertSame([
            ['town' => 'Manchester', 'ownerName' => 'Courtney', 'clubName' => 'Factory FC', 'ownerId' => 'user-loc-1', 'clubId' => 'club-1'],
            ['town' => 'Manchester', 'ownerName' => 'Anonymous', 'clubName' => 'Salford Rovers', 'ownerId' => 'user-loc-1', 'clubId' => 'club-2'],
            ['town' => 'Wakefield', 'ownerName' => 'Priya', 'clubName' => null, 'ownerId' => 'user-loc-2', 'clubId' => null],
        ], $england['plots']);

        self::assertSame('IT', $italy['countryName'], 'falls back to the code without a country profile');
        self::assertSame('Anonymous', $italy['plots'][0]['ownerName'], 'a blank name is Anonymous');
        self::assertSame('Gone FC', $italy['plots'][1]['clubName']);
        self::assertNull($italy['plots'][1]['clubId'], 'a liquidated club has no page to link to');
    }

    public function testEveryPlotIsListedWithNoCap(): void
    {
        $rows = [];
        for ($i = 0; $i < 40; $i++) {
            $rows[] = self::row("loc-$i", "Town $i", 'JP', 'Japan', "Owner $i", "Club $i", "club-$i");
        }

        $connection = $this->createStub(Connection::class);
        $connection->method('fetchAllAssociative')->willReturn($rows);

        $japan = (new OwnedPlotsMapService($connection, new ArrayAdapter()))->getMap()['countries'][0];

        self::assertSame(40, $japan['plotCount']);
        self::assertCount(40, $japan['plots']);
    }

    public function testNoClaimsIsAnEmptyMap(): void
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('fetchAllAssociative')->willReturn([]);

        $map = (new OwnedPlotsMapService($connection, new ArrayAdapter()))->getMap();

        self::assertSame([], $map['countries']);
        self::assertSame(['plots' => 0, 'towns' => 0, 'countries' => 0], $map['totals']);
    }

    /** @return array<string, mixed> */
    private static function row(string $loc, string $town, string $cc, ?string $country, ?string $owner, ?string $club, ?string $clubId, ?string $liquidatedAt = null): array
    {
        return [
            'location_id'  => $loc,
            'user_id'      => 'user-' . $loc,
            'liquidated_at' => $liquidatedAt,
            'town'         => $town,
            'country_code' => $cc,
            'country_name' => $country,
            'owner_name'   => $owner,
            'club_name'    => $club,
            'club_id'      => $clubId,
        ];
    }
}
