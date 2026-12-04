<?php

declare(strict_types=1);

namespace App\Service\Appearance;

use App\Enum\Appearance\HairColor;

/**
 * A country's Appearance profile (Courtney, 2026-12-04): how the people generated there tend
 * to look, beyond skin tone (which keeps its own `skin_weights`, see SkinWeightProvider).
 *
 * Five fields, each a weighted mix or a percentage. Stored per country as
 * `country_profile.appearance_profile`, a partial map: a field left out follows the country's
 * WorldRegion::appearancePreset(), and a country with no region follows DEFAULT. So a new
 * country works without anything filled in.
 *
 * Read by AppearanceGeneratorService (every generated player, staff member, scout, agent and
 * guardian, including world and starter pack people) and published, resolved, to the app as
 * game-config `nationalityAppearance`, which the device's fallback generator reads.
 *
 * Two things are NOT country settings, on purpose:
 * - Grey hair rises with age everywhere (greyChance()).
 * - The chosen skin tone nudges hair colour and texture (SKIN_COLOR_NUDGE, SKIN_TEXTURE_NUDGE):
 *   a dark-skinned English player should rarely be blond, even though 20% of England is.
 */
final class AppearanceProfile
{
    /** Hair colour mix order. Grey is left out: it comes from age. */
    public const HAIR_COLORS = [
        HairColor::BLACK, HairColor::DARK_BROWN, HairColor::BROWN, HairColor::GINGER, HairColor::BLONDE,
    ];

    public const HAIR_COLOR_LABELS = ['Black', 'Dark brown', 'Brown', 'Red', 'Blond'];

    public const TEXTURES = ['straight', 'wavy', 'curly', 'coily'];

    public const TEXTURE_LABELS = ['Straight', 'Wavy', 'Curly', 'Coily'];

    /** Used for a country with no WorldRegion and nothing set: close to the old uniform look. */
    public const DEFAULT = [
        'hairColor'     => [20, 20, 20, 5, 20],
        'hairTexture'   => [40, 30, 15, 15],
        'facialHairPct' => 60,
        'beardPct'      => 35,
        'tattooPct'     => 62,
    ];

    public const FIELDS = ['hairColor', 'hairTexture', 'facialHairPct', 'beardPct', 'tattooPct'];

    /**
     * How well each hair style suits each texture (straight, wavy, curly, coily). A style's age
     * weight is multiplied by its affinity averaged over the texture mix, so a coily-heavy country
     * gets afros, cornrows and locs, and an East Asian one almost never does. Short cuts and bald
     * suit everyone. Any style missing here counts as 1 for every texture.
     *
     * @var array<string, list<float>>
     */
    public const STYLE_TEXTURE = [
        'quiff'    => [1.0, 1.0, 0.5, 0.1],
        'long'     => [1.0, 1.0, 0.7, 0.1],
        'bun'      => [1.0, 1.0, 0.7, 0.2],
        'curtains' => [1.0, 1.0, 0.4, 0.05],
        'sidepart' => [1.0, 1.0, 0.5, 0.2],
        'spiky'    => [1.0, 0.8, 0.3, 0.1],
        'ponytail' => [1.0, 1.0, 0.7, 0.2],
        'bob'      => [1.0, 1.0, 0.6, 0.1],
        'flattop'  => [0.2, 0.2, 0.6, 1.0],
        'afro'     => [0.0, 0.05, 0.6, 1.0],
        'cornrows' => [0.02, 0.02, 0.4, 1.0],
        'locs'     => [0.05, 0.1, 0.5, 1.0],
    ];

    /**
     * Per skin tone, multipliers on the hair colour mix (black, dark brown, brown, red, blond).
     * Tones not listed are left alone.
     */
    public const SKIN_COLOR_NUDGE = [
        's4' => [1.0, 1.0, 0.8, 0.3, 0.3],
        's5' => [1.0, 1.0, 0.5, 0.05, 0.05],
        's6' => [1.0, 1.0, 0.5, 0.05, 0.05],
    ];

    /** Per skin tone, multipliers on the texture mix (straight, wavy, curly, coily). */
    public const SKIN_TEXTURE_NUDGE = [
        's5' => [0.2, 0.4, 1.0, 3.0],
        's6' => [0.2, 0.4, 1.0, 3.0],
    ];

    /** Players grow facial hair at 35/60 of the staff rate, the ratio the generator always had. */
    public const PLAYER_FACIAL_FACTOR = 35 / 60;

    /**
     * @param list<int> $hairColor
     * @param list<int> $hairTexture
     */
    public function __construct(
        public readonly array $hairColor,
        public readonly array $hairTexture,
        public readonly int $facialHairPct,
        public readonly int $beardPct,
        public readonly int $tattooPct,
    ) {}

    /**
     * Fill a partial (stored) map from a base, field by field.
     *
     * @param array<string, mixed>|null $override already normalised (see normalise())
     * @param array<string, mixed>      $base     a complete preset
     */
    public static function resolve(?array $override, array $base): self
    {
        $v = ($override ?? []) + $base;

        return new self(
            array_map('intval', array_values($v['hairColor'])),
            array_map('intval', array_values($v['hairTexture'])),
            (int) $v['facialHairPct'],
            (int) $v['beardPct'],
            (int) $v['tattooPct'],
        );
    }

    /** @return array{hairColor: list<int>, hairTexture: list<int>, facialHairPct: int, beardPct: int, tattooPct: int} */
    public function toArray(): array
    {
        return [
            'hairColor'     => $this->hairColor,
            'hairTexture'   => $this->hairTexture,
            'facialHairPct' => $this->facialHairPct,
            'beardPct'      => $this->beardPct,
            'tattooPct'     => $this->tattooPct,
        ];
    }

