<?php

declare(strict_types=1);

namespace App\Enum;

/**
 * Key moments in a club's first season that the PA explains the first time they happen
 * (Courtney, 2026-12-06). Judged on the device after a week advance, from the save's own data.
 *
 * Contract with the app: a value it does not know is never shown. Add cases at the end.
 */
enum GuideMoment: string
{
    case FIRST_DEFEAT    = 'first_defeat';
    case BALANCE_FALLING = 'balance_falling';
    case FIRST_PROMISE   = 'first_promise';
    case TRANSFER_WINDOW = 'transfer_window';
    case HALFWAY         = 'halfway';
    case SEASON_END_NEAR = 'season_end_near';

    public function label(): string
    {
        return match ($this) {
            self::FIRST_DEFEAT    => 'First league defeat',
            self::BALANCE_FALLING => 'Balance falling (net loss over the last 4 weeks)',
            self::FIRST_PROMISE   => 'First promise made to a player or staff member',
            self::TRANSFER_WINDOW => 'First transfer window opens',
            self::HALFWAY         => 'Half the league season played',
            self::SEASON_END_NEAR => '4 weeks or fewer left in the season',
        };
    }
}
