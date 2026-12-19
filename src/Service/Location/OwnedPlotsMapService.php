<?php

declare(strict_types=1);

namespace App\Service\Location;

use App\Entity\User;
use Doctrine\DBAL\Connection;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

/**
 * The homepage world map: every country where a player owns a plot, with every owner, club
 * and town in it (Courtney, 2026-11-27, thread "Add world and country plot maps").
 *
 * Grouped by COUNTRY since 2026-11-30 (Courtney, thread "Show plot ownership by country on
 * map"): one marker per town would not scale, so the map now colours each country that has an
 * owned plot and its hover overlay lists ALL of that country's plots, not one town's.
 *
 * One DBAL projection behind a short cache, the OwnerSpotlightService pattern: a handful of
 * joined columns per active claim, so there is nothing to denormalise and no cron to install.
 *
 * WHAT IS PUBLIC. The in-game owner name (User::$name, the same field the Owner Spotlight
 * already shows, 'Anonymous' when unset), the club name and the town. Never an email or
 * balance. Owner and club ids are carried only to build directory links. Spoof accounts and spoof clubs (competition fillers) are left out.
 */
class OwnedPlotsMapService
{
    public const TTL = 600;

    // v2: the payload changed from towns to countries; a new key means no stale shape is read.
    // v3: plots carry ownerId + clubId so the overlay links to the owner and club pages.
    private const CACHE_KEY = 'owned_plots_map_v3';

    public function __construct(
        private readonly Connection $connection,
        private readonly CacheInterface $cache,
    ) {}

    /**
     * @return array{
     *     countries: list<array{countryCode: string, countryName: string, plotCount: int, townCount: int,
     *         plots: list<array{town: string, ownerName: string, clubName: ?string, ownerId: string, clubId: ?string}>}>,
     *     totals: array{plots: int, towns: int, countries: int}
     * }
     */
    public function getMap(): array
    {
        return $this->cache->get(self::CACHE_KEY, function (ItemInterface $item): array {
            $item->expiresAfter(self::TTL);

            return $this->build();
        });
    }

    public function clear(): void
    {
        $this->cache->delete(self::CACHE_KEY);
    }

    /** @return array<string, mixed> */
    private function build(): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT l.id AS location_id, l.town, l.country_code,
                    cp.name AS country_name,
                    u.name AS owner_name,
                    COALESCE(c.name, pc.club_name_at_claim) AS club_name,
                    pc.club_id,
                    pc.user_id,
                    c.liquidated_at
               FROM plot_claim pc
               JOIN location l ON l.id = pc.location_id
               JOIN "user" u ON u.id = pc.user_id
               LEFT JOIN club c ON c.id = pc.club_id
               LEFT JOIN country_profile cp ON cp.code = l.country_code
              WHERE pc.released_at IS NULL
                AND u.email NOT LIKE :spoof
                AND (c.id IS NULL OR c.is_spoof = false)
              ORDER BY l.country_code ASC, l.town ASC, pc.claimed_at ASC',
            ['spoof' => '%' . User::SPOOF_EMAIL_DOMAIN],
        );

        $countries = [];
        $townsByCountry = [];
        foreach ($rows as $row) {
            $code = strtoupper((string) $row['country_code']);

            $countries[$code] ??= [
                'countryCode' => $code,
                'countryName' => (string) ($row['country_name'] ?? $code),
                'plotCount'   => 0,
                'townCount'   => 0,
                'plots'       => [],
            ];

            $countries[$code]['plotCount']++;
            $townsByCountry[$code][(string) $row['location_id']] = true;
            $countries[$code]['plots'][] = [
                'town'      => (string) $row['town'],
                'ownerName' => trim((string) $row['owner_name']) !== '' ? (string) $row['owner_name'] : 'Anonymous',
                // Null for a plot that is owned but empty (club liquidated, not restarted yet).
                'clubName'  => $row['club_id'] === null ? null : ($row['club_name'] !== null ? (string) $row['club_name'] : null),
                // For the links into the owners directory (/owners, /clubs). Only a plot with a
                // current club links: the directory lists owners holding a current club, so an
                // owner of an empty plot alone has no profile page.
                'ownerId'   => (string) $row['user_id'],
                'clubId'    => $row['club_id'] !== null && $row['liquidated_at'] === null ? (string) $row['club_id'] : null,
            ];
        }

        $towns = 0;
        foreach ($countries as $code => $country) {
            $countries[$code]['townCount'] = count($townsByCountry[$code]);
            $towns += $countries[$code]['townCount'];
        }

        // Most plots first, so the busiest country leads any list built from this.
        $countries = array_values($countries);
        usort($countries, static fn (array $a, array $b): int => [$b['plotCount'], $a['countryName']] <=> [$a['plotCount'], $b['countryName']]);

        return [
            'countries' => $countries,
            'totals'    => [
                'plots'     => count($rows),
                'towns'     => $towns,
                'countries' => count($countries),
            ],
        ];
    }
}
