<?php

declare(strict_types=1);

namespace App\Service\TournamentCard;

use App\Entity\TournamentCard\CardPackBand;

/**
 * The shop price of a pack band this week: a whole-pound value inside the band's admin range,
 * the same for every player, re-rolled each ISO week from (band, week) alone. No state, so
 * the boot config and the purchase can never disagree within a week.
 */
final class CardPackPricing
{
    public static function weekKey(\DateTimeImmutable $now): string
    {
        return $now->format('o-\WW');
    }

    public static function priceFor(CardPackBand $band, \DateTimeImmutable $now): int
    {
        [$min, $max] = $band->priceRange();
        if ($max <= $min) {
            return $min;
        }

        $minPounds = intdiv($min + 99, 100);
        $maxPounds = intdiv($max, 100);
        if ($maxPounds <= $minPounds) {
            return $min;
        }

        $hash = crc32($band->getBand()->value . '|' . self::weekKey($now));

        return ($minPounds + ($hash % ($maxPounds - $minPounds + 1))) * 100;
    }
}
