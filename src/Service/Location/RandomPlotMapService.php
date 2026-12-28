<?php

declare(strict_types=1);

namespace App\Service\Location;

use App\Repository\Location\CountryProfileRepository;
use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The "Buy the land" card on the homepage: the game's own plot map (the app's PlotMapCard)
 * for a random LIVE country, with one random plot marked (Courtney, 2026-12-28, thread
 * "Update landing page map and wording"). Re-picked on every request, like the archetypes.
 *
 * The country is drawn first and the plot second, so a country with thousands of plots does
 * not crowd out the small ones.
 *
 * OUTLINES are config/geo/country-maps/<CODE>.json: the app's src/assets/maps/countries files
 * (Natural Earth, built by its scripts/maps/build-maps.mjs) without the region names. A point is
 * placed with the formula they were projected with: x = (lng - west) * kx, y = (north - lat) * ky.
 * A new game country needs its file copied over, or the card never picks it.
 */
class RandomPlotMapService
{
    /** The card's picture is 260 x 200, so the map is cropped to that shape around the plot. */
    private const ASPECT = 260 / 200;

    /** Plots tried per country: some towns (islands, exclaves) sit outside the drawn frame. */
    private const SAMPLE = 8;

    public function __construct(
        private readonly CountryProfileRepository $countryProfiles,
        private readonly Connection $connection,
        #[Autowire('%kernel.project_dir%/config/geo/country-maps')]
        private readonly string $mapsDir,
    ) {}

    /**
     * Null only when no LIVE country has a map. A country whose plots have no position is used
     * (without a marker) only when no country has a plot to mark.
     *
     * @return array{
     *     code: string, country: string, town: ?string,
     *     viewBox: string, unit: float, outline: string, regions: list<string>, neighbours: list<string>,
     *     plot: array{x: float, y: float}|null
     * }|null
     */
    public function pick(): ?array
    {
        $countries = $this->countryProfiles->findLive();
        shuffle($countries);

        $unmarked = null;
        foreach ($countries as $profile) {
            $code = strtoupper($profile->getCode());
            $map  = $this->load($code);
            if ($map === null) {
                continue;
            }

            foreach ($this->randomPlots($code) as $row) {
                $x = ((float) $row['lng'] - $map['view']['west']) * $map['view']['kx'];
                $y = ($map['view']['north'] - (float) $row['lat']) * $map['view']['ky'];
                if ($x >= 0 && $y >= 0 && $x <= $map['view']['width'] && $y <= $map['view']['height']) {
                    return $this->shape($code, $profile->getName(), $map, (string) $row['town'], $x, $y);
                }
            }

            $unmarked ??= $this->shape($code, $profile->getName(), $map, null, null, null);
        }

        return $unmarked;
    }

    /** @return list<array{town: string, lat: string, lng: string}> */
    private function randomPlots(string $code): array
    {
        return $this->connection->fetchAllAssociative(
            'SELECT l.town, l.lat, l.lng
               FROM land_plot p
               JOIN location l ON l.id = p.location_id
              WHERE l.country_code = :code
                AND l.status = :active AND p.status = :active
                AND l.lat IS NOT NULL AND l.lng IS NOT NULL
              ORDER BY RANDOM()
              LIMIT ' . self::SAMPLE,
            ['code' => $code, 'active' => 'active'],
        );
    }

    /**
     * @param array{view: array<string, float|int>, outline: string, regions: list<string>, neighbours: list<string>} $map
     *
     * @return array<string, mixed>
     */
    private function shape(string $code, string $country, array $map, ?string $town, ?float $x, ?float $y): array
    {
        $width  = (float) $map['view']['width'];
        $height = (float) $map['view']['height'];

        // The largest card-shaped window the map can fill, slid to keep the plot in the middle.
        $w    = min($width, $height * self::ASPECT);
        $h    = $w / self::ASPECT;
        $left = max(0.0, min($width - $w, ($x ?? $width / 2) - $w / 2));
        $top  = max(0.0, min($height - $h, ($y ?? $height / 2) - $h / 2));

        return [
            'code'       => $code,
            'country'    => $country,
            'town'       => $town,
            'viewBox'    => sprintf('%.1F %.1F %.1F %.1F', $left, $top, $w, $h),
            // One card pixel (of 260) in map units, so lines and marker look the same on every map.
            'unit'       => round($w / 260, 3),
            'outline'    => $map['outline'],
            'regions'    => $map['regions'],
            'neighbours' => $map['neighbours'],
            'plot'       => $x === null || $y === null ? null : ['x' => round($x, 1), 'y' => round($y, 1)],
        ];
    }

    /** @return array{view: array<string, float|int>, outline: string, regions: list<string>, neighbours: list<string>}|null */
    private function load(string $code): ?array
    {
        $file = $this->mapsDir . '/' . $code . '.json';
        $map  = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;

        return is_array($map) && isset($map['view'], $map['outline'], $map['regions'], $map['neighbours']) ? $map : null;
    }
}
