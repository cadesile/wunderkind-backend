<?php

declare(strict_types=1);

namespace App\Message\Competition;

/**
 * Write the AI commentary for one published round whose engine is ai_assisted or
 * ai_narrative. See MatchCommentaryEnhancer.
 *
 * Dispatched by ResolveCompetitionRoundMessageHandler once the round's results have
 * committed, so a slow or failing model can never hold up a bracket. Carries only the round id;
 * the handler skips any result whose report.ai.status is not `pending`, so a duplicate or late
 * delivery is a no-op.
 */
final class EnhanceMatchReportsMessage
{
    public function __construct(
        public readonly string $roundId,
    ) {}
}
