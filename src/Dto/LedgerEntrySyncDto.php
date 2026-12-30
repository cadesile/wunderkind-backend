<?php

namespace App\Dto;

use Symfony\Component\Validator\Constraints as Assert;

class LedgerEntrySyncDto
{
    #[Assert\NotBlank]
    public string $category = '';

    public int $amount = 0;

    #[Assert\NotBlank]
    public string $description = '';

    /**
     * The game week the entry was booked in. Sent on dividend_draw entries only; null from
     * older apps. Lets UserLedgerService tell a new season's draw from one replayed after
     * the player went back to an older save.
     */
    public ?int $week = null;
}
