<?php

declare(strict_types=1);

namespace App\Service\Facility;

use App\Entity\FacilityTemplate;
use App\Repository\GameConfigRepository;
use App\Service\Economy\EconomyScaleResolver;

/**
 * Weekly facility upkeep in one division, priced as the app prices it (Courtney, 2026-12-25).
 *
 *     floor(weeklyUpkeepBase x level curve x country factor x ladder-row rate)
 *
 * The level curve is `1.5^level` to level 10, then grows by `facilityUpkeepHighLevelGrowthPercent`
 * a level. The rate comes from `facilityUpkeepRowPercents`, read at the country's economy ladder
 * ROW rather than the tier number, because a short country's bottom division can sit on row 8.
 *
 * THE APP IS THE GAME ENGINE and this mirrors its `src/economy/upkeep.ts`. Both read the same
 * Game Config dials, so an admin moves the two together, and the same figures are asserted here
 * (FacilityUpkeepResolverTest) and there (foundClubProjectionParity.test.ts).
 */
final class FacilityUpkeepResolver
{
    /** The level the steep part of the curve stops at. */
    private const CURVE_KNEE_LEVEL = 10;

    private const BP = 10_000;

    public function __construct(
        private readonly GameConfigRepository $gameConfigRepository,
        private readonly EconomyScaleResolver $scaleResolver,
    ) {}

    public function weeklyUpkeepPence(FacilityTemplate $template, int $level, string $country, int $tier): int
    {
        if ($level <= 0 || $template->getWeeklyUpkeepBase() <= 0) {
            return 0;
        }

        $tuning  = $this->gameConfigRepository->getConfig()->getResolvedClientTuning();
        $growth  = 1 + max(0.0, (float) $tuning['facilityUpkeepHighLevelGrowthPercent']) / 100;
        $percent = $this->rowPercents($tuning['facilityUpkeepRowPercents'])[$this->scaleResolver->ladderRowFor($country, $tier) - 1];
        // An unknown country is priced as the app prices one with no country block: at parity.
        $factorBp = $country === '' ? self::BP : $this->scaleResolver->countryFactorBp($country);

        $curve = (1.5 ** min($level, self::CURVE_KNEE_LEVEL)) * ($growth ** max(0, $level - self::CURVE_KNEE_LEVEL));

        return (int) floor(($template->getWeeklyUpkeepBase() * $curve * ($factorBp / self::BP) * $percent * self::BP) / 1_000_000);
    }

    /** What a club just founded in `$country` pays: a new game starts in the lowest division. */
    public function foundingWeeklyUpkeepPence(FacilityTemplate $template, int $level, string $country): int
    {
        return $this->weeklyUpkeepPence(
            $template,
            $level,
            $country,
            min(EconomyScaleResolver::MAX_TIERS, $this->scaleResolver->tierCountFor($country)),
        );
    }

    /**
     * The dial is free-form JSON in the admin. Anything but eight non-negative numbers keeps the
     * default, as the app does, so a typo cannot make upkeep free.
     *
     * @return list<float|int>
     */
    private function rowPercents(mixed $rows): array
    {
        $valid = is_array($rows) && array_is_list($rows) && count($rows) === EconomyScaleResolver::MAX_TIERS
            && array_all($rows, static fn (mixed $v): bool => (is_int($v) || is_float($v)) && $v >= 0);

        return $valid ? $rows : \App\Service\ClientTuningCatalogue::defaults()['facilityUpkeepRowPercents'];
    }
}
