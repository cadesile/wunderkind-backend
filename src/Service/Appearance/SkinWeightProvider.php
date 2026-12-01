<?php

declare(strict_types=1);

namespace App\Service\Appearance;

use App\Enum\Appearance\SkinId;
use App\Enum\Appearance\WorldRegion;
use App\Enum\Country;
use App\Service\CountryContent\CountryContentRegistry;
use Doctrine\DBAL\Connection;

/**
 * Which skin-tone mix a nationality's generated people are drawn from (Courtney, 2026-12-01).
 *
 * The country profile's own `skin_weights` when an admin set one, else the built-in
 * WorldRegion table, else null (the generator then picks uniformly, as before).
 *
 * ONE PROJECTED QUERY, memoised for a minute: the generator runs inside entity lifecycle
 * events for every player and staff member, so it must not query per person, and a
 * long-running worker (world pack generation) still picks up an admin change within a minute.
 */
class SkinWeightProvider
{
    /** @var array<string, list<int>>|null country code => weights */
    private ?array $overrides = null;

    private int $loadedAt = 0;

    private const TTL_SECONDS = 60;

    public function __construct(private readonly ?Connection $connection = null) {}

    /** @return list<int>|null six weights, s1 lightest first */
    public function forNationality(?string $nationality): ?array
    {
        if ($nationality === null || trim($nationality) === '') {
            return null;
        }

        $country = Country::fromNationality(trim($nationality));

        return $country === null ? null : $this->forCountry($country);
    }

    /** @return list<int>|null */
    public function forCountry(Country $country): ?array
    {
        return $this->overrides()[$country->value] ?? self::builtIn($country);
    }

    /** The built-in WorldRegion weights for a country, or null when it has no region. */
    public static function builtIn(Country $country): ?array
    {
        $region = CountryContentRegistry::worldRegion($country);

        return $region === null ? null : array_values($region->skinWeights());
    }

    /** What the generator draws from with no admin mix: uniform when a country has no region. */
    public const UNIFORM = [17, 17, 17, 17, 16, 16];

    /**
     * The weights a form shows for a country with no admin mix: the built-in region table, or
     * an even split when there is none (Courtney, 2026-12-01: fields always prefilled).
     *
     * @return list<int>
     */
    public static function defaultFor(Country $country): array
    {
        return self::builtIn($country) ?? self::UNIFORM;
    }

    /**
     * What to store for a submitted mix: null when it is the country's default unchanged, so
     * saving a prefilled form without edits keeps the country on the built-in table.
     *
     * @param  array<int|string, mixed>|null $submitted
     * @return list<int>|null
     *
     * @throws \InvalidArgumentException when the weights are not usable
     */
    public static function forStorage(?array $submitted, Country $country): ?array
    {
        $weights = \App\Entity\Location\CountryProfile::normaliseSkinWeights($submitted);

        return $weights === null || $weights === self::defaultFor($country) ? null : $weights;
    }

    /** @return array<string, list<int>> every country with an admin-set mix */
    public function overrides(): array
    {
        if ($this->overrides !== null && time() - $this->loadedAt < self::TTL_SECONDS) {
            return $this->overrides;
        }

        $this->overrides = [];
        $this->loadedAt  = time();
        if ($this->connection === null) {
            return $this->overrides;
        }

        try {
            $rows = $this->connection->fetchAllKeyValue(
                'SELECT code, skin_weights FROM country_profile WHERE skin_weights IS NOT NULL',
            );
        } catch (\Throwable) {
            // Before the migration has run, or a schema-less test kernel: built-in table.
            return $this->overrides;
        }

        foreach ($rows as $code => $json) {
            $weights = \is_string($json) ? json_decode($json, true) : null;
            if (\is_array($weights) && \count($weights) === \count(SkinId::cases()) && array_sum($weights) > 0) {
                $this->overrides[(string) $code] = array_map('intval', array_values($weights));
            }
        }

        return $this->overrides;
    }

    public function forget(): void
    {
        $this->overrides = null;
    }
}
