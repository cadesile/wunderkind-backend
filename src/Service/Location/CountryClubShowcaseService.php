<?php

declare(strict_types=1);

namespace App\Service\Location;

use App\Service\Facility\FacilityConfigBuilder;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

/**
 * A few random NPC clubs per country for the homepage's country panel under the world map
 * (Courtney, 2026-12-02, thread "Merge league pyramid into homepage map"): pick a country on
 * the map and the panel shows its pyramid beside one of its clubs, with badge, home kit,
 * stadium and stadium name.
 *
 * Re-sampled on every request, like ArchetypeShowcaseService, so the club changes between
 * visits. One query for every country: ROW_NUMBER() over a random order per country, so the
 * cost is one sort of npc_club (about 1,250 rows), not a query per country.
 *
 * The stadium is drawn from the club's own facility levels (npc_club.facilities, slug =>
 * template level) through FacilityConfigBuilder::stadiumFromLevels(), the same maths the Club
 * Spotlight uses for a player's club. NPC clubs have no fixtures on the server, so the
 * scoreboard is always off, and the surroundings follow the tier like a player's club.
 */
final class CountryClubShowcaseService
{
    public const PER_COUNTRY = 6;

    public function __construct(
        private readonly Connection $connection,
    ) {}

    /**
     * @param list<string> $countryCodes
     *
     * @return array<string, list<array{
     *     name: string, tier: int, league: ?string, stadiumName: ?string,
     *     badge: array{home: ?array, away: ?array, badge: array<string, mixed>},
     *     stadium: array<string, mixed>
     * }>> country code => clubs
     */
    public function sample(array $countryCodes, int $perCountry = self::PER_COUNTRY): array
    {
        $codes = array_values(array_unique(array_map(static fn ($c): string => strtoupper((string) $c), $countryCodes)));
        if ($codes === [] || $perCountry < 1) {
            return [];
        }

        $rows = $this->connection->fetchAllAssociative(
            'SELECT c.name, c.country, c.tier, c.stadium_name, c.identity, c.facilities, l.name AS league_name
               FROM (
                    SELECT n.*, ROW_NUMBER() OVER (PARTITION BY n.country ORDER BY RANDOM()) AS pick
                      FROM npc_club n
                     WHERE n.country IN (:codes)
               ) c
          LEFT JOIN league l ON l.id = c.league_id
              WHERE c.pick <= :per
           ORDER BY c.country, c.pick',
            ['codes' => $codes, 'per' => $perCountry],
            ['codes' => ArrayParameterType::STRING, 'per' => ParameterType::INTEGER],
        );

        $out = [];
        foreach ($rows as $row) {
            $identity   = self::json($row['identity'] ?? null);
            $facilities = self::json($row['facilities'] ?? null);
            $home       = is_array($identity['home'] ?? null) ? $identity['home'] : null;
            $away       = is_array($identity['away'] ?? null) ? $identity['away'] : null;
            $tier       = (int) $row['tier'];

            $stadium = FacilityConfigBuilder::stadiumFromLevels(
                array_map('intval', array_filter($facilities, 'is_numeric')),
                $home,
            );
            $stadium['scoreboard'] = false;
            $stadium['surrounds']  = FacilityConfigBuilder::surroundsForTier($tier);

            $badge = $identity;
            unset($badge['home'], $badge['away']);

            $out[(string) $row['country']][] = [
                'name'        => (string) $row['name'],
                'tier'        => $tier,
                'league'      => $row['league_name'] !== null ? (string) $row['league_name'] : null,
                'stadiumName' => is_string($row['stadium_name']) && trim($row['stadium_name']) !== '' ? trim($row['stadium_name']) : null,
                // The {home, away, badge} shape clubBadgeIconsHtml() takes in landing.js.
                'badge'       => ['home' => $home, 'away' => $away, 'badge' => $badge],
                'stadium'     => $stadium,
            ];
        }

        return $out;
    }

    /** @return array<string, mixed> */
    private static function json(mixed $value): array
    {
        if (is_array($value)) {
            return $value;
        }
        if (!is_string($value) || $value === '') {
            return [];
        }
        $decoded = json_decode($value, true);

        return is_array($decoded) ? $decoded : [];
    }
}
