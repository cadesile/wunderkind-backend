<?php

declare(strict_types=1);

namespace App\Message\TournamentCard;

/**
 * Roll the cards of one queued pack. Carries only the pack id; the handler re-reads the row
 * and does nothing unless it is still QUEUED, so a duplicate dispatch rolls once.
 */
final class RollCardPackMessage
{
    public function __construct(public readonly string $packId) {}
}
