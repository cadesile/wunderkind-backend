<?php

declare(strict_types=1);

namespace App\Service\Appearance;

use App\Enum\Country;
use App\Service\CountryContent\CountryContentRegistry;
use Doctrine\DBAL\Connection;

/**
 * The resolved Appearance profile for a nationality (Courtney, 2026-12-04): the country's own
 * `appearance_profile` fields where an admin set them, its WorldRegion preset for the rest, and
 * AppearanceProfile::DEFAULT when the country has no region.
 *
 * Same shape as SkinWeightProvider, for the same reason: the generator runs inside entity
 * lifecycle events for every person, so this is ONE projected query, memoised for a minute.
 */
class AppearanceProfileProvider
{
    /** @var array<string, array<string, mixed>>|null country code => stored partial profile */
    private ?array $overrides = null;

    private int $loadedAt = 0;

    private const TTL_SECONDS = 60;

    public function __construct(private readonly ?Connection $connection = null) {}

    public function forNationality(?string $nationality): AppearanceProfile
    {
        $country = ($nationality === null || trim($nationality) === '')
            ? null
            : Country::fromNationality(trim($nationality));

        return $country === null
            ? AppearanceProfile::resolve(null, AppearanceProfile::DEFAULT)
            : $this->forCountry($country);
    }

    public function forCountry(Country $country): AppearanceProfile
    {
        return AppearanceProfile::resolve($this->overrides()[$country->value] ?? null, self::presetFor($country));
    }

    /**
     * What a blank field means for this country: its region's preset, else the global default.
     *
     * @return array<string, mixed>
     */
    public static function presetFor(Country $country): array
    {
        return CountryContentRegistry::worldRegion($country)?->appearancePreset() ?? AppearanceProfile::DEFAULT;
    }

    /** The built-in profile for a nationality with no database (tests, the spoof entrant service). */
    public static function builtInForNationality(?string $nationality): AppearanceProfile
    {
        $country = ($nationality === null || trim($nationality) === '') ? null : Country::fromNationality(trim($nationality));

        return AppearanceProfile::resolve(null, $country === null ? AppearanceProfile::DEFAULT : self::presetFor($country));
    }

    /**
     * What to store for a submitted form: only the fields that differ from the preset, so saving
     * the prefilled form unchanged keeps the country on its preset (same rule as skin tones).
     *
     * @param  array<string, mixed>|null $submitted
     * @return array<string, list<int>|int>|null
     *
     * @throws \InvalidArgumentException when a value is unusable
     */
    public static function forStorage(?array $submitted, Country $country): ?array
    {
        $clean = AppearanceProfile::normalise($submitted);
        if ($clean === null) {
            return null;
        }
        $preset = self::presetFor($country);
        foreach ($clean as $key => $value) {
            if ($value === $preset[$key]) {
                unset($clean[$key]);
            }
        }

        return $clean === [] ? null : $clean;
    }

    /** @return array<string, array<string, mixed>> */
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
                'SELECT code, appearance_profile FROM country_profile WHERE appearance_profile IS NOT NULL',
            );
        } catch (\Throwable) {
            // Before the migration has run, or a schema-less test kernel: presets only.
            return $this->overrides;
        }

        foreach ($rows as $code => $json) {
            $raw = \is_string($json) ? json_decode($json, true) : null;
            try {
                $clean = \is_array($raw) ? AppearanceProfile::normalise($raw) : null;
            } catch (\InvalidArgumentException) {
                $clean = null; // a hand-edited bad row falls back to the preset, never breaks generation
            }
            if ($clean !== null) {
                $this->overrides[(string) $code] = $clean;
            }
        }

        return $this->overrides;
    }

    public function forget(): void
    {
        $this->overrides = null;
    }
}
