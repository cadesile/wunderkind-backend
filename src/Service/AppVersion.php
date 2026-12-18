<?php

declare(strict_types=1);

namespace App\Service;

/**
 * App store release numbers ("1.3.2") as the app sends them in `X-App-Version`.
 *
 * Only plain dotted numbers are accepted (1 to 4 parts, each up to 5 digits), so a header
 * can never put free text into the users table or the admin filters. Comparison is
 * numeric part by part: 1.3.10 is newer than 1.3.9.
 */
final class AppVersion
{
    public const HEADER          = 'X-App-Version';
    public const PLATFORM_HEADER = 'X-App-Platform';

    private const PATTERN   = '/^\d{1,5}(\.\d{1,5}){0,3}$/';
    private const PLATFORMS = ['ios', 'android', 'web'];

    /** A clean version string, or null when $raw is empty or not a version. */
    public static function normalise(?string $raw): ?string
    {
        $v = trim((string) $raw);
        if ($v === '' || !preg_match(self::PATTERN, $v)) {
            return null;
        }

        return $v;
    }

    public static function normalisePlatform(?string $raw): ?string
    {
        $p = strtolower(trim((string) $raw));

        return in_array($p, self::PLATFORMS, true) ? $p : null;
    }

    /** <0 when $a is older than $b, 0 when equal (1.3 == 1.3.0), >0 when newer. */
    public static function compare(string $a, string $b): int
    {
        $pa = array_map('intval', explode('.', $a));
        $pb = array_map('intval', explode('.', $b));
        $n  = max(count($pa), count($pb));

        for ($i = 0; $i < $n; $i++) {
            $d = ($pa[$i] ?? 0) <=> ($pb[$i] ?? 0);
            if ($d !== 0) {
                return $d;
            }
        }

        return 0;
    }
}
