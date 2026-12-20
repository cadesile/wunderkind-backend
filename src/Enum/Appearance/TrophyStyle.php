<?php
namespace App\Enum\Appearance;

/**
 * Trophy silhouette, from the 16-bit trophy sprite
 * (assets/Components/trophy16/trophy16.ts's `TrophyStyle`).
 *
 * These replace the old `trophy-1`..`trophy-15` filename slugs, which named a
 * static SVG asset rather than a design: the sprite draws each silhouette
 * procedurally from a profile table, so a style is now a named shape the
 * backend and the app both understand. Values are the sprite's own ids and must
 * stay byte-identical to them — a config is handed to composeTrophySvg()
 * verbatim, with nothing in between to translate a renamed case.
 */
enum TrophyStyle: string
{
    case CLASSIC = 'classic';
    case GOBLET  = 'goblet';
    case LOVING  = 'loving';
    case URN     = 'urn';
    case CHALICE = 'chalice';
    case TALL    = 'tall';
    case WINGED  = 'winged';
    case LEAGUE  = 'league';
    case BALL    = 'ball';
    case BOWL    = 'bowl';

    // Award shapes (2026-12-20), drawn from pixel maps in the app's trophy16.ts. Append only:
    // TrophyConfigFactory::legacyStyleOrder() folds trophy-N onto the first ten cases.
    case GOLDEN_BOOT = 'golden_boot';
    case PLAYMAKER = 'playmaker';
    case IRON_MAN = 'iron_man';
    case PRESTIGE_CROWN = 'prestige_crown';
    case HALL_OF_FAME = 'hall_of_fame';
    case THE_ARCHITECT = 'the_architect';
    case TWELFTH_MAN = 'twelfth_man';
    case CLUB_GOALS = 'club_goals';
    case CLUB_ASSISTS = 'club_assists';
    case RECORD_BREAKER = 'record_breaker';
    case BIG_SPENDER = 'big_spender';
    case CAREER_EARNINGS = 'career_earnings';
    case CUP_STAR = 'cup_star';
    case CUP_LAUREL = 'cup_laurel';
    case CUP_GRAND = 'cup_grand';
    case CUP_SALVER = 'cup_salver';
    case CUP_RIBBON = 'cup_ribbon';
    case CUP_GLOBE = 'cup_globe';

    /** Matches the sprite's own TROPHY_STYLES label list, so admin and app agree. */
    public function label(): string
    {
        return match ($this) {
            self::CLASSIC => 'Classic',
            self::GOBLET  => 'Goblet',
            self::LOVING  => 'Loving cup',
            self::URN     => 'Urn',
            self::CHALICE => 'Chalice',
            self::TALL    => 'Tall cup',
            self::WINGED  => 'Winged',
            self::LEAGUE  => 'League cup',
            self::BALL    => 'Ball',
            self::BOWL    => 'Bowl',
            self::GOLDEN_BOOT => 'Award: Boot',
            self::PLAYMAKER => 'Award: Football',
            self::IRON_MAN => 'Award: Shield',
            self::PRESTIGE_CROWN => 'Award: Crown',
            self::HALL_OF_FAME => 'Award: Star',
            self::THE_ARCHITECT => 'Award: Column',
            self::TWELFTH_MAN => 'Award: Scarf and 12',
            self::CLUB_GOALS => 'Award: Goal',
            self::CLUB_ASSISTS => 'Award: Medal',
            self::RECORD_BREAKER => 'Award: Lightning bolt',
            self::BIG_SPENDER => 'Award: Money bag',
            self::CAREER_EARNINGS => 'Award: Coin stacks',
            self::CUP_STAR => 'Star cup',
            self::CUP_LAUREL => 'Laurel cup',
            self::CUP_GRAND => 'Grand lidded cup',
            self::CUP_SALVER => 'Salver',
            self::CUP_RIBBON => 'Ribboned cup',
            self::CUP_GLOBE => 'Globe',
        };
    }

    /** True when the silhouette has handles — those carry ribbon knots rather than a stem bow. */
    public function hasHandles(): bool
    {
        return match ($this) {
            self::CLASSIC, self::GOBLET, self::LOVING, self::WINGED, self::LEAGUE => true,
            default => false,
        };
    }
}
