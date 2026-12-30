<?php

declare(strict_types=1);

namespace App\Dto;

use Symfony\Component\Validator\Constraints as Assert;

/** POST /api/cloud-saves/{clubId}/uploads */
class CloudSavePushRequest
{
    #[Assert\NotBlank]
    #[Assert\Length(max: 64)]
    public string $deviceId = '';

    #[Assert\Length(max: 80)]
    public string $deviceName = '';

    /** The revision this phone last pushed or pulled. 0 when it never has. */
    #[Assert\PositiveOrZero]
    public int $baseRevision = 0;

    /** The player was shown the other copy and chose to replace it. */
    public bool $takeOver = false;

    #[Assert\Positive]
    public int $sizeBytes = 0;

    #[Assert\Regex('/^[0-9a-f]{32}$/')]
    public string $md5 = '';

    /** How many database migrations the file has had. An app with fewer must not open it. */
    #[Assert\Positive]
    public int $dbVersion = 0;

    #[Assert\Length(max: 32)]
    public string $appVersion = '';

    /**
     * What the save card shows (club name, badge, season, week…), kept as sent.
     *
     * @var array<string, mixed>
     */
    public array $meta = [];

    #[Assert\IsTrue(message: 'meta is too large')]
    public function isMetaSmall(): bool
    {
        return \strlen((string) json_encode($this->meta)) <= 16_000;
    }
}
