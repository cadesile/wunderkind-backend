<?php

declare(strict_types=1);

namespace App\Enum\TournamentCard;

enum CardDuration: string
{
    /** Plays in one round. Every card, since 2026-12-25. */
    case MATCH = 'match';
    /** Retired 2026-12-25 (every tie of the run). Kept so old report snapshots still read. */
    case CUP = 'cup';
}
