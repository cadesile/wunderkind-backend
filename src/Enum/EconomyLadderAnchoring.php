<?php

declare(strict_types=1);

namespace App\Enum;

/**
 * How a country's league tiers map onto the eight-row economy ladder (Courtney, 2026-11-28).
 *
 * Every money table (turnover, tier factors, tickets, sponsors, prize, pot, TV, owner
 * investment, NPC starting balance) is eight rows, written for an eight-tier pyramid. A
 * shallower country has to pick which rows its divisions read. This is that choice, made per
 * country on the country profile and applied in ONE place,
 * `EconomyScaleResolver::ladderRowFor()`, so every money ladder in a division reads the same
 * row. (A partial version of this, the 6 Nov `scaleTierToEight()`, was removed on 12 Nov
 * because only the NPC balance used it.)
 *
 * MONEY ONLY. Ability bands, staff bands, squad sizes and reputation keep the real tier.
 *
 * For a country with N tiers, tier t reads:
 *  - TOP:     row t. Today's behaviour and the default, so the migration changes nothing.
 *  - BOTTOM:  row t + 8 - N. The bottom division reads row 8, England's floor.
 *  - STRETCH: top reads row 1, bottom reads row 8, the rest spread evenly between.
 *  - CUSTOM:  the row typed for that tier on the country profile; TOP where none is typed.
 */
enum EconomyLadderAnchoring: string
{
    case TOP     = 'top';
    case BOTTOM  = 'bottom';
    case STRETCH = 'stretch';
    case CUSTOM  = 'custom';

    public const LADDER_ROWS = 8;

    public function label(): string
    {
        return match ($this) {
            self::TOP     => 'Top (rows 1..N)',
            self::BOTTOM  => 'Bottom (ends at row 8)',
            self::STRETCH => 'Stretch (1 to 8)',
            self::CUSTOM  => 'Custom rows',
        };
    }

    /**
     * The ladder row (1-8) tier $tier of an $tierCount-tier country reads.
     *
     * Pure, so it can be tested without a database. The tier is clamped to the country's own
     * depth first, matching `EconomyScaleResolver::resolve()`.
     *
     * @param list<int|null>|null $customRows CUSTOM only: index t-1 = the row for tier t
     */
    public function rowFor(int $tier, int $tierCount, ?array $customRows = null): int
    {
        $n    = max(1, min(self::LADDER_ROWS, $tierCount));
        $tier = max(1, min($n, $tier));

        $row = match ($this) {
            self::TOP     => $tier,
            self::BOTTOM  => $tier + self::LADDER_ROWS - $n,
            self::STRETCH => $n === 1
                ? 1
                : (int) round(1 + (($tier - 1) / ($n - 1)) * (self::LADDER_ROWS - 1)),
            self::CUSTOM  => self::customRow($customRows, $tier),
        };

        return max(1, min(self::LADDER_ROWS, $row));
    }

    /** @param list<int|null>|null $customRows */
    private static function customRow(?array $customRows, int $tier): int
    {
        $typed = $customRows[$tier - 1] ?? null;

        return is_int($typed) && $typed >= 1 && $typed <= self::LADDER_ROWS ? $typed : $tier;
    }
}
