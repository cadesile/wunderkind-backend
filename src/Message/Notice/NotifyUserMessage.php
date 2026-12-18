<?php

declare(strict_types=1);

namespace App\Message\Notice;

/**
 * One account's copy of a bulk admin notice (email / device message / push), queued by
 * AppVersionNotifyController so that notifying a whole release cohort never runs as one long
 * admin request. The texts may carry [OWNER_NAME], filled per account at send time.
 */
final class NotifyUserMessage
{
    public function __construct(
        public readonly string $userId,
        public readonly string $subject,
        public readonly string $body,
        public readonly string $pushBody,
        public readonly bool $sendEmail,
        public readonly bool $sendDevice,
        public readonly bool $sendPush,
        public readonly string $displayType,
        public readonly ?string $adminId,
    ) {}
}
