<?php

declare(strict_types=1);

namespace App\Service\Exchange;

/**
 * A Transfer Exchange request the rules refuse. `code` is a stable string the app switches on;
 * the message is shown to the owner.
 */
final class ExchangeException extends \RuntimeException
{
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly int $status = 422,
        public readonly array $extra = [],
    ) {
        parent::__construct($message);
    }
}