    /**
     * Grey hair by age, the same everywhere: none under 30, then 5% / 20% / 45% / 70% for the
     * 30s, 40s, 50s and 60+.
     */
    public static function greyChance(int $age): float
    {
        return match (true) {
            $age >= 60 => 0.70,
            $age >= 50 => 0.45,
            $age >= 40 => 0.20,
            $age >= 30 => 0.05,
            default    => 0.0,
        };
    }

    /**
     * Hair colour weights for someone of this skin tone, keyed by HairColor value (grey excluded).
     *
     * @return array<string, float>
     */
    public function hairColorWeightsFor(string $skin): array
    {
        $nudge = self::SKIN_COLOR_NUDGE[$skin] ?? null;
        $out   = [];
        foreach (self::HAIR_COLORS as $i => $c) {
            $out[$c->value] = $this->hairColor[$i] * ($nudge[$i] ?? 1.0);
        }
        // A mix the nudge zeroed out (e.g. only blond, dark skin) keeps the country's own mix.
        return array_sum($out) > 0 ? $out : array_combine(
            array_map(static fn (HairColor $c) => $c->value, self::HAIR_COLORS),
            array_map('floatval', $this->hairColor),
        );
    }

    /** @return list<float> texture mix for this skin tone, summing to 1 */
    public function textureMixFor(string $skin): array
    {
        $nudge = self::SKIN_TEXTURE_NUDGE[$skin] ?? null;
        $mix   = [];
        foreach ($this->hairTexture as $i => $w) {
            $mix[] = $w * ($nudge[$i] ?? 1.0);
        }
        $total = array_sum($mix);
        if ($total <= 0) {
            $mix   = array_map('floatval', $this->hairTexture);
            $total = array_sum($mix);
        }

        return $total > 0 ? array_map(static fn ($w) => $w / $total, $mix) : [0.25, 0.25, 0.25, 0.25];
    }

    /**
     * Age weights for hair styles scaled by how well each suits this person's texture mix.
     *
     * @param  array<string, int>  $ageWeights keyed by HairStyle value
     * @return array<string, float>
     */
    public function hairStyleWeightsFor(array $ageWeights, string $skin): array
    {
        $mix = $this->textureMixFor($skin);
        $out = [];
        foreach ($ageWeights as $style => $w) {
            $aff = self::STYLE_TEXTURE[$style] ?? [1.0, 1.0, 1.0, 1.0];
            $fit = 0.0;
            foreach ($mix as $i => $share) {
                $fit += $share * $aff[$i];
            }
            $out[$style] = $w * $fit;
        }

        return array_sum($out) > 0 ? $out : array_map('floatval', $ageWeights);
    }

    /** Chance of facial hair for an eligible adult. */
    public function facialHairChance(bool $isPlayer): float
    {
        $p = $this->facialHairPct / 100;

        return $isPlayer ? $p * self::PLAYER_FACIAL_FACTOR : $p;
    }

    /** Of those with facial hair, the share with a full beard (+20 points over 45). */
    public function beardChance(int $age): float
    {
        return min(100, $this->beardPct + ($age > 45 ? 20 : 0)) / 100;
    }

    /**
     * The chance for EACH visible tattoo site, so that an adult showing all six sites has
     * `tattooPct` odds of at least one: 1 - (1 - T)^(1/6). The old fixed 15% per site is T = 62%.
     */
    public function tattooSiteChance(): float
    {
        $t = max(0, min(100, $this->tattooPct)) / 100;

        return $t >= 1 ? 1.0 : 1 - (1 - $t) ** (1 / 6);
    }

    /**
     * Clean an admin-submitted or stored map to what is stored: only fields that hold a value,
     * each validated. Null when nothing is set.
     *
     * @param  array<string, mixed>|null $raw
     * @return array<string, list<int>|int>|null
     *
     * @throws \InvalidArgumentException naming the field when a value is unusable
     */
    public static function normalise(?array $raw): ?array
    {
        if ($raw === null) {
            return null;
        }

        $out = [];
        foreach (['hairColor' => [5, 'Hair colour'], 'hairTexture' => [4, 'Hair texture']] as $key => [$n, $label]) {
            if (!\array_key_exists($key, $raw) || $raw[$key] === null) {
                continue;
            }
            $vals = \is_array($raw[$key]) ? array_values($raw[$key]) : [];
            if (array_filter($vals, static fn ($v) => $v !== null && trim((string) $v) !== '') === []) {
                continue; // all blank = follow the preset
            }
            if (\count($vals) !== $n) {
                throw new \InvalidArgumentException(sprintf('%s needs exactly %d weights.', $label, $n));
            }
            $weights = [];
            foreach ($vals as $v) {
                if ($v === null || trim((string) $v) === '') {
                    $v = 0;
                }
                if (!is_numeric($v) || (float) $v < 0) {
                    throw new \InvalidArgumentException(sprintf('%s weights must be numbers of zero or more.', $label));
                }
                $weights[] = (int) round((float) $v);
            }
            if (array_sum($weights) <= 0) {
                throw new \InvalidArgumentException(sprintf('%s needs at least one weight above zero.', $label));
            }
            $out[$key] = $weights;
        }

        foreach (['facialHairPct' => 'Facial hair', 'beardPct' => 'Beard share', 'tattooPct' => 'Tattoos'] as $key => $label) {
            $v = $raw[$key] ?? null;
            if ($v === null || trim((string) $v) === '') {
                continue;
            }
            if (!is_numeric($v) || (float) $v < 0 || (float) $v > 100) {
                throw new \InvalidArgumentException(sprintf('%s must be a percentage from 0 to 100.', $label));
            }
            $out[$key] = (int) round((float) $v);
        }

        return $out === [] ? null : $out;
    }
}
