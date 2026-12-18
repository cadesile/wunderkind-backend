<?php

declare(strict_types=1);

namespace App\MessageHandler\Competition;

use App\Entity\Competition\CompetitionResult;
use App\Entity\Competition\CompetitionRound;
use App\Message\Competition\EnhanceMatchReportsMessage;
use App\Repository\Competition\CompetitionFixtureRepository;
use App\Repository\Competition\CompetitionResultRepository;
use App\Repository\Competition\CompetitionRoundRepository;
use App\Service\MatchEngine\Ai\MatchCommentaryEnhancer;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * One Claude call per pending result in the round, each committed on its own, so a crash
 * mid-round keeps the matches already written and a redelivery picks up the rest.
 */
#[AsMessageHandler]
final class EnhanceMatchReportsMessageHandler
{
    public function __construct(
        private readonly CompetitionRoundRepository $roundRepository,
        private readonly CompetitionFixtureRepository $fixtureRepository,
        private readonly CompetitionResultRepository $resultRepository,
        private readonly MatchCommentaryEnhancer $enhancer,
        private readonly EntityManagerInterface $em,
        private readonly LoggerInterface $logger,
    ) {}

    public function __invoke(EnhanceMatchReportsMessage $message): void
    {
        $round = $this->roundRepository->find($message->roundId);
        if (!$round instanceof CompetitionRound) {
            return;
        }

        $fixtureIds = array_map(static fn ($f) => $f->getId(), $this->fixtureRepository->findByRoundOrderedBySlot($round));
        $competition = $round->getActiveCompetition()->getTemplate()->getName();

        foreach ($this->resultRepository->findByFixtureIds($fixtureIds) as $result) {
            $this->enhanceOne($result, $competition, $round->getLabel());
        }
    }

    /** Public so the admin/console re-run shares the exact path. @return string the new status */
    public function enhanceOne(CompetitionResult $result, string $competition, string $roundLabel, bool $force = false): string
    {
        $ai = $result->getReport()['ai'] ?? null;
        if (!$force && (($ai['status'] ?? null) !== MatchCommentaryEnhancer::STATUS_PENDING)) {
            return (string) ($ai['status'] ?? 'none');
        }

        $mode = (string) ($ai['mode'] ?? MatchCommentaryEnhancer::MODE_REWRITE);
        if ($force && \is_array($result->getNarrativePayload())) {
            // A re-run starts from the engine's own lines, never from a previous AI pass.
            $base = [];
            foreach ($result->getNarrativePayload() as $line) {
                if (($line['source'] ?? null) === 'ai') {
                    continue;
                }
                $line['text'] = $line['baseText'] ?? $line['text'];
                unset($line['baseText']);
                $base[] = $line;
            }
            $result->setNarrativePayload($base);
        }

        $started = microtime(true);
        $status  = $this->enhancer->enhance($result, $competition, $roundLabel, $mode);
        $this->em->flush();

        $this->logger->info('[match-ai] commentary ' . $status, [
            'resultId' => (string) $result->getId(),
            'mode'     => $mode,
            'ms'       => (int) ((microtime(true) - $started) * 1000),
            'reason'   => $result->getReport()['ai']['reason'] ?? null,
        ]);

        return $status;
    }
}
