<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\Competition\CompetitionResult;
use App\MessageHandler\Competition\EnhanceMatchReportsMessageHandler;
use App\Service\MatchEngine\Ai\MatchCommentaryEnhancer;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Write (or rewrite) the AI commentary for one cup result, for trying models and prompts on dev.
 * Works on any result, including programmatic ones, so a past match can be compared side by side.
 */
#[AsCommand(name: 'app:match-ai:enhance', description: 'Write the AI commentary for one cup result (dev testing).')]
final class EnhanceMatchCommentaryCommand extends Command
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly EnhanceMatchReportsMessageHandler $handler,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('resultId', InputArgument::REQUIRED, 'competition_result id')
            ->addOption('mode', null, InputOption::VALUE_REQUIRED, 'rewrite (programmatic + AI) or story (AI-led)', MatchCommentaryEnhancer::MODE_REWRITE);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io     = new SymfonyStyle($input, $output);
        $result = $this->em->find(CompetitionResult::class, (string) $input->getArgument('resultId'));
        if (!$result instanceof CompetitionResult) {
            $io->error('No such result.');

            return Command::FAILURE;
        }
        if ($result->getReport() === null) {
            $io->error('This result predates match report v2, so there are no structured facts to give the AI.');

            return Command::FAILURE;
        }

        $mode = (string) $input->getOption('mode');
        $result->setReport(MatchCommentaryEnhancer::withAi($result->getReport(), ['status' => MatchCommentaryEnhancer::STATUS_PENDING, 'mode' => $mode]));

        $round  = $result->getFixture()->getRound();
        $status = $this->handler->enhanceOne($result, $round->getActiveCompetition()->getTemplate()->getName(), $round->getLabel(), true);
        $ai     = $result->getReport()['ai'] ?? [];

        $io->writeln(sprintf('Status: %s  (%s)', $status, $ai['reason'] ?? ($ai['model'] ?? '')));
        if ($status === MatchCommentaryEnhancer::STATUS_READY) {
            $io->writeln('Headline: ' . ($ai['headline'] ?? '-'));
            $io->writeln('Summary: ' . ($ai['summary'] ?? '-'));
            $io->writeln(sprintf('Lines rewritten %d of %d, added %d. Tokens in %s, out %s.', $ai['linesRewritten'] ?? 0, $ai['linesTotal'] ?? 0, $ai['linesAdded'] ?? 0, $ai['inputTokens'] ?? '?', $ai['outputTokens'] ?? '?'));
            foreach ($result->getNarrativePayload() ?? [] as $line) {
                $io->writeln(sprintf('%4s  %s', $line['minute'] ?? '', $line['text']));
            }
        }

        return Command::SUCCESS;
    }
}
