<?php

declare(strict_types=1);

namespace App\Service\Location;

use App\Repository\Location\CountryProfileRepository;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The homepage world map's playable countries: every LIVE country, with its flag and its
 * cells on the pixel map so the map can light it up (Courtney, 2026-11-29, thread "Move world
 * map up the homepage").
 *
 * LIVE is the one definition of "open to players" (CountryProfileRepository::liveCountryCodes()),
 * so the list and the highlight can never disagree with what the app offers. Read live, not
 * cached: one query on a table of a few dozen rows, and a country that goes LIVE in the admin
 * shows on the homepage at once.
 *
 * SHAPES come from config/geo/world-countries.json, built by scripts/geo/build-world-countries.mjs
 * on the same grid as public/images/world-pixel.png. A LIVE country with no shape (a code added
 * to App\Enum\Country after the last build) is still listed with its flag, just not highlighted.
 */
class LiveCountriesMapService
{
    /** @var array{grid: array{cols: int, rows: int}, countries: array<string, array{fill: string, edge: string}>}|null */
    private ?array $shapes = null;

    public function __construct(
        private readonly CountryProfileRepository $countryProfiles,
        #[Autowire('%kernel.project_dir%/config/geo/world-countries.json')]
        private readonly string $shapesFile,
    ) {}

    /**
     * @return array{
     *     grid: array{cols: int, rows: int},
     *     countries: list<array{code: string, name: string, flag: string, fill: ?string, edge: ?string}>
     * }
     */
    public function getMap(): array
    {
        $shapes = $this->shapes();
        $countries = [];
        foreach ($this->countryProfiles->findLive() as $profile) {
            $code = strtoupper($profile->getCode());
            $shape = $shapes['countries'][$code] ?? null;
            $countries[] = [
                'code' => $code,
                'name' => $profile->getName(),
                'flag' => strtolower($code),
                'fill' => $shape['fill'] ?? null,
                'edge' => $shape['edge'] ?? null,
            ];
        }

        return ['grid' => $shapes['grid'], 'countries' => $countries];
    }

    /**
     * Shapes for the countries that have an owned plot (Courtney, 2026-11-30): the map colours
     * them and anchors each one's club overlay at the country's centre of mass, as a % of the
     * map, so the overlay sits on the country it describes. Codes with no shape are left out.
     *
     * @param list<string> $codes
     *
     * @return array<string, array{fill: string, edge: string, x: float, y: float}>
     */
    public function shapesFor(array $codes): array
    {
        $shapes = $this->shapes();
        $out = [];
        foreach ($codes as $code) {
            $code = strtoupper($code);
            $shape = $shapes['countries'][$code] ?? null;
            if ($shape === null) {
                continue;
            }
            $anchor = self::anchor($shape['fill'], $shapes['grid']);
            if ($anchor === null) {
                continue;
            }
            $out[$code] = ['fill' => $shape['fill'], 'edge' => $shape['edge']] + $anchor;
        }

        return $out;
    }

    /**
     * The centre of mass of a fill path's cells, in % of the grid. The builder writes one
     * "M{x} {y}h{w}v1h-{w}z" run per row segment, so each run weighs its width.
     *
     * @param array{cols: int, rows: int} $grid
     *
     * @return array{x: float, y: float}|null
     */
    public static function anchor(string $fill, array $grid): ?array
    {
        if (!preg_match_all('/M(\d+) (\d+)h(\d+)/', $fill, $m, PREG_SET_ORDER)) {
            return null;
        }
        $sumX = 0.0;
        $sumY = 0.0;
        $cells = 0;
        foreach ($m as [, $x, $y, $w]) {
            $w = (int) $w;
            $sumX += ((int) $x + $w / 2) * $w;
            $sumY += ((int) $y + 0.5) * $w;
            $cells += $w;
        }
        if ($cells === 0) {
            return null;
        }

        return [
            'x' => round($sumX / $cells / $grid['cols'] * 100, 3),
            'y' => round($sumY / $cells / $grid['rows'] * 100, 3),
        ];
    }

    /** @return array{grid: array{cols: int, rows: int}, countries: array<string, array{fill: string, edge: string}>} */
    private function shapes(): array
    {
        if ($this->shapes === null) {
            $raw = is_file($this->shapesFile) ? json_decode((string) file_get_contents($this->shapesFile), true) : null;
            $this->shapes = is_array($raw) && isset($raw['grid'], $raw['countries'])
                ? $raw
                : ['grid' => ['cols' => 480, 'rows' => 189], 'countries' => []];
        }

        return $this->shapes;
    }
}
