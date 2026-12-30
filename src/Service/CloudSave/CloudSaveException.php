<?php

declare(strict_types=1);

namespace App\Service\CloudSave;

use App\Entity\CloudSave;

/** A refusal the app shows in words. Never a 403: the app reads that as "account refused" and signs out. */
final class CloudSaveException extends \RuntimeException
{
    public function __construct(
        public readonly string $slug,
        public readonly int $status,
        /** The save as the server has it, when the player has to choose between two phones. */
        public readonly ?CloudSave $save = null,
    ) {
        parent::__construct($slug);
    }
}
