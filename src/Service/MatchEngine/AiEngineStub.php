<?php

namespace App\Service\MatchEngine;

use App\Enum\Competition\MatchEngineIdentifier;
use App\Service\MatchEngine\Ai\MatchCommentaryEnhancer;
use Psr\Log\LoggerInterface;

/**
 * Serves both AI engine identifiers (Courtney, 2026-12-18: "the AI side only enhances the story
 * presented to the user; the same underlying mechanics decide results").
 *
 * The scoreline, events, shoot-out and card effects come from DeterministicEngine, unchanged,
 * so an AI round is exactly as fair and reproducible as a programmatic one and card verdict
 * replays still work. This class only marks the report `ai.status = pending` with the mode the
 * identifier asks for; the words are written after the round publishes, off the resolve path,
 * by EnhanceMatchReportsMessageHandler -> MatchCommentaryEnhancer (Claude can take tens of
 * seconds per match, and a round must never wait on it). Until then, and for good if the AI is
 * unavailable, players get the programmatic commentary.
 *
 *  - AI_ASSISTED  -> mode `rewrite` ("programmatic + AI")
 *  - AI_NARRATIVE -> mode `story`   ("AI-led story", meant for finals; later video)
 */
class AiEngineStub implements MatchEngineInterface
{
    public function __construct(
        private readonly DeterministicEngine $deterministicEngine,
        private readonly LoggerInterface $logger,
    ) {}

    public function supports(MatchEngineIdentifier $identifier): bool
    {
        return in_array($identifier, [MatchEngineIdentifier::AI_ASSISTED, MatchEngineIdentifier::AI_NARRATIVE], true);
    }

    public function resolve(MatchEngineSide $home, MatchEngineSide $away, MatchEngineContext $context): MatchEngineResult
    {
        $result = $this->deterministicEngine->resolve($home, $away, $context);

        $requestedEngine  = ($context->requestedEngine ?? MatchEngineIdentifier::AI_ASSISTED)->value;
        $computationAudit = $result->computationAudit ?? [];
        $computationAudit['engine'] = array_merge($computationAudit['engine'] ?? [], [
            'requestedEngine' => $requestedEngine,
            'resolvedBy'      => MatchEngineIdentifier::DETERMINISTIC->value,
            'delegatedFrom'   => $requestedEngine,
            'note'            => 'Result decided by the deterministic engine; AI writes the commentary after publish.',
        ]);

        $mode   = $requestedEngine === MatchEngineIdentifier::AI_NARRATIVE->value ? MatchCommentaryEnhancer::MODE_STORY : MatchCommentaryEnhancer::MODE_REWRITE;
        $report = $result->report === null ? null : MatchCommentaryEnhancer::withAi($result->report, ['status' => MatchCommentaryEnhancer::STATUS_PENDING, 'mode' => $mode]);

        return new MatchEngineResult(
            $result->homeScore,
            $result->awayScore,
            $result->eventLog,
            $result->narrativePayload,
            $result->homeLineup,
            $result->awayLineup,
            $result->wentToExtraTime,
            $result->wentToPenalties,
            $result->penaltyHomeScore,
            $result->penaltyAwayScore,
            $computationAudit,
            $report,
        );
    }
}
