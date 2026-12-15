<?php

declare(strict_types=1);

namespace App\Enum\TournamentCard;

/** A tournament card's or pack's strength band. Shown to players as Low / Mid / High words only. */
enum CardBand: string
{
    case LOW  = 'low';
    case MID  = 'mid';
    case HIGH = 'high';

    /** 0, 1, 2: a counter cancels a card whose rank is at or below its own. */
    public function rank(): int
    {
        return match ($this) {
            self::LOW  => 0,
            self::MID  => 1,
            self::HIGH => 2,
        };
    }

    public function label(): string
    {
        return ucfirst($this->value);
    }
}
