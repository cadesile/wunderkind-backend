<?php

declare(strict_types=1);

namespace App\Enum\Exchange;

/**
 * Where a Transfer Exchange listing has got to (Courtney, 2026-12-20).
 *
 * LIVE until the clock runs out, someone buys it now, or the seller withdraws it. SOLD, UNSOLD
 * and WITHDRAWN are terminal: a player who did not sell goes back to being an ordinary squad
 * member on the seller's device and may be listed again as a new listing.
 */
enum ExchangeListingStatus: string
{
    case LIVE = 'live';
    case SOLD = 'sold';
    case UNSOLD = 'unsold';
    case WITHDRAWN = 'withdrawn';
}
