<?php

declare(strict_types=1);

namespace App\Service\PersonalAssistant;

use App\Enum\Appearance\Face;
use App\Enum\Appearance\FacialHair;
use App\Enum\Appearance\HairStyle;
use App\Enum\Appearance\Headwear;
use App\Enum\Appearance\KitPart;
use App\Enum\Appearance\KitStyle;
use App\Enum\Appearance\Neckwear;
use App\Enum\Appearance\Outfit;
use App\Enum\Appearance\SkinId;
use App\Enum\Appearance\Tattoo;
use App\Service\Appearance\SeededRng;

/**
 * A Personal Assistant's pixel avatar (Courtney, 2026-12-01: "make the PA avatar entirely
 * configurable in the backend").
 *
 * Two shapes:
 *  - APP shape, stored in `personal_assistant.appearance` and served in game-config: the app's
 *    SpriteConfig (15 keys + height/weight) with the accessories NESTED under `extras`, exactly
 *    what the app's validateSpriteConfig() reads.
 *  - FORM shape, what App\Form\Type\AppearanceType edits: the same keys with the extras FLAT.
 *
 * seeded() is a port of the app's generateExecutiveAppearance(seed) (src/engine/appearance.ts),
 * so the admin editor opens on the look a PA already has in the app. Its draw order is load-bearing
 * and pinned by tests/Service/PersonalAssistant/PaAppearanceTest.php against fixtures the app
 * produced.
 */
final class PaAppearance
{
    /** The app's EXECUTIVE_SUIT_COLORS / EXECUTIVE_TIE_COLORS (sprite.ts). */
    public const SUIT_COLOURS = ['#1b2431', '#22232b', '#2a2f3d', '#14181f'];
    public const TIE_COLOURS  = ['#c9a227', '#7a1f2b', '#3f52a5', '#6b6f76'];

    /** The app's HAIR_COLORS / LIP_COLORS / SKINS order (sprite.ts). Order matters for seeded(). */
    private const HAIR_COLOURS = ['#1c1410', '#4a2c1a', '#8a5a2b', '#c8602a', '#e6bd55', '#d9d5cc'];
    private const LIP_COLOURS  = ['#c9575e', '#d98a7e', '#b8302f', '#a8424a', '#8a4a3a', '#6e2f3f'];
    private const SKINS        = ['s1', 's2', 's3', 's4', 's5', 's6'];
    public const BODY_SIZES    = ['small', 'medium', 'large'];

    /** The app's DEFAULT_CONFIG (sprite.ts), the per-key fallback. */
    private const DEFAULTS = [
        'hair' => 'crop', 'hairColor' => '#c8602a', 'headband' => false, 'skin' => 's1', 'face' => 'neutral',
        'facial' => 'none', 'lip' => '#c9575e', 'primary' => '#c8202f', 'secondary' => '#f4f3ee',
        'kit' => 'stripes', 'shorts' => 'black', 'socks' => 'primary',
        'outfit' => 'coat', 'trousers' => 'black', 'glasses' => false,
        'height' => 'medium', 'weight' => 'medium',
    ];

    public const EXTRA_DEFAULTS = [
        'earring' => false, 'armband' => false, 'wristband' => false, 'snood' => false,
        'headwear' => 'none', 'neckwear' => 'none', 'tattoos' => [],
    ];

    private const HEX = '/^#[0-9a-fA-F]{6}$/';

    /** Port of generateExecutiveAppearance(seed). App shape, no `extras` (the app's has none). */
    public static function seeded(string $seed): array
    {
        $rng = new SeededRng(self::hashUtf16($seed));

        $primary   = $rng->pick(self::SUIT_COLOURS);
        $secondary = $rng->pick(self::TIE_COLOURS);
        $hair      = $rng->pick(['crop', 'quiff', 'bun', 'buzz', 'bald']);
        $hairColor = $hair === 'bald' ? self::DEFAULTS['hairColor'] : $rng->pick(self::HAIR_COLOURS);
        $face      = $rng->pick(['neutral', 'focused', 'cool', 'happy']);
        $facial    = $rng->next() < 0.35 ? $rng->pick(['stubble', 'beard']) : 'none';
        $glasses   = $rng->next() < 0.35;
        $skin      = $rng->pick(self::SKINS);
        $lip       = $rng->pick(self::LIP_COLOURS);
        $height    = $rng->pick(self::BODY_SIZES);
        $weight    = $rng->pick(self::BODY_SIZES);

        return [
            'hair' => $hair, 'hairColor' => $hairColor, 'headband' => false, 'skin' => $skin, 'face' => $face,
            'facial' => $facial, 'lip' => $lip, 'primary' => $primary, 'secondary' => $secondary,
            'kit' => self::DEFAULTS['kit'], 'shorts' => self::DEFAULTS['shorts'], 'socks' => self::DEFAULTS['socks'],
            'outfit' => 'suit', 'trousers' => 'primary', 'glasses' => $glasses,
            'height' => $height, 'weight' => $weight,
        ];
    }

