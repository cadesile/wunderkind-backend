<?php

declare(strict_types=1);

namespace App\Enum;

/**
 * What ticks a PA guide step (Courtney, 2026-12-06). Checked on the device; a step is ticked
 * whether the player used the PA's button or found the screen on their own.
 *
 * Contract with the app: a value it does not know makes it drop that step. Add cases at the end.
 */
enum GuideSignal: string
{
    /** The step's target screen was opened (Facilities: any facility screen). */
    case SCREEN_OPENED = 'screen_opened';
    /** A week was advanced. */
    case WEEK_ADVANCED = 'week_advanced';
    /** The player asked the PA an ADVICE topic. */
    case ADVICE_ASKED  = 'advice_asked';

    public function label(): string
    {
        return match ($this) {
            self::SCREEN_OPENED => 'Target screen opened',
            self::WEEK_ADVANCED => 'A week advanced',
            self::ADVICE_ASKED  => 'An ADVICE topic asked',
        };
    }
}
