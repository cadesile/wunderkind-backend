<?php

declare(strict_types=1);

namespace App\Enum;

/**
 * When the app may show a feature tip (Courtney, 2026-12-03). Evaluated ON THE DEVICE after a
 * week advance finishes, from the save's own data, so it works offline.
 *
 * Contract with the app: a value the app does not know is never shown (safer than showing it
 * at the wrong moment). Add new cases at the end; never rename one.
 */
enum FeatureTipTrigger: string
{
    /** After any week advance. */
    case AFTER_ADVANCE   = 'after_advance';
    /** The club's balance went down over the last 4 weeks (ledger net is negative). */
    case BALANCE_FALLING = 'balance_falling';
    /** The club's last league match was a defeat. */
    case BAD_RESULT      = 'bad_result';
    /**
     * When the player opens a screen (2026-12-16), set in FeatureTip::$screen. Shown once per
     * app session on that screen until the player presses DON'T SHOW AGAIN, which is stored on
     * their account. Not part of the after-advance pick.
     */
    case SCREEN_OPEN     = 'screen_open';

    public function label(): string
    {
        return match ($this) {
            self::AFTER_ADVANCE   => 'After any week advance',
            self::BALANCE_FALLING => 'Balance falling (last 4 weeks net negative)',
            self::BAD_RESULT      => 'After a defeat',
            self::SCREEN_OPEN     => 'When a screen opens (pick the screen below)',
        };
    }
}
