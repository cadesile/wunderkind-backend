<?php
namespace App\Enum\Appearance;

use App\Enum\Country;
use App\Service\CountryContent\CountryContentRegistry;

/**
 * Groups the nationalities produced by NameGeneratorService into broad world
 * regions, and carries the skin-tone distribution for each.
 *
 * The weights are footballing-population distributions, not census ones: modern
 * British, French and Dutch squads carry a substantial non-white minority, which
 * a naive "European = pale" table would erase. Each region's weights are
 * percentages over SkinId::cases() in enum order (lightest → darkest) and sum
 * to 100 — WorldRegionTest enforces both.
 *
 * The demonym → region mapping itself lives in CountryContentRegistry, keyed by
 * Country, not here — this avoids a third hand-duplicated copy of the nationality
 * list (see CountryContentRegistry's own docblock). There are no exceptions to
 * that any more: 'Polish' used to need a standalone fallback because it had no
 * Country case, and PL now has one.
 */
enum WorldRegion
{
    case BRITAIN_IRELAND;
    case WESTERN_EUROPE;
    case NORTHERN_EUROPE;
    case SOUTHERN_EUROPE;
    case EASTERN_EUROPE;
    case WEST_AFRICA;
    case BRAZIL;
    case SOUTHERN_CONE;
    case EAST_ASIA;
    case NORTH_AMERICA;
    // Added for the 2026-10 country expansion. Each exists because no current region
    // described the new countries' skin-tone distribution closely enough: MESOAMERICA_ANDES
    // for Mexico/Colombia (predominantly mestizo, unlike SOUTHERN_CONE's largely European
    // descent), MIDDLE_EAST for Turkey/Saudi Arabia, SOUTH_ASIA for India, and
    // NORTH_AFRICA for Egypt/Tunisia.
    case MESOAMERICA_ANDES;
    case MIDDLE_EAST;
    case SOUTH_ASIA;
    case NORTH_AFRICA;

    /** Returns null for null, empty, or unrecognised nationalities. */
    public static function fromNationality(?string $nationality): ?self
    {
        if ($nationality === null) {
            return null;
        }
        $trimmed = trim($nationality);

        $country = Country::fromNationality($trimmed);

        return $country === null ? null : CountryContentRegistry::worldRegion($country);
    }

    /**
     * Percentage weights keyed by SkinId value, in SkinId enum order.
     *
     * @return array<string, int>
     */
    public function skinWeights(): array
    {
        // [S1, S2, S3, S4, S5, S6] (lightest → darkest)
        $weights = match ($this) {
            self::BRITAIN_IRELAND => [40, 25, 10,  6, 11,  8],
            self::WESTERN_EUROPE  => [33, 24, 11,  7, 14, 11],
            self::NORTHERN_EUROPE => [50, 27,  8,  4,  6,  5],
            self::SOUTHERN_EUROPE => [22, 38, 24,  8,  5,  3],
            self::EASTERN_EUROPE  => [55, 32,  9,  2,  1,  1],
            self::WEST_AFRICA     => [ 0,  0,  0,  1, 44, 55],
            self::BRAZIL          => [12, 20, 24, 18, 15, 11],
            self::SOUTHERN_CONE   => [40, 34, 18,  5,  2,  1],
            self::EAST_ASIA       => [26, 46, 24,  4,  0,  0],
            self::NORTH_AMERICA   => [20, 28, 18, 10, 14, 10],
            self::MESOAMERICA_ANDES => [ 6, 20, 36, 24, 10,  4],
            self::MIDDLE_EAST       => [12, 32, 33, 15,  6,  2],
            self::SOUTH_ASIA        => [ 2, 10, 26, 32, 22,  8],
            self::NORTH_AFRICA      => [ 8, 26, 34, 20,  8,  4],
        };

        return array_combine(
            array_map(static fn (SkinId $s) => $s->value, SkinId::cases()),
            $weights,
        );
    }

    /**
     * The region's appearance preset (Courtney, 2026-12-04): what a country's Appearance
     * profile falls back to for every field an admin left blank. Same footballing-population
     * reading as skinWeights(): a mix for the people who play and coach there, not a census.
     *
     * - hairColor: weights over AppearanceProfile::HAIR_COLORS (black, dark brown, brown, red,
     *   blond). Grey is not in the mix: it rises with age on its own, see AppearanceProfile::greyChance().
     * - hairTexture: weights over straight, wavy, curly, coily. It steers which hair STYLES are
     *   likely (an afro, cornrows or locs need coily or curly hair), see AppearanceProfile::STYLE_TEXTURE.
     * - facialHairPct: share of adult staff with facial hair (players get 35/60 of it, as before).
     * - beardPct: of those, the share with a full beard rather than stubble (+20 over 45).
     * - tattooPct: share of adults with at least one visible tattoo.
     *
     * @return array{hairColor: list<int>, hairTexture: list<int>, facialHairPct: int, beardPct: int, tattooPct: int}
     */
    public function appearancePreset(): array
    {
        //                                  hairColor                 hairTexture        facial beard tattoo
        [$colour, $texture, $facial, $beard, $tattoo] = match ($this) {
            self::BRITAIN_IRELAND   => [[12, 30, 30,  8, 20], [45, 30, 12, 13], 55, 40, 45],
            self::WESTERN_EUROPE    => [[15, 32, 28,  3, 22], [40, 32, 13, 15], 55, 40, 40],
            self::NORTHERN_EUROPE   => [[ 5, 20, 30,  5, 40], [55, 30,  8,  7], 55, 45, 45],
            self::SOUTHERN_EUROPE   => [[30, 45, 18,  2,  5], [35, 40, 20,  5], 65, 45, 45],
            self::EASTERN_EUROPE    => [[12, 38, 32,  3, 15], [60, 30,  8,  2], 50, 35, 30],
            self::WEST_AFRICA       => [[90, 10,  0,  0,  0], [ 0,  0, 10, 90], 50, 35, 15],
            self::BRAZIL            => [[40, 38, 15,  1,  6], [25, 30, 25, 20], 55, 40, 55],
            self::SOUTHERN_CONE     => [[28, 42, 20,  2,  8], [40, 38, 17,  5], 65, 50, 50],
            self::EAST_ASIA         => [[92,  8,  0,  0,  0], [88, 10,  2,  0], 25, 20, 10],
            self::NORTH_AMERICA     => [[20, 32, 25,  4, 19], [40, 25, 15, 20], 50, 40, 55],
            self::MESOAMERICA_ANDES => [[60, 32,  7,  0,  1], [55, 30, 12,  3], 50, 35, 40],
            self::MIDDLE_EAST       => [[65, 30,  5,  0,  0], [30, 40, 27,  3], 80, 65, 10],
            self::SOUTH_ASIA        => [[75, 23,  2,  0,  0], [45, 40, 13,  2], 70, 55, 15],
            self::NORTH_AFRICA      => [[65, 30,  5,  0,  0], [20, 35, 35, 10], 75, 55, 15],
        };

        return [
            'hairColor'     => $colour,
            'hairTexture'   => $texture,
            'facialHairPct' => $facial,
            'beardPct'      => $beard,
            'tattooPct'     => $tattoo,
        ];
    }
}
