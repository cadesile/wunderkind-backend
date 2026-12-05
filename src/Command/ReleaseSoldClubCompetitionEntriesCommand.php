<?php

declare(strict_types=1);

namespace App\Command;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * One-off sweep for tournament entries left behind by clubs that were sold or deleted.
 *
 * Courtney (2026-12-05) saw a club she had sold long ago still registered in an open
 * tournament. From now on ClubScrubService releases a sold club's unstarted entries and leaves
 * its under-way ones to forfeit by walkover; this cleans up what earlier removals left.
 *
 * Three kinds of entry are listed:
 *
 *   1. ORPHANED, in a REGISTERING competition: the club row is gone (club_id is NULL), so the
 *      entry holds a slot nobody can fill. --apply deletes these, which reopens the slot.
 *   2. ORPHANED, in a SCHEDULED or RUNNING competition: nothing to do. The results service
 *      now awards the tie to the opponent as a walkover. Listed for information only.
 *   3. SOLD BUT STILL PRESENT: the club row still exists although a club_sale for it is
 *      COMPLETED. That should be impossible (a completed sale has scrubbed its club) and is
 *      reported, never changed, because the club itself needs looking at first.
 *
 * Dry run by default; nothing changes without --apply.
 */
#[AsCommand(
    name: 'app:competitions:release-sold-club-entries',
    description: 'List (and with --apply, remove) tournament entries left behind by sold or deleted clubs.',
)]
class ReleaseSoldClubCompetitionEntriesCommand extends Command
{
    public function __construct(private readonly Connection $connection)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('apply', null, InputOption::VALUE_NONE, 'Delete the orphaned entries in registering competitions (default is a dry run)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io    = new SymfonyStyle($input, $output);
        $apply = (bool) $input->getOption('apply');

        $orphaned = $this->connection->fetchAllAssociative(
            <<<'SQL'
            SELECT e.id, e.status AS entrant_status, e.club_display_json ->> 'name' AS club_name,
                   c.id AS competition_id, c.status AS competition_status, t.name AS template_name
              FROM competition_entrant e
              JOIN active_competition c ON c.id = e.active_competition_id
              JOIN competition_template t ON t.id = c.template_id
             WHERE e.club_id IS NULL
               AND c.status IN ('registering', 'scheduled', 'running')
               AND e.status IN ('registered', 'active')
             ORDER BY c.status, t.name
            SQL,
        );

        $soldButPresent = $this->connection->fetchAllAssociative(
            <<<'SQL'
            SELECT e.id, cl.id AS club_id, cl.name AS club_name, c.status AS competition_status,
                   t.name AS template_name, s.id AS sale_id, s.completed_at
              FROM competition_entrant e
              JOIN club cl ON cl.id = e.club_id
              JOIN club_sale s ON s.club_id = CAST(cl.id AS VARCHAR) AND s.status = 'completed'
              JOIN active_competition c ON c.id = e.active_competition_id
              JOIN competition_template t ON t.id = c.template_id
             WHERE c.status IN ('registering', 'scheduled', 'running')
            SQL,
        );

        $toRelease = array_values(array_filter($orphaned, static fn (array $r) => $r['competition_status'] === 'registering'));
        $forfeits  = array_values(array_filter($orphaned, static fn (array $r) => $r['competition_status'] !== 'registering'));

        $io->section(sprintf('Orphaned entries in registering competitions: %d', count($toRelease)));
        foreach ($toRelease as $r) {
            $io->writeln(sprintf('  %s in %s (competition %s, entry %s)', $r['club_name'] ?? '?', $r['template_name'], $r['competition_id'], $r['id']));
        }

        $io->section(sprintf('Orphaned entries in competitions under way (will forfeit by walkover): %d', count($forfeits)));
        foreach ($forfeits as $r) {
            $io->writeln(sprintf('  %s in %s [%s] (competition %s)', $r['club_name'] ?? '?', $r['template_name'], $r['competition_status'], $r['competition_id']));
        }

        $io->section(sprintf('Entries whose club still exists after a completed sale (report only): %d', count($soldButPresent)));
        foreach ($soldButPresent as $r) {
            $io->writeln(sprintf('  %s (club %s, sale %s completed %s) in %s [%s]', $r['club_name'], $r['club_id'], $r['sale_id'], $r['completed_at'], $r['template_name'], $r['competition_status']));
        }

        if ($toRelease === []) {
            $io->success('No orphaned entries to release.');

            return Command::SUCCESS;
        }

        if (!$apply) {
            $io->note('Dry run: nothing changed. Re-run with --apply to release the registering entries listed above.');

            return Command::SUCCESS;
        }

        // Re-checked in the statement itself, so an entry whose competition locked since the
        // read above is left alone (it will forfeit instead).
        $deleted = $this->connection->executeStatement(
            <<<'SQL'
            DELETE FROM competition_entrant e
             USING active_competition c
             WHERE c.id = e.active_competition_id
               AND c.status = 'registering'
               AND e.club_id IS NULL
               AND e.id IN (:ids)
            SQL,
            ['ids' => array_map(static fn (array $r) => $r['id'], $toRelease)],
            ['ids' => ArrayParameterType::STRING],
        );

        $io->success(sprintf('Released %d orphaned entr%s; those slots are open again.', $deleted, $deleted === 1 ? 'y' : 'ies'));

        return Command::SUCCESS;
    }
}
