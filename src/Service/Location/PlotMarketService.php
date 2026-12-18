<?php

declare(strict_types=1);

namespace App\Service\Location;

use Doctrine\DBAL\Connection;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

/**
 * "Ground for sale" on the homepage plot map: per LIVE country, how many towns still have a
 * plot to buy, how many are sold out, and how many plots are free in all.
 *
 * Availability is LocationCapacityService's, the same numbers the in-game town picker shows,
 * so the page and the game never disagree about whether a town is sold out. Unpriced towns
 * (no plots provisioned yet) count as neither open nor sold out: nobody can buy there.
 *
 * Cached for 10 minutes, like OwnedPlotsMapService, whose section it sits in.
 */
final class PlotMarketService
{
    private const CACHE_KEY = 'landing_plot_market_v1';
    private const TTL       = 600;

    public function __construct(
        private readonly Connection $connection,
        private readonly LocationCapacityService $capacity,
        private readonly CacheInterface $cache,
    ) {}

    /**
     * @return array{
     *     byCountry: array<string, array{townsOpen: int, townsSoldOut: int, plotsFree: int}>,
     *     totals: array{townsOpen: int, townsSoldOut: int, plotsFree: int}
     * }
     */
    public function getMarket(): array
    {
        return $this->cache->get(self::CACHE_KEY, function (ItemInterface $item): array {
            $item->expiresAfter(self::TTL);

            return $this->build();
        });
    }

    private function build(): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT l.id, l.country_code
               FROM location l
               JOIN country_profile c ON c.code = l.country_code
              WHERE l.status = :active AND c.status = :live',
            ['active' => 'active', 'live' => 'live'],
        );

        $countryOf = [];
        foreach ($rows as $row) {
            $countryOf[(string) $row['id']] = (string) $row['country_code'];
        }

        $byCountry = [];
        $totals    = ['townsOpen' => 0, 'townsSoldOut' => 0, 'plotsFree' => 0];

        foreach (array_chunk(array_keys($countryOf), 2000) as $ids) {
            foreach ($this->capacity->forLocations($ids) as $id => $cap) {
                if ($cap['unprovisioned']) {
                    continue;
                }
                $code = $countryOf[$id] ?? null;
                if ($code === null) {
                    continue;
                }
                $byCountry[$code] ??= ['townsOpen' => 0, 'townsSoldOut' => 0, 'plotsFree' => 0];
                $key = $cap['soldOut'] ? 'townsSoldOut' : 'townsOpen';
                $byCountry[$code][$key]++;
                $byCountry[$code]['plotsFree'] += $cap['available'];
                $totals[$key]++;
                $totals['plotsFree'] += $cap['available'];
            }
        }

        return ['byCountry' => $byCountry, 'totals' => $totals];
    }
}
