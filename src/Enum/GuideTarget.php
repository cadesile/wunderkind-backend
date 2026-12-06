<?php

declare(strict_types=1);

namespace App\Enum;

/**
 * The screen a PA guide line points at (Courtney, 2026-12-06).
 *
 * The values are a contract with the app: it maps each one to a route (the button and the
 * "screen opened" completion signal) and to the one-line note shown at the top of that screen.
 * A value the app does not know makes it drop that step, never the whole guide. Add new cases at
 * the end; never rename one, because saved steps and Amplitude charts use the value.
 */
enum GuideTarget: string
{
    case DASHBOARD   = 'dashboard';
    case SQUAD       = 'squad';
    case BUDGET      = 'budget';
    case BALANCE     = 'balance';
    case INBOX       = 'inbox';
    case PA_ADVICE   = 'pa_advice';
    case TRANSFERS   = 'transfers';
    case FACILITIES  = 'facilities';
    case MANDATE     = 'mandate';
    case TOURNAMENTS = 'tournaments';
    case MANAGER     = 'manager';
    case PROMISES    = 'promises';

    public function label(): string
    {
        return match ($this) {
            self::DASHBOARD   => 'Dashboard',
            self::SQUAD       => 'Squad',
            self::BUDGET      => 'Finances › Budget',
            self::BALANCE     => 'Finances › Balance',
            self::INBOX       => 'Inbox',
            self::PA_ADVICE   => 'Office › Personal Assistant (ADVICE)',
            self::TRANSFERS   => 'Transfers',
            self::FACILITIES  => 'Facilities (any)',
            self::MANDATE     => 'Office › Mandate',
            self::TOURNAMENTS => 'Tournaments',
            self::MANAGER     => 'Office › Manager profile',
            self::PROMISES    => 'Office › Promises',
        };
    }
}
