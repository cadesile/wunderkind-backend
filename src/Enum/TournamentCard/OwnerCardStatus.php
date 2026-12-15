<?php

declare(strict_types=1);

namespace App\Enum\TournamentCard;

/**
 * ready → entered (spent from the collection at registration, so one card can never be in two
 * cups) → spent (its run in that cup is over). Withdrawing before the cup starts, or the cup
 * being cancelled, returns entered cards to ready.
 */
enum OwnerCardStatus: string
{
    case READY   = 'ready';
    case ENTERED = 'entered';
    case SPENT   = 'spent';
}
