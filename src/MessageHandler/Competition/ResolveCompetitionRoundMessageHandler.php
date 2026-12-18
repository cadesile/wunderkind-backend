<?php

declare(strict_types=1);

namespace App\MessageHandler\Competition;

use App\Entity\Competition\CompetitionRound;
use App\Message\Competition\ResolveCompetitionRoundMessage;
use App\Repository\Competition\CompetitionRoundRepository;
use App\Service\Competition\CompetitionResultsService;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use App\Enum\Competition\MatchEngineIdentifier;
use App\Message\Competition\EnhanceMatchReportsMessage;
use App\Message\Competition\WarmCompetitionResponseMessage;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Publishes one round's results.
 *
 * Same contract as DrawCompetitionRoundMessageHandler — claim taken here, duplicate delivery
 * free, missing round not an error, exceptions allowed to reach the `failed` transport.
 *
 * Replaying a failed resolve is safe on two counts beyond the lease: publishResults() skips
 * any fixture that already carries `processedAt`, and a round's work lands in a single flush.
 * So a retried round either continues from where the last attempt stopped or redoes work that
 * was never committed — it cannot double-resolve a fixture.
 */
#[AsMessageHandler]
final class ResolveCompetitionRoundMessageHandler
{
    public function __construct(
        private readonly CompetitionRoundRepository $roundRepository,
        private readonly CompetitionResultsService $resultsService,
        private readonly MessageBusInterface $messageBus,
        private readonly LoggerInterface $logger,
    ) {}

    public function __invoke(ResolveCompetitionRoundMessage $message): void
    {
        $round = $this->roundRepository->find($message->roundId);

        if (!$round instanceof CompetitionRound) {
            $this->logger->info('[competition] resolve message for a round that no longer exists', ['roundId' => $message->roundId]);

            return;
        }

        if (!$this->resultsService->publishResultsIfClaimable($round, new \DateTimeImmutable())) {
            $this->logger->info('[competition] resolve skipped — claimed elsewhere or no longer drawn', [
                'roundId'       => $message->roundId,
                'competitionId' => (string) $round->getActiveCompetition()->getId(),
                'status'        => $round->getStatus()->value,
            ]);

            return;
        }

        // The bracket response changed, so queue a rebuild. A separate message rather than a
        // call here: this handler has the round's entrants in its identity map, and building
        // the document from those while fingerprinting fresh SQL is exactly how a stale
        // bracket used to get stored under a fresh key. The worker clears the EntityManager
        // between messages, so the warm handler reads clean.
        $this->messageBus->dispatch(new WarmCompetitionResponseMessage(
            (string) $round->getActiveCompetition()->getId(),
        ));

        // AI rounds get their commentary written now that the results have committed. The
        // result itself never waits on the model; see EnhanceMatchReportsMessage.
        if (\in_array($round->getMatchEngineIdentifier(), [MatchEngineIdentifier::AI_ASSISTED, MatchEngineIdentifier::AI_NARRATIVE], true)) {
            $this->messageBus->dispatch(new EnhanceMatchReportsMessage((string) $round->getId()));
        }
    }
}
