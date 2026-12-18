<?php

declare(strict_types=1);

namespace App\Enum\TournamentCard;

enum CardFamily: string
{
    /** Changes how the match is played (engine thresholds only, never an extra RNG draw). */
    case BOOST = 'boost';
    /** Changes what the tie pays, not how it is played. */
    case MONEY = 'money';
    /** Cancels opposing cards before kick-off. */
    case COUNTER = 'counter';
}
