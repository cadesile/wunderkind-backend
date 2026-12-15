<?php

declare(strict_types=1);

namespace App\Enum\TournamentCard;

/** The post-match report line for one card in one tie. */
enum CardVerdict: string
{
    /** Without the side's cards, the tie goes the other way. */
    case DECISIVE = 'decisive';
    /** Same winner, but the side did better with its cards. */
    case HELPED = 'helped';
    case NO_DIFFERENCE = 'no_difference';
    /** An opposing counter card cancelled it. */
    case CANCELLED = 'cancelled';
    /** Its condition never came up (no shoot-out, not the underdog, did not win the round). */
    case NOT_NEEDED = 'not_needed';
}
