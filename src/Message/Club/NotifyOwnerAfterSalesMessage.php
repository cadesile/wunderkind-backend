<?php

declare(strict_types=1);

namespace App\Message\Club;

/**
 * Send one owner the go-live notice once their club sales have credited the owner ledger.
 *
 * Routed to the `clubsale` transport ON PURPOSE: it is dispatched right after the owner's own
 * SellClubMessages, and the Doctrine transport hands messages out oldest first, so by the time
 * this one is consumed the sales ahead of it have normally run. The handler still checks every
 * sale and re-queues itself (with a delay) while any is pending, so ordering is an optimisation,
 * not the guarantee.
 *
 * The texts carry [PLACEHOLDERS], filled at send time from the ledger.
 */
final class NotifyOwnerAfterSalesMessage
{
    /**
     * @param list<string> $saleIds sales that must be COMPLETED before the notice goes out
     */
    public function __construct(
        public readonly string $userId,
        public readonly array $saleIds,
        public readonly string $subject,
        public readonly string $body,
        public readonly string $pushBody,
        public readonly bool $sendEmail,
        public readonly bool $sendDevice,
        public readonly bool $sendPush,
        public readonly string $displayType,
        public readonly ?string $adminId,
        public readonly int $attempt = 0,
    ) {}

    public function nextAttempt(): self
    {
        return new self(
            $this->userId, $this->saleIds, $this->subject, $this->body, $this->pushBody,
            $this->sendEmail, $this->sendDevice, $this->sendPush, $this->displayType,
            $this->adminId, $this->attempt + 1,
        );
    }
}
