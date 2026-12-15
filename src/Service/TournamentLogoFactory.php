<?php

declare(strict_types=1);

namespace App\Service;

use App\Enum\Appearance\KitColor;
use App\Service\Appearance\SeededRng;

/**
 * The one place a tournament logo config is defaulted, validated and generated.
 *
 * A complete duplicate of SponsorLogoFactory (Courtney, 2026-12-15), so tournament and sponsor logos can
 * evolve separately. Its twin is the app's tournament16.ts (src/components/tournament-logo-sprite), a copy
 * of sponsor16.ts, bundled for the admin as public/assets/tournament-compositor.js.
 *
 * A logo config is the plain 5-key array the sprite's `TournamentLogoConfig` expects —
 * `{mark, fill, accent, colour, initials}` — stored verbatim in the nullable `logo` json column on
 * CompetitionTemplate and emitted verbatim in the competition payloads' `branding` block.
 * The tournament NAME is not part of it: the renderer takes `CompetitionTemplate::$name` as a render option.
 *
 * generate() is a verbatim port of tournamentLogoFromSeed(), on the same SeededRng, seeded with the
 * template id, so a template with no stored logo draws the same logo on the device as here.
 */
final class TournamentLogoFactory
{
    /** Order is load-bearing: generate() picks by index. Asserted against window.TOURNAMENT_SPRITE_OPTIONS. */
    public const MARKS   = ['disc', 'block', 'diamond', 'delta', 'hex', 'slant', 'arch', 'burst'];
    public const FILLS   = ['solid', 'ring', 'split', 'bars', 'inset'];
    public const ACCENTS = ['none', 'shadow', 'orbit', 'spark', 'underline'];

    public const DEFAULTS = [
        'mark'     => 'disc',
        'fill'     => 'solid',
        'accent'   => 'none',
        'colour'   => '#1f4fb8',
        'initials' => '',
    ];

    public const STOP_WORDS = ['THE', 'AND', 'OF', 'LTD', 'LIMITED', 'PLC', 'GROUP', 'CO', 'INC', 'LLC', 'SONS'];

    /**
     * Seed = the tournament's id. Draw order — mark, fill, accent, colour — is part of the contract.
     *
     * @return array{mark:string,fill:string,accent:string,colour:string,initials:string}
     */
    public static function generate(string $seed, string $name = ''): array
    {
        $rng = new SeededRng(SeededRng::hashId($seed));

        $logo = [
            'mark'     => $rng->pick(self::MARKS),
            'fill'     => $rng->pick(self::FILLS),
            'accent'   => $rng->pick(self::ACCENTS),
            'colour'   => $rng->pick(array_map(static fn (KitColor $c): string => $c->value, KitColor::cases())),
            'initials' => self::initialsFrom($name),
        ];
        // Never a plain logo (2026-12-02): a solid fill with no accent is just a flat shape, so it
        // takes an accent from one more draw, AFTER the colour, so every other logo is unchanged.
        if ($logo['fill'] === 'solid' && $logo['accent'] === 'none') {
            $logo['accent'] = $rng->pick(array_slice(self::ACCENTS, 1));
        }

        return self::validate($logo);
    }

    /** "Pellow & Sons Builders" → "PB". Port of tournament16's initialsFromName(). */
    public static function initialsFrom(string $name): string
    {
        // Apostrophes join their word ("Mick's" is one word, not MICK + S), as in tournament16.ts.
        $words = preg_split('/[^A-Z0-9]+/', strtoupper(str_replace(["'", "\u{2019}"], '', $name)), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $words = array_values(array_filter($words, static fn (string $w): bool => !in_array($w, self::STOP_WORDS, true)));

        return self::sanitiseInitials(implode('', array_map(static fn (string $w): string => $w[0], array_slice($words, 0, 3))));
    }

    /**
     * Keep known keys, check enums, accept only #rrggbb, fall back per key, never throw.
     *
     * @return array{mark:string,fill:string,accent:string,colour:string,initials:string}
     */
    public static function validate(mixed $input): array
    {
        $in = is_array($input) ? $input : [];
        $pick = static fn (string $key, array $allowed): string =>
            is_string($in[$key] ?? null) && in_array($in[$key], $allowed, true) ? $in[$key] : self::DEFAULTS[$key];

        return [
            'mark'     => $pick('mark', self::MARKS),
            'fill'     => $pick('fill', self::FILLS),
            'accent'   => $pick('accent', self::ACCENTS),
            'colour'   => is_string($in['colour'] ?? null) && preg_match('/^#[0-9a-fA-F]{6}$/', $in['colour']) === 1
                ? strtolower($in['colour'])
                : self::DEFAULTS['colour'],
            'initials' => is_string($in['initials'] ?? null) ? self::sanitiseInitials($in['initials']) : self::DEFAULTS['initials'],
        ];
    }

    public static function sanitiseInitials(string $s): string
    {
        return substr((string) preg_replace('/[^A-Z0-9]/', '', strtoupper($s)), 0, 3);
    }
}
