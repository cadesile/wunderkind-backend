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
 * Re-roll a country's existing NPC club facilities at its economy ladder row's band.
 *
 * WHY NOT REGENERATE. Regenerating deletes the clubs, which loses their names, towns, seated
 * plots and league places. Only the facilities depend on the ladder, so only they move. Run
 * app:worldpack:warm for the country afterwards: unclaimed packs are snapshots of the clubs
 * and still carry the old facilities. Claimed packs (live saves) are never touched.
 */
#[AsCommand(
    name: 'app:npc-clubs:refresh-facilities',
    description: 'Re-roll a country\'s NPC club facilities at its economy ladder row (keeps names, plots, leagues).',
)]
class RefreshNpcClubFacilitiesCommand extends Command
{
    private const BAND_LABELS = ['tiers 1–2', 'tiers 3–4', 'tiers 5–6', 'tiers 7–8'];

    public function __construct(private readonly NpcClubGenerationService $generation)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('country', InputArgument::REQUIRED, 'ISO 3166-1 alpha-2 code (e.g. IT)')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Report the band each tier would use and change nothing.');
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
        $rows = $this->generation->refreshFacilities($code, $dry);

        if ($rows === []) {
            $io->warning("{$code} has no NPC clubs.");

            return Command::SUCCESS;
        }

        $io->table(
            ['Tier', 'Clubs', 'Facility band'],
            array_map(
                static fn (int $tier, array $r) => [$tier, $r['clubs'], self::BAND_LABELS[$r['band']] ?? (string) $r['band']],
                array_keys($rows),
                $rows,
            ),
        );
        $total = array_sum(array_column($rows, 'clubs'));
        $dry
            ? $io->note("Dry run: {$total} clubs would be refreshed.")
            : $io->success("{$total} {$code} NPC clubs refreshed. Now run app:worldpack:warm {$code}.");

        return Command::SUCCESS;
    }
}
