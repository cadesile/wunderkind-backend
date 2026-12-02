<?php

declare(strict_types=1);

namespace App\Service;

/**
 * Every name the game shows is written in the Latin alphabet.
 *
 * Courtney's rule (2026-12-02): names that come back from the AI — club-name suffixes, stadium
 * templates, towns, regions, player and staff names — must be Latin script, transliterated
 * where the country writes in another one ("Nanjing", "Al Ahly"). The app's pixel fonts carry
 * Latin only, and a league of "南京 上港" is unreadable to everyone playing it.
 *
 * LATIN, NOT ASCII. Diacritics stay: Łukasz, Güneş, São Paulo and Bréscia are all Latin and all
 * already shipped. The test is per letter: any LETTER outside the Latin script fails, and so
 * does any digit other than 0-9 (Arabic-Indic and other native digits). Spaces, punctuation,
 * combining accents and the %s in a stadium template are not letters and pass.
 */
final class LatinScript
{
    /** A letter that is not Latin, or a decimal digit that is not 0-9. */
    private const NON_LATIN = '/(?=\p{L})\P{Latin}|(?=\p{Nd})[^0-9]/u';

    public static function isLatin(string $text): bool
    {
        $result = preg_match(self::NON_LATIN, $text);

        // preg_match returns false on invalid UTF-8, which is not a name either.
        return $result === 0;
    }

    /** The note an admin sees when a value is dropped. */
    public static function rejection(string $value): string
    {
        return sprintf(
            "'%s' is not in the Latin alphabet and was dropped — write it transliterated (e.g. Nanjing, Al Ahly)",
            mb_substr($value, 0, 30),
        );
    }
}
