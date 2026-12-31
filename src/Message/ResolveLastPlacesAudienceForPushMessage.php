<?php

declare(strict_types=1);

namespace App\Message;

/**
 * Dispatched once per cup, when LastPlacesNudgeService claims its nudge: one or two places are
 * left. The handler works out which owners could still enter, as eligibility across every club
 * with a device should not hold up the cron tick.
 */
final class ResolveLastPlacesAudienceForPushMessage implements AudienceResolutionMessage
{
    public function __construct(
        public readonly string $activeCompetitionId,
    ) {}

    public function auditSubject(): string
    {
        return sprintf('ActiveCompetition %s (last places)', $this->activeCompetitionId);
    }
}
