<?php

declare(strict_types=1);

namespace App\Command;

use App\Enum\Country;
use App\Service\NpcClubGenerationService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Rebuild a country's NPC clubs from the current economy config, keeping the clubs.
 * The CLI twin of the "Rebuild clubs from current economy" button on the Locations country
 * panel. See NpcClubGenerationService::rebuildFromEconomy() for what moves and what stays.
 *
 * Does not rebuild world packs: run app:worldpack:warm for the country afterwards (the admin
 * button queues that itself). Claimed packs are never touched.
 */
#[AsCommand(
    name: 'app:npc-clubs:rebuild-economy',
    description: 'Rebuild a country\'s NPC club facilities and balances from the current economy, and match home kits to badges (keeps names, plots, leagues).',
)]
class RebuildNpcClubEconomyCommand extends Command
{
    public const BAND_LABELS = ['tiers 1–2 band', 'tiers 3–4 band', 'tiers 5–6 band', 'tiers 7–8 band'];

    public function __construct(private readonly NpcClubGenerationService $generation)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('country', InputArgument::REQUIRED, 'ISO 3166-1 alpha-2 code (e.g. IT)')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Report what each tier would get and change nothing.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io   = new SymfonyStyle($input, $output);
        $code = strtoupper(trim((string) $input->getArgument('country')));

        if (Country::tryFrom($code) === null) {
            $io->error("Unknown country code '{$code}'.");

            return Command::FAILURE;
        }

        $dry  = (bool) $input->getOption('dry-run');
        $rows = $this->generation->rebuildFromEconomy($code, $dry);

        if ($rows === []) {
            $io->warning("{$code} has no NPC clubs.");

            return Command::SUCCESS;
        }

        $io->table(
            ['Tier', 'Row', 'Clubs', 'Facilities', 'Avg balance before (p)', 'Avg balance after (p)', 'Home kits re-coloured to badge'],
            array_map(
                static fn (int $tier, array $r) => [
                    $tier, $r['ladderRow'], $r['clubs'], self::BAND_LABELS[$r['band']] ?? (string) $r['band'],
                    intdiv($r['balanceBeforePence'], max(1, $r['clubs'])),
                    intdiv($r['balanceAfterPence'], max(1, $r['clubs'])),
                    $r['kitsFixed'],
                ],
                array_keys($rows),
                $rows,
            ),
        );
        $total = array_sum(array_column($rows, 'clubs'));
        $dry
            ? $io->note("Dry run: {$total} clubs would be rebuilt.")
            : $io->success("{$total} {$code} NPC clubs rebuilt. Now run app:worldpack:warm {$code}.");

        return Command::SUCCESS;
    }
}
