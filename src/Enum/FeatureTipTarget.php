<?php

declare(strict_types=1);

namespace App\Enum;

/**
 * The part of the app a feature tip promotes (Courtney, 2026-12-03).
 *
 * The values are a contract with the app: it maps each one to a screen (for the optional
 * "Take me there" button) and to its feature-usage history (for "only if not used yet").
 * A value the app does not know is shown as a plain tip with no button. Add new cases at the
 * end; never rename one, because saved tips and Amplitude charts use the value.
 */
enum FeatureTipTarget: string
{
    case PERSONAL_ASSISTANT = 'personal_assistant';
    case TOURNAMENTS        = 'tournaments';
    case SELL_CLUB          = 'sell_club';
    /** No single feature: a general hint. Never skipped for "already used". */
    case GENERAL            = 'general';

    public function label(): string
    {
        return match ($this) {
            self::PERSONAL_ASSISTANT => 'Personal Assistant',
            self::TOURNAMENTS        => 'Tournaments',
            self::SELL_CLUB          => 'Sell club',
            self::GENERAL            => 'General (no feature)',
        };
    }
}
