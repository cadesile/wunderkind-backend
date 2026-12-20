<?php

declare(strict_types=1);

namespace App\Service\Exchange;

/**
 * A Transfer Exchange request the rules refuse. `code` is a stable string the app switches on;
 * the message is shown to the owner. Never 403: the app signs out on an unrecognised 403, and a
 * refused bid is not an account problem, so refusals answer 409/422.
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
