<?php

declare(strict_types=1);

namespace App\Enum\TournamentCard;

enum CardDuration: string
{
    /** Plays in the entrant's next tie only. */
    case MATCH = 'match';
    /** Plays in every tie of the entrant's run. */
    case CUP = 'cup';
}
