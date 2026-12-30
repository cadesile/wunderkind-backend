<?php

declare(strict_types=1);

namespace App\Dto;

use Symfony\Component\Validator\Constraints as Assert;

/** POST /api/cloud-saves/{clubId}/claim */
class CloudSaveClaimRequest
{
    #[Assert\NotBlank]
    #[Assert\Length(max: 64)]
    public string $deviceId = '';

    #[Assert\Length(max: 80)]
    public string $deviceName = '';

    /** The revision that was pulled. */
    #[Assert\Positive]
    public int $revision = 0;
}
