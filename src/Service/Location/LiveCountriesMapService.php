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