    /**
     * The look the app draws today when no editor look is saved: seeded + the legacy overrides,
     * cleaned key by key like the app's validator. App shape, with `extras` (all off unless the
     * overrides carried some).
     *
     * @param array<string, mixed>|null $overrides
     */
    public static function seededWithOverrides(string $seed, ?array $overrides): array
    {
        return self::normalise(array_merge(self::seeded($seed), $overrides ?? []));
    }

    /**
     * Mirror of the app's validateSpriteConfig(): every key falls back on its own, unknown keys are
     * dropped, `extras` is always present. Accepts extras nested OR flat (form shape).
     *
     * @param array<string, mixed> $raw
     */
    public static function normalise(array $raw): array
    {
        $hex  = static fn (mixed $v, string $k): string => \is_string($v) && preg_match(self::HEX, $v) ? strtolower($v) : self::DEFAULTS[$k];
        $enum = static fn (mixed $v, string $k, string $class): string => \is_string($v) && $class::tryFrom($v) !== null ? $v : self::DEFAULTS[$k];
        $bool = static fn (mixed $v, string $k): bool => \is_bool($v) ? $v : self::DEFAULTS[$k];
        $size = static fn (mixed $v, string $k): string => \in_array($v, self::BODY_SIZES, true) ? $v : self::DEFAULTS[$k];

        $e = \is_array($raw['extras'] ?? null) ? $raw['extras'] : $raw;
        $tattoos = \is_array($e['tattoos'] ?? null) ? $e['tattoos'] : [];

        return [
            'hair'      => $enum($raw['hair'] ?? null, 'hair', HairStyle::class),
            'hairColor' => $hex($raw['hairColor'] ?? null, 'hairColor'),
            'headband'  => $bool($raw['headband'] ?? null, 'headband'),
            'skin'      => $enum($raw['skin'] ?? null, 'skin', SkinId::class),
            'face'      => $enum($raw['face'] ?? null, 'face', Face::class),
            'facial'    => $enum($raw['facial'] ?? null, 'facial', FacialHair::class),
            'lip'       => $hex($raw['lip'] ?? null, 'lip'),
            'primary'   => $hex($raw['primary'] ?? null, 'primary'),
            'secondary' => $hex($raw['secondary'] ?? null, 'secondary'),
            'kit'       => $enum($raw['kit'] ?? null, 'kit', KitStyle::class),
            'shorts'    => $enum($raw['shorts'] ?? null, 'shorts', KitPart::class),
            'socks'     => $enum($raw['socks'] ?? null, 'socks', KitPart::class),
            'outfit'    => $enum($raw['outfit'] ?? null, 'outfit', Outfit::class),
            'trousers'  => $enum($raw['trousers'] ?? null, 'trousers', KitPart::class),
            'glasses'   => $bool($raw['glasses'] ?? null, 'glasses'),
            'height'    => $size($raw['height'] ?? null, 'height'),
            'weight'    => $size($raw['weight'] ?? null, 'weight'),
            'extras'    => [
                'earring'   => ($e['earring'] ?? false) === true,
                'armband'   => ($e['armband'] ?? false) === true,
                'wristband' => ($e['wristband'] ?? false) === true,
                'snood'     => ($e['snood'] ?? false) === true,
                'headwear'  => \is_string($e['headwear'] ?? null) && Headwear::tryFrom($e['headwear']) !== null ? $e['headwear'] : 'none',
                'neckwear'  => \is_string($e['neckwear'] ?? null) && Neckwear::tryFrom($e['neckwear']) !== null ? $e['neckwear'] : 'none',
                'tattoos'   => array_values(array_unique(array_filter(
                    $tattoos,
                    static fn (mixed $t): bool => \is_string($t) && Tattoo::tryFrom($t) !== null,
                ))),
            ],
        ];
    }

    /** App shape -> AppearanceType's flat form shape. */
    public static function toForm(array $app): array
    {
        $n = self::normalise($app);
        $extras = $n['extras'];
        unset($n['extras']);

        return $n + $extras;
    }

    /** AppearanceType's flat form shape -> app shape (stored + served). */
    public static function fromForm(array $form): array
    {
        return self::normalise($form);
    }

    /**
     * The app's hashId(): djb2 over UTF-16 code units (JS charCodeAt), not bytes, so a seed with
     * an accent hashes the same on both sides. SeededRng::hashId() hashes bytes and is left alone:
     * other generators depend on it.
     */
    public static function hashUtf16(string $s): int
    {
        $units = unpack('n*', (string) mb_convert_encoding($s, 'UTF-16BE', 'UTF-8')) ?: [];
        $hash = 5381;
        foreach ($units as $u) {
            $hash = ((($hash << 5) + $hash) ^ $u) & 0xFFFFFFFF;
        }

        return $hash;
    }
}
