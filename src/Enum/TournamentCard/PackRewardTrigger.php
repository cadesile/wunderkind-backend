<?php

declare(strict_types=1);

namespace App\Enum\TournamentCard;

/** In-game moments that grant a card pack. Judged on device; sent on conclude-season. */
enum PackRewardTrigger: string
{
    case SEASON_FINISHED = 'season_finished';
    case MANDATE_HIT     = 'mandate_hit';
    case MANDATE_BEATEN  = 'mandate_beaten';

    public function label(): string
    {
        return match ($this) {
            self::SEASON_FINISHED => 'Season finished',
            self::MANDATE_HIT     => 'Mandate hit',
            self::MANDATE_BEATEN  => 'Mandate beaten',
        };
    }
}
