<?php

declare(strict_types=1);

namespace App\Enum\TournamentCard;

/**
 * queued: paid for (or earned) and waiting for the card-pack worker to roll its cards.
 * sealed: cards rolled and held, unseen. opened: shown to the owner. failed: the roll failed
 * after retries; support can refund the ledger line.
 */
enum CardPackStatus: string
{
    case QUEUED = 'queued';
    case SEALED = 'sealed';
    case OPENED = 'opened';
    case FAILED = 'failed';
}
